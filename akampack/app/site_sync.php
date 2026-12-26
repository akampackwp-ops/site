<?php
declare(strict_types=1);

const CMS_SITE_SYNC_API_VERSION = '1.0';
const CMS_SITE_SYNC_MAX_JSON_BYTES = 5242880;
const CMS_SITE_SYNC_MAX_PAGE = 100;
const CMS_SITE_SYNC_MAX_BATCH = 25;
const CMS_SITE_SYNC_MAX_HISTORY = 500;

/** Private state is always kept outside the public document root. */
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
    return ['root'=>realpath($root),'staging'=>realpath($root.DIRECTORY_SEPARATOR.'staging'),
        'history'=>realpath($root.DIRECTORY_SEPARATOR.'history'),
        'peer'=>$root.DIRECTORY_SEPARATOR.'peer.json','local_key'=>$root.DIRECTORY_SEPARATOR.'local-api-key.json'];
}

function cms_site_sync_path_within(string $path,string $root): bool
{
    $path=rtrim(str_replace('\\','/',$path),'/');$root=rtrim(str_replace('\\','/',$root),'/');
    if(PHP_OS_FAMILY==='Windows'){$path=strtolower($path);$root=strtolower($root);}
    return $path===$root||str_starts_with($path,$root.'/');
}

function cms_site_sync_peer_url_validate(mixed $value): string
{
    if(!is_string($value))throw new InvalidArgumentException('آدرس سایت مقابل معتبر نیست.');
    $value=trim($value);
    if(strlen($value)>2048||preg_match('/[\x00-\x20\x7f]/',$value)===1)throw new InvalidArgumentException('آدرس سایت مقابل معتبر نیست.');
    $parts=parse_url($value);
    if(!is_array($parts)||!isset($parts['scheme'],$parts['host'])||isset($parts['user'])||isset($parts['pass'])
        ||isset($parts['query'])||isset($parts['fragment'])||isset($parts['path'])&&$parts['path']!=='') {
        throw new InvalidArgumentException('فقط مبدأ HTTPS سایت را وارد کن؛ مسیر API به‌صورت خودکار اضافه می‌شود.');
    }
    if(strtolower((string)$parts['scheme'])!=='https')throw new InvalidArgumentException('اتصال همگام‌سازی فقط از طریق HTTPS مجاز است.');
    $host=strtolower(rtrim(trim((string)$parts['host'],'[]'),'.'));
    if($host===''||$host==='localhost'||preg_match('/\\.(?:localhost|local|internal|lan|home\\.arpa|test|invalid)\\z/D',$host)===1)throw new InvalidArgumentException('آدرس‌های محلی و دامنه‌های داخلی برای اتصال همگام‌سازی مجاز نیستند.');
    if(filter_var($host,FILTER_VALIDATE_IP)!==false
        &&filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)===false)throw new InvalidArgumentException('آدرس IP خصوصی یا رزروشده برای اتصال مجاز نیست.');
    if(filter_var($host,FILTER_VALIDATE_IP)===false&&preg_match('/\\A(?=.{1,253}\\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z]{2,63}\\z/D',$host)!==1)throw new InvalidArgumentException('نام میزبان باید یک دامنه عمومی معتبر باشد.');
    if(isset($parts['port'])&&((int)$parts['port']<1||(int)$parts['port']>65535))throw new InvalidArgumentException('پورت اتصال معتبر نیست.');
    return rtrim($value,'/');
}

function cms_site_sync_peer_resolve(string $peerUrl): array
{
    $parts=parse_url(cms_site_sync_peer_url_validate($peerUrl));
    if(!is_array($parts)||!isset($parts['host']))throw new InvalidArgumentException('مبدأ سایت مقابل معتبر نیست.');
    $host=strtolower(rtrim(trim((string)$parts['host'],'[]'),'.'));$port=(int)($parts['port']??443);
    if(filter_var($host,FILTER_VALIDATE_IP)!==false)return [];
    $addresses=[];
    if(function_exists('dns_get_record')){
        $records=@dns_get_record($host,DNS_A|DNS_AAAA);
        if(is_array($records))foreach($records as $record){
            if(isset($record['ip']))$addresses[]=(string)$record['ip'];
            if(isset($record['ipv6']))$addresses[]=(string)$record['ipv6'];
        }
    }
    if($addresses===[]&&function_exists('gethostbynamel')){$resolved=@gethostbynamel($host);if(is_array($resolved))$addresses=array_merge($addresses,$resolved);}
    $addresses=array_values(array_unique($addresses));
    if($addresses===[])throw new RuntimeException('دامنه سایت مقابل به IP عمومی resolve نشد.');
    foreach($addresses as $address){
        if(filter_var($address,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)===false)throw new RuntimeException('دامنه سایت مقابل به IP خصوصی یا رزروشده resolve می‌شود و اتصال مسدود شد.');
    }
    $ip=$addresses[0];$formatted=str_contains($ip,':')?'['.$ip.']':$ip;
    return [$host.':'.$port.':'.$formatted];
}

function cms_site_sync_peer_config_read(?string $privateRoot = null): array
{
    $workspace=cms_site_sync_workspace($privateRoot);$path=$workspace['peer'];
    if(!file_exists($path))return ['peer_url'=>'','api_key'=>'','peer_name'=>'','configured'=>false];
    if(is_link($path)||!is_file($path)||filesize($path)>16384)throw new RuntimeException('تنظیمات اتصال همگام‌سازی معتبر نیست.');
    $data=json_decode((string)file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
    if(!is_array($data))throw new RuntimeException('ساختار اتصال همگام‌سازی معتبر نیست.');
    $url=cms_site_sync_peer_url_validate($data['peer_url']??'');
    $key=$data['api_key']??'';
    if(!is_string($key)||($key!==''&&preg_match('/\Assk_[A-Za-z0-9_-]{43}\z/D',$key)!==1))throw new RuntimeException('کلید API سایت مقابل معتبر نیست.');
    $name=is_string($data['peer_name']??null)?trim($data['peer_name']):'';
    return ['peer_url'=>$url,'api_key'=>$key,'peer_name'=>substr($name,0,120),'configured'=>$url!==''&&$key!==''];
}

function cms_site_sync_peer_config_save(string $peerUrl,string $apiKey,string $peerName='',?string $privateRoot=null): void
{
    $url=cms_site_sync_peer_url_validate($peerUrl);
    if(preg_match('/\Assk_[A-Za-z0-9_-]{43}\z/D',$apiKey)!==1)throw new InvalidArgumentException('کلید API سایت مقابل معتبر نیست.');
    $peerName=trim($peerName);
    if(strlen($peerName)>120||preg_match('//u',$peerName)!==1)throw new InvalidArgumentException('نام سایت مقابل معتبر نیست.');
    $workspace=cms_site_sync_workspace($privateRoot);
    $json=json_encode(['peer_url'=>$url,'api_key'=>$apiKey,'peer_name'=>$peerName],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $tmp=$workspace['peer'].'.tmp-'.bin2hex(random_bytes(8));
    if(file_put_contents($tmp,$json,LOCK_EX)!==strlen($json)){@unlink($tmp);throw new RuntimeException('ذخیره اتصال سایت مقابل ناموفق بود.');}
    if(PHP_OS_FAMILY!=='Windows')@chmod($tmp,0600);
    if(is_link($workspace['peer'])||!@rename($tmp,$workspace['peer'])){@unlink($tmp);throw new RuntimeException('ثبت امن اتصال سایت مقابل ناموفق بود.');}
}

/** Issue a site-scoped API key. The plaintext is returned once and never stored. */
function cms_site_sync_schema_available(PDO $pdo): bool
{
    static $available = null;
    if ($available !== null) return $available;
    try {
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            $available=(int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('site_sync_api_keys','site_sync_changes','site_sync_idempotency')")->fetchColumn()===3;
        }else{
            $schema=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
            $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=:schema AND TABLE_NAME IN ('site_sync_api_keys','site_sync_changes','site_sync_idempotency') AND TABLE_TYPE='BASE TABLE'");
            $q->execute(['schema'=>$schema]);$available=(int)$q->fetchColumn()===3;
        }
    } catch(Throwable) {$available=false;}
    return $available;
}

function cms_site_sync_api_key_create(PDO $pdo,int $actorId,string $label,array $scopes=['read','write','media:read','media:write'],?string $expiresAt=null): array
{
    if(!cms_site_sync_schema_available($pdo))throw new RuntimeException('برای فعال‌سازی همگام‌سازی، ابتدا مهاجرت دیتابیس ۰۲۵ را اجرا کن.');
    if($actorId<1||$pdo->inTransaction())throw new InvalidArgumentException('کاربر یا وضعیت پایگاه داده معتبر نیست.');
    $label=trim($label);
    if($label===''||strlen($label)>120||preg_match('//u',$label)!==1)throw new InvalidArgumentException('برای کلید API یک نام معتبر وارد کن.');
    $allowed=['read','write','media:read','media:write'];
    $scopes=array_values(array_unique($scopes));
    if($scopes===[]||array_diff($scopes,$allowed)!==[])throw new InvalidArgumentException('سطح دسترسی کلید API معتبر نیست.');
    if($expiresAt!==null){
        $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$expiresAt,new DateTimeZone('UTC'));
        if($date===false||$date->format('Y-m-d H:i:s')!==$expiresAt)throw new InvalidArgumentException('تاریخ انقضای کلید معتبر نیست.');
    }
    $secret='ssk_'.rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
    $keyId=bin2hex(random_bytes(8));$hash=hash('sha256',$secret);
    $statement=$pdo->prepare('INSERT INTO site_sync_api_keys(key_id,key_hash,label,scopes_json,created_by,expires_at) VALUES(:key_id,:key_hash,:label,:scopes,:actor,:expires)');
    $statement->execute(['key_id'=>$keyId,'key_hash'=>$hash,'label'=>$label,
        'scopes'=>json_encode($scopes,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),'actor'=>$actorId,'expires'=>$expiresAt]);
    return ['id'=>(int)$pdo->lastInsertId(),'key_id'=>$keyId,'label'=>$label,'scopes'=>$scopes,'secret'=>$secret];
}

function cms_site_sync_api_keys_list(PDO $pdo): array
{
    if(!cms_site_sync_schema_available($pdo))return [];
    $rows=$pdo->query("SELECT id,key_id,label,scopes_json,created_at,last_used_at,expires_at,revoked_at FROM site_sync_api_keys WHERE label<>'__local_sync__' ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as &$row){$scopes=json_decode((string)$row['scopes_json'],true);$row['scopes']=is_array($scopes)?$scopes:[];unset($row['scopes_json']);}
    unset($row);return $rows;
}

function cms_site_sync_api_key_revoke(PDO $pdo,int $keyId,int $actorId): bool
{
    if($keyId<1||$actorId<1||$pdo->inTransaction())throw new InvalidArgumentException('درخواست لغو کلید معتبر نیست.');
    $q=$pdo->prepare('UPDATE site_sync_api_keys SET revoked_at=CURRENT_TIMESTAMP WHERE id=:id AND revoked_at IS NULL');
    $q->execute(['id'=>$keyId]);return $q->rowCount()===1;
}

function cms_site_sync_api_key_authenticate(PDO $pdo,string $authorization): ?array
{
    if(preg_match('/\ABearer (ssk_[A-Za-z0-9_-]{43})\z/D',$authorization,$match)!==1)return null;
    $hash=hash('sha256',$match[1]);
    $q=$pdo->prepare('SELECT k.id,k.key_id,k.key_hash,k.label,k.scopes_json,k.created_by,k.expires_at,k.revoked_at,u.status AS owner_status
        FROM site_sync_api_keys k LEFT JOIN users u ON u.id=k.created_by WHERE k.key_hash=:hash LIMIT 1');
    $q->execute(['hash'=>$hash]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!is_array($row)||$row['revoked_at']!==null||$row['owner_status']!=='active'||($row['expires_at']!==null&&strtotime((string)$row['expires_at'])<=time())
        ||!hash_equals((string)$row['key_hash'],$hash))return null;
    $scopes=json_decode((string)$row['scopes_json'],true);
    if(!is_array($scopes)||array_diff($scopes,['read','write','media:read','media:write'])!==[])return null;
    $pdo->prepare('UPDATE site_sync_api_keys SET last_used_at=CURRENT_TIMESTAMP WHERE id=:id')->execute(['id'=>$row['id']]);
    $row['scopes']=$scopes;return $row;
}

function cms_site_sync_local_api_key(PDO $pdo,int $actorId): array
{
    $workspace=cms_site_sync_workspace();$path=$workspace['local_key'];$secret='';
    if(!is_link($path)&&is_file($path)&&filesize($path)<=4096){
        $stored=json_decode((string)file_get_contents($path),true);
        if(is_array($stored)&&is_string($stored['secret']??null))$secret=$stored['secret'];
    }
    if($secret!==''){
        $existing=cms_site_sync_api_key_authenticate($pdo,'Bearer '.$secret);
        if(is_array($existing)&&in_array('read',$existing['scopes'],true)&&in_array('write',$existing['scopes'],true)&&in_array('media:write',$existing['scopes'],true))return $existing;
    }
    $created=cms_site_sync_api_key_create($pdo,$actorId,'__local_sync__',['read','write','media:read','media:write']);
    $json=json_encode(['secret'=>$created['secret']],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $tmp=$path.'.tmp-'.bin2hex(random_bytes(8));
    if(file_put_contents($tmp,$json,LOCK_EX)!==strlen($json)){@unlink($tmp);throw new RuntimeException('ذخیره کلید داخلی همگام‌سازی ناموفق بود.');}
    if(PHP_OS_FAMILY!=='Windows')@chmod($tmp,0600);
    if(is_link($path)||!@rename($tmp,$path)){@unlink($tmp);throw new RuntimeException('ثبت کلید داخلی همگام‌سازی ناموفق بود.');}
    $authenticated=cms_site_sync_api_key_authenticate($pdo,'Bearer '.$created['secret']);
    if(!is_array($authenticated))throw new RuntimeException('کلید داخلی همگام‌سازی فعال نشد.');
    return $authenticated;
}

function cms_site_sync_scope_require(array $apiKey,string $scope): void
{
    if(!in_array($scope,$apiKey['scopes']??[],true))throw new RuntimeException('کلید API مجوز لازم برای این عملیات را ندارد.');
}

function cms_site_sync_record_change(PDO $pdo,string $collection,string $recordId,string $state='active',?int $actorId=null): void
{
    $allowed=['content','categories','menus','media','site'];
    if(!in_array($collection,$allowed,true)||$recordId===''||strlen($recordId)>190
        ||preg_match('//u',$recordId)!==1||!in_array($state,['active','deleted'],true)
        ||!cms_site_sync_schema_available($pdo))return;
    $q=$pdo->prepare('INSERT INTO site_sync_changes(collection,record_id,state,actor_id) VALUES(:collection,:record,:state,:actor)');
    $q->execute(['collection'=>$collection,'record'=>$recordId,'state'=>$state,'actor'=>$actorId]);
}

function cms_site_sync_record_data(PDO $pdo,string $collection,string $recordId): ?array
{
    if($collection==='content'){
        require_once __DIR__.'/content_json.php';
        $q=$pdo->prepare('SELECT public_id,content_type,slug,title,excerpt,status,published_at,seo_keyword,seo_title,seo_description,robots FROM content_items WHERE public_id=:id LIMIT 1');
        $q->execute(['id'=>$recordId]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($row))return null;
        $source=cms_content_json_load((string)$row['content_type'],$recordId);$row['content']=$source['document']['content'];
        $cat=$pdo->prepare('SELECT c.slug FROM content_item_categories ic JOIN content_categories c ON c.id=ic.category_id JOIN content_items i ON i.id=ic.content_item_id WHERE i.public_id=:id ORDER BY c.slug');
        $cat->execute(['id'=>$recordId]);$row['category_slugs']=array_values(array_map('strval',$cat->fetchAll(PDO::FETCH_COLUMN)));
        return $row;
    }
    if($collection==='categories'){
        $q=$pdo->prepare('SELECT slug,name,description FROM content_categories WHERE slug=:id LIMIT 1');$q->execute(['id'=>$recordId]);$row=$q->fetch(PDO::FETCH_ASSOC);return is_array($row)?$row:null;
    }
    if($collection==='menus'){
        $q=$pdo->prepare('SELECT id,name,slug,status,custom_html,template_key,overlay_enabled,sticky_enabled FROM site_menus WHERE slug=:id LIMIT 1');
        $q->execute(['id'=>$recordId]);$menu=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($menu))return null;
        $items=$pdo->prepare('SELECT id,parent_id,title,link_type,url,content_id,target,status,sort_order FROM site_menu_items WHERE menu_id=:id ORDER BY sort_order,id');
        $items->execute(['id'=>$menu['id']]);$rows=$items->fetchAll(PDO::FETCH_ASSOC);$stable=[];
        foreach($rows as $index=>$item)$stable[(int)$item['id']]=(string)$index;
        $menu['items']=[];
        foreach($rows as $index=>$item){
            $contentPublicId=null;
            if(!empty($item['content_id'])){$lookup=$pdo->prepare('SELECT public_id FROM content_items WHERE id=:id');$lookup->execute(['id'=>$item['content_id']]);$contentPublicId=$lookup->fetchColumn()?:null;}
            $menu['items'][]=['key'=>(string)$index,'parent_key'=>!empty($item['parent_id'])?($stable[(int)$item['parent_id']]??null):null,
                'title'=>$item['title'],'link_type'=>$item['link_type'],'url'=>$item['url'],'content_public_id'=>$contentPublicId,
                'target'=>$item['target'],'status'=>$item['status'],'sort_order'=>(int)$item['sort_order']];
        }
        unset($menu['id']);return $menu;
    }
    if($collection==='media'){
        require_once __DIR__.'/media_storage.php';
        $q=$pdo->prepare('SELECT public_id,stored_name,original_name,mime_type,file_size,width,height,alt_text,content_sha256 FROM media_items WHERE public_id=:id LIMIT 1');
        $q->execute(['id'=>$recordId]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($row))return null;
        $dirs=cms_media_storage_directories();$file=$dirs['public_files'].DIRECTORY_SEPARATOR.(string)$row['stored_name'];
        if(is_link($file)||!is_file($file)||basename((string)$row['stored_name'])!==(string)$row['stored_name'])return null;
        $hash=(string)($row['content_sha256']??'');if($hash===''||!preg_match('/\A[a-f0-9]{64}\z/D',$hash))$hash=(string)hash_file('sha256',$file);
        unset($row['stored_name'],$row['content_sha256']);$row['sha256']=$hash;return $row;
    }
    if($collection==='site'&&$recordId==='settings'){
        $cols=$pdo->query('SHOW COLUMNS FROM site_settings')->fetchAll(PDO::FETCH_COLUMN);
        $safe=['site_name','site_tagline','language','timezone','contact_email','contact_phone','primary_menu_slug','footer_html','footer_template_key','footer_menu_slug','homepage_page_id','blog_homepage_page_id','favicon_media_public_id','default_article_category_id'];
        $safe=array_values(array_intersect($safe,$cols));$row=$safe===[]?[]:($pdo->query('SELECT '.implode(',',$safe).' FROM site_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC)?:[]);
        foreach(['homepage_page_id'=>'homepage_page_public_id','blog_homepage_page_id'=>'blog_homepage_page_public_id'] as $idCol=>$publicCol){
            $id=$row[$idCol]??null;unset($row[$idCol]);$row[$publicCol]=null;
            if($id!==null){$q=$pdo->prepare('SELECT public_id FROM content_items WHERE id=:id');$q->execute(['id'=>$id]);$row[$publicCol]=$q->fetchColumn()?:null;}
        }
        $categoryId=$row['default_article_category_id']??null;unset($row['default_article_category_id']);$row['default_article_category_slug']=null;
        if($categoryId!==null){$q=$pdo->prepare('SELECT slug FROM content_categories WHERE id=:id');$q->execute(['id'=>$categoryId]);$row['default_article_category_slug']=$q->fetchColumn()?:null;}
        return $row;
    }
    return null;
}

function cms_site_sync_canonicalize(mixed $value): mixed
{
    if(!is_array($value))return $value;
    if(array_is_list($value))return array_map('cms_site_sync_canonicalize',$value);
    ksort($value,SORT_STRING);
    foreach($value as &$child)$child=cms_site_sync_canonicalize($child);
    unset($child);return $value;
}

function cms_site_sync_record_revision(string $collection,string $recordId,string $state,?array $data): string
{
    return hash('sha256',json_encode(cms_site_sync_canonicalize(['collection'=>$collection,'id'=>$recordId,'state'=>$state,'data'=>$data??[]]),
        JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
}

function cms_site_sync_cursor_encode(string $collection,int $after,int $snapshot,string $keyHash): string
{
    $payload=json_encode(['v'=>1,'collection'=>$collection,'after'=>$after,'snapshot'=>$snapshot],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $encoded=rtrim(strtr(base64_encode($payload),'+/','-_'),'=');
    return $encoded.'.'.hash_hmac('sha256',$encoded,$keyHash);
}

function cms_site_sync_cursor_decode(string $cursor,string $collection,string $keyHash): array
{
    $parts=explode('.',$cursor);if(count($parts)!==2||preg_match('/\A[a-f0-9]{64}\z/D',$parts[1])!==1
        ||!hash_equals(hash_hmac('sha256',$parts[0],$keyHash),$parts[1]))throw new InvalidArgumentException('نشانگر صفحه همگام‌سازی معتبر نیست.');
    $raw=base64_decode(strtr($parts[0],'-_','+/').str_repeat('=',(4-strlen($parts[0])%4)%4),true);
    $data=is_string($raw)?json_decode($raw,true):null;
    if(!is_array($data)||($data['v']??null)!==1||($data['collection']??null)!==$collection
        ||!is_int($data['after']??null)||!is_int($data['snapshot']??null)||$data['after']<0||$data['snapshot']<$data['after']) {
        throw new InvalidArgumentException('نشانگر صفحه همگام‌سازی با این مجموعه سازگار نیست.');
    }
    return ['after'=>$data['after'],'snapshot'=>$data['snapshot']];
}

function cms_site_sync_collection_page(PDO $pdo,array $apiKey,string $collection,?string $cursor=null,int $limit=50): array
{
    cms_site_sync_scope_require($apiKey,'read');
    if(!in_array($collection,['content','categories','menus','media','site'],true))throw new InvalidArgumentException('مجموعه داده در allowlist همگام‌سازی نیست.');
    if($limit<1||$limit>CMS_SITE_SYNC_MAX_PAGE)throw new InvalidArgumentException('اندازه صفحه همگام‌سازی خارج از محدوده است.');
    $max=(int)$pdo->query('SELECT COALESCE(MAX(seq),0) FROM site_sync_changes')->fetchColumn();
    $state=$cursor===null?['after'=>0,'snapshot'=>$max]:cms_site_sync_cursor_decode($cursor,$collection,(string)$apiKey['key_hash']);
    if($state['snapshot']>$max)throw new InvalidArgumentException('نسخه snapshot همگام‌سازی دیگر معتبر نیست.');
    $q=$pdo->prepare('SELECT seq,record_id,state,changed_at FROM site_sync_changes WHERE collection=:collection AND seq>:after AND seq<=:snapshot ORDER BY seq LIMIT '.($limit+1));
    $q->execute(['collection'=>$collection,'after'=>$state['after'],'snapshot'=>$state['snapshot']]);$events=$q->fetchAll(PDO::FETCH_ASSOC);
    $hasMore=count($events)>$limit;if($hasMore)array_pop($events);
    $last=$state['after'];$latest=[];
    foreach($events as $event){$last=(int)$event['seq'];$latest[(string)$event['record_id']]=$event;}
    $items=[];
    foreach($latest as $id=>$event){
        $status=(string)$event['state'];$data=$status==='active'?cms_site_sync_record_data($pdo,$collection,$id):null;
        if($status==='active'&&$data===null){$items[]=['id'=>$id,'state'=>'incomplete','revision'=>'','deletedAt'=>null,'data'=>[]];continue;}
        $revision=cms_site_sync_record_revision($collection,$id,$status,$data);
        $items[]=['id'=>$id,'state'=>$status==='deleted'?'deleted':'active','revision'=>$revision,
            'deletedAt'=>$status==='deleted'?(string)$event['changed_at']:null,'data'=>$data??[]];
    }
    return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'collection'=>$collection,'snapshot'=>$state['snapshot'],
        'cursor'=>cms_site_sync_cursor_encode($collection,$last,$state['snapshot'],(string)$apiKey['key_hash']),
        'hasMore'=>$hasMore,'complete'=>!$hasMore,'items'=>$items];
}

function cms_site_sync_table_columns(PDO $pdo,string $table): array
{
    if(preg_match('/\A[a-z_]+\z/D',$table)!==1)return [];
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
        $rows=$pdo->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_map(static fn($row)=>(string)$row['name'],$rows));
    }
    return $pdo->query('SHOW COLUMNS FROM '.$table)->fetchAll(PDO::FETCH_COLUMN);
}

function cms_site_sync_insert_row(PDO $pdo,string $table,array $row): void
{
    if($row===[]||preg_match('/\A[a-z_]+\z/D',$table)!==1)throw new InvalidArgumentException('رکورد همگام‌سازی معتبر نیست.');
    foreach(array_keys($row) as $column)if(preg_match('/\A[a-z_]+\z/D',$column)!==1)throw new InvalidArgumentException('ستون همگام‌سازی معتبر نیست.');
    $columns=array_keys($row);
    $pdo->prepare('INSERT INTO '.$table.'('.implode(',',$columns).') VALUES(:'.implode(',:',$columns).')')->execute($row);
}

function cms_site_sync_apply_record(PDO $pdo,array $apiKey,string $collection,string $id,array $data,array &$jsonChanges): void
{
    require_once __DIR__.'/content_repository.php';
    $actorId=(int)($apiKey['created_by']??0);
    if($actorId<1){$actorId=(int)$pdo->query("SELECT id FROM users WHERE status='active' ORDER BY id LIMIT 1")->fetchColumn();}
    if($actorId<1)throw new RuntimeException('کاربر مدیریتی فعال برای ثبت تغییر پیدا نشد.');

    if($collection==='categories'){
        $allowed=['slug','name','description'];
        if(array_diff(array_keys($data),$allowed)!==[]||($data['slug']??null)!==$id||!cms_content_slug_is_valid($id)
            ||!is_string($data['name']??null)||trim($data['name'])===''||strlen($data['name'])>255
            ||(!is_string($data['description']??null)&&($data['description']??null)!==null))throw new InvalidArgumentException('ساختار دسته‌بندی همگام‌سازی معتبر نیست.');
        $q=$pdo->prepare('SELECT id FROM content_categories WHERE slug=:slug LIMIT 1');$q->execute(['slug'=>$id]);$existing=$q->fetchColumn();
        if($existing===false)$pdo->prepare('INSERT INTO content_categories(name,slug,description) VALUES(:name,:slug,:description)')
            ->execute(['name'=>trim($data['name']),'slug'=>$id,'description'=>$data['description']??null]);
        else $pdo->prepare('UPDATE content_categories SET name=:name,description=:description WHERE id=:id')
            ->execute(['name'=>trim($data['name']),'description'=>$data['description']??null,'id'=>$existing]);
        return;
    }

    if($collection==='content'){
        require_once __DIR__.'/content_repository.php';
        $allowed=['content_type','slug','title','excerpt','status','published_at','seo_keyword','seo_title','seo_description','robots','content','category_slugs'];
        if(array_diff(array_keys($data),$allowed)!==[]||!in_array($data['content_type']??null,['page','article'],true)
            ||!is_string($data['slug']??null)||!cms_content_slug_is_valid($data['slug'])
            ||!is_string($data['title']??null)||trim($data['title'])===''||strlen($data['title'])>1000
            ||!in_array($data['status']??null,['draft','published','scheduled','archived'],true)
            ||!is_array($data['content']??null)||!is_array($data['category_slugs']??[]))throw new InvalidArgumentException('ساختار محتوا برای همگام‌سازی معتبر نیست.');
        $type=$data['content_type'];$old=cms_site_sync_record_data($pdo,'content',$id);
        $sourceHash=null;$oldContent=null;
        if($old!==null){if(($old['content_type']??null)!==$type)throw new RuntimeException('نوع محتوای موجود با نوع محتوای ارسالی متفاوت است.');$source=cms_content_json_load($type,$id);$sourceHash=$source['hash'];$oldContent=$source['document']['content'];}
        $savedSource=cms_content_json_save($type,$id,$data['content'],$sourceHash);
        $jsonChanges[]=$old===null?['type'=>$type,'id'=>$id,'created'=>true,'hash'=>$savedSource['hash']]:['type'=>$type,'id'=>$id,'created'=>false,'content'=>$oldContent];
        $fields=['slug'=>$data['slug'],'title'=>$data['title'],'excerpt'=>$data['excerpt']??null,'status'=>$data['status'],
            'published_at'=>$data['published_at']??null,'seo_keyword'=>$data['seo_keyword']??null,'seo_title'=>$data['seo_title']??null,
            'seo_description'=>$data['seo_description']??null,'robots'=>$data['robots']??'index,follow'];
        if($old===null){
            $fields['public_id']=$id;$fields['content_type']=$type;$fields['author_id']=$actorId;
            $source=cms_content_json_load($type,$id);$fields['source_json_path']=$source['relative_path'];$fields['source_hash']=$source['hash'];
            $columns=cms_site_sync_table_columns($pdo,'content_items');$fields=array_intersect_key($fields,array_flip($columns));
            $keys=array_keys($fields);$pdo->prepare('INSERT INTO content_items('.implode(',',$keys).') VALUES(:'.implode(',:',$keys).')')->execute($fields);
        }else{
            $source=cms_content_json_load($type,$id);$fields['source_hash']=$source['hash'];
            $columns=array_intersect(array_keys($fields),cms_site_sync_table_columns($pdo,'content_items'));
            $set=array_values($columns);$fields['id']=(int)$pdo->query("SELECT id FROM content_items WHERE public_id=".$pdo->quote($id))->fetchColumn();
            $pdo->prepare('UPDATE content_items SET '.implode(',',array_map(static fn($key)=>$key.'=:'.$key,$set)).' WHERE id=:id')
                ->execute(array_intersect_key($fields,array_flip(array_merge($set,['id']))));
        }
        $contentId=(int)$pdo->query('SELECT id FROM content_items WHERE public_id='.$pdo->quote($id))->fetchColumn();
        if($contentId<1)throw new RuntimeException('ثبت شناسه محتوای همگام‌شده ناموفق بود.');
        $pdo->prepare('DELETE FROM content_item_categories WHERE content_item_id=:id')->execute(['id'=>$contentId]);
        foreach($data['category_slugs']??[] as $slug){
            if(!is_string($slug)||!cms_content_slug_is_valid($slug))throw new InvalidArgumentException('شناسه دسته‌بندی محتوا معتبر نیست.');
            $q=$pdo->prepare('SELECT id FROM content_categories WHERE slug=:slug LIMIT 1');$q->execute(['slug'=>$slug]);$categoryId=$q->fetchColumn();
            if($categoryId===false)throw new RuntimeException('دسته‌بندی وابسته پیش از محتوا باید همگام‌سازی شود.');
            $pdo->prepare('INSERT INTO content_item_categories(content_item_id,category_id) VALUES(:content,:category)')
                ->execute(['content'=>$contentId,'category'=>$categoryId]);
        }
        return;
    }

    if($collection==='menus'){
        require_once __DIR__.'/menu_repository.php';
        $allowed=['name','slug','status','custom_html','template_key','overlay_enabled','sticky_enabled','items'];
        if(array_diff(array_keys($data),$allowed)!==[]||($data['slug']??null)!==$id||cms_menu_slug_validate($id)!==$id
            ||!is_string($data['name']??null)||cms_menu_name_validate($data['name'])!==$data['name']||!in_array($data['status']??null,['draft','published'],true)
            ||!is_array($data['items']??null)||count($data['items'])>500)throw new InvalidArgumentException('ساختار منو برای همگام‌سازی معتبر نیست.');
        $q=$pdo->prepare('SELECT id FROM site_menus WHERE slug=:slug LIMIT 1');$q->execute(['slug'=>$id]);$menuId=$q->fetchColumn();
        $fields=['name'=>$data['name'],'slug'=>$id,'status'=>$data['status']];
        foreach(['custom_html','template_key','overlay_enabled','sticky_enabled'] as $key)if(array_key_exists($key,$data))$fields[$key]=$data[$key];
        if($menuId===false){cms_site_sync_insert_row($pdo,'site_menus',array_intersect_key($fields,array_flip(cms_site_sync_table_columns($pdo,'site_menus'))));$menuId=(int)$pdo->lastInsertId();}
        else{$sets=array_values(array_intersect(array_keys($fields),cms_site_sync_table_columns($pdo,'site_menus')));
            $fields['id']=(int)$menuId;$pdo->prepare('UPDATE site_menus SET '.implode(',',array_map(static fn($key)=>$key.'=:'.$key,$sets)).' WHERE id=:id')->execute(array_intersect_key($fields,array_flip(array_merge($sets,['id']))));
            $pdo->prepare('DELETE FROM site_menu_items WHERE menu_id=:id')->execute(['id'=>$menuId]);}
        $mapped=[];$pending=$data['items'];$round=0;
        while($pending!==[]&&$round++<=count($data['items'])){
            $next=[];
            foreach($pending as $item){
                if(!is_array($item)||!is_string($item['key']??null)||$item['key']===''||!is_string($item['title']??null))throw new InvalidArgumentException('آیتم منو معتبر نیست.');
                $parent=$item['parent_key']??null;if($parent!==null&&!isset($mapped[(string)$parent])){$next[]=$item;continue;}
                $linkType=$item['link_type']??'static';$contentId=null;$url=(string)($item['url']??'');
                if(!in_array($linkType,['static','dynamic'],true))throw new InvalidArgumentException('نوع پیوند منو معتبر نیست.');
                if($linkType==='dynamic'){
                    $publicId=$item['content_public_id']??null;if(!is_string($publicId)||$publicId==='')throw new InvalidArgumentException('شناسه برگه پیوند پویا معتبر نیست.');
                    $q=$pdo->prepare("SELECT id,slug FROM content_items WHERE public_id=:id AND content_type='page' AND status='published'");$q->execute(['id'=>$publicId]);$page=$q->fetch(PDO::FETCH_ASSOC);
                    if(!is_array($page))throw new RuntimeException('برگه منتشرشده وابسته به منو پیدا نشد.');
                    $contentId=(int)$page['id'];$url='/page/'.rawurlencode((string)$page['slug']).'/';
                }else{
                    if(($item['content_public_id']??null)!==null&&($item['content_public_id']??'')!=='')throw new InvalidArgumentException('پیوند ثابت نباید شناسه محتوا داشته باشد.');
                    $url=cms_menu_url_validate($url);
                }
                $target=$item['target']??'_self';$itemStatus=$item['status']??'active';
                if(!in_array($target,['_self','_blank'],true)||!in_array($itemStatus,['active','disabled'],true))throw new InvalidArgumentException('وضعیت یا مقصد پیوند منو معتبر نیست.');
                $row=['menu_id'=>(int)$menuId,'parent_id'=>$parent===null?null:$mapped[(string)$parent],'title'=>cms_menu_name_validate($item['title']),
                    'link_type'=>$linkType,'url'=>$url,'content_id'=>$contentId,'target'=>$target,'status'=>$itemStatus,'sort_order'=>(int)($item['sort_order']??0)];
                cms_site_sync_insert_row($pdo,'site_menu_items',array_intersect_key($row,array_flip(cms_site_sync_table_columns($pdo,'site_menu_items'))));
                $mapped[$item['key']]=(int)$pdo->lastInsertId();
            }
            $pending=$next;
        }
        if($pending!==[])throw new InvalidArgumentException('ساختار والد و فرزند منو معتبر نیست.');
        return;
    }

    if($collection==='site'&&$id==='settings'){
        $allowed=['site_name','site_tagline','language','timezone','contact_email','contact_phone','primary_menu_slug','footer_html','footer_template_key','footer_menu_slug',
            'homepage_page_public_id','blog_homepage_page_public_id','favicon_media_public_id','default_article_category_slug'];
        if(array_diff(array_keys($data),$allowed)!==[])throw new InvalidArgumentException('فیلد تنظیمات سایت مجاز نیست.');
        $values=[];
        foreach(['site_name'=>255,'site_tagline'=>500,'contact_phone'=>80,'footer_template_key'=>100] as $key=>$max){
            if(array_key_exists($key,$data)){
                if($data[$key]!==null&&(!is_string($data[$key])||strlen($data[$key])>$max))throw new InvalidArgumentException('یکی از فیلدهای عمومی سایت معتبر نیست.');
                $values[$key]=$data[$key];
            }
        }
        if(array_key_exists('contact_email',$data)){
            if($data['contact_email']!==null&&(!is_string($data['contact_email'])||strlen($data['contact_email'])>254
                ||($data['contact_email']!==''&&filter_var($data['contact_email'],FILTER_VALIDATE_EMAIL)===false)))throw new InvalidArgumentException('ایمیل عمومی سایت معتبر نیست.');
            $values['contact_email']=$data['contact_email'];
        }
        if(array_key_exists('language',$data)){
            if(!is_string($data['language'])||preg_match('/\A[a-z]{2,3}(?:-[A-Z]{2})?\z/D',$data['language'])!==1)throw new InvalidArgumentException('زبان سایت معتبر نیست.');
            $values['language']=$data['language'];
        }
        if(array_key_exists('timezone',$data)){
            if(!is_string($data['timezone'])||!in_array($data['timezone'],DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true))throw new InvalidArgumentException('منطقه زمانی سایت معتبر نیست.');
            $values['timezone']=$data['timezone'];
        }
        if(array_key_exists('footer_html',$data)){
            if($data['footer_html']!==null&&(!is_string($data['footer_html'])||strlen($data['footer_html'])>200000))throw new InvalidArgumentException('HTML فوتر بیش از حد مجاز است.');
            $values['footer_html']=$data['footer_html'];
        }
        foreach(['primary_menu_slug','footer_menu_slug'] as $menuField){
            if(array_key_exists($menuField,$data)){
                $slug=$data[$menuField];
                if($slug!==null&&$slug!==''){
                    if(!is_string($slug)||cms_menu_slug_validate($slug)!==$slug)throw new InvalidArgumentException('شناسه منوی تنظیمات سایت معتبر نیست.');
                    $q=$pdo->prepare('SELECT slug FROM site_menus WHERE slug=:slug LIMIT 1');$q->execute(['slug'=>$slug]);
                    if($q->fetchColumn()===false)throw new InvalidArgumentException('منوی انتخاب‌شده باید پیش از تنظیمات سایت همگام‌سازی شود.');
                }
                $values[$menuField]=$slug;
            }
        }
        foreach(['homepage_page_public_id'=>'homepage_page_id','blog_homepage_page_public_id'=>'blog_homepage_page_id'] as $source=>$target){
            if(array_key_exists($source,$data)){
                $publicId=$data[$source];$values[$target]=null;
                if($publicId!==null&&$publicId!==''){
                    if(!is_string($publicId))throw new InvalidArgumentException('شناسه برگه تنظیمات سایت معتبر نیست.');
                    $q=$pdo->prepare("SELECT id FROM content_items WHERE public_id=:id AND content_type='page' AND status='published'");$q->execute(['id'=>$publicId]);
                    $values[$target]=$q->fetchColumn()?:throw new InvalidArgumentException('برگه وابسته باید پیش از تنظیمات سایت همگام‌سازی و منتشر شود.');
                }
            }
        }
        if(array_key_exists('favicon_media_public_id',$data)){
            $publicId=$data['favicon_media_public_id'];$values['favicon_media_public_id']=$publicId;
            if($publicId!==null&&$publicId!==''){
                if(!is_string($publicId))throw new InvalidArgumentException('شناسه فاوآیکون معتبر نیست.');
                $q=$pdo->prepare('SELECT public_id FROM media_items WHERE public_id=:id LIMIT 1');$q->execute(['id'=>$publicId]);
                if($q->fetchColumn()===false)throw new InvalidArgumentException('رسانه فاوآیکون باید پیش از تنظیمات سایت همگام‌سازی شود.');
            }
        }
        if(array_key_exists('default_article_category_slug',$data)){
            $slug=$data['default_article_category_slug'];$values['default_article_category_id']=null;
            if($slug!==null&&$slug!==''){
                if(!is_string($slug))throw new InvalidArgumentException('شناسه دسته پیش‌فرض معتبر نیست.');
                $q=$pdo->prepare('SELECT id FROM content_categories WHERE slug=:slug LIMIT 1');$q->execute(['slug'=>$slug]);
                $values['default_article_category_id']=$q->fetchColumn()?:throw new InvalidArgumentException('دسته پیش‌فرض باید پیش از تنظیمات سایت همگام‌سازی شود.');
            }
        }
        $columns=array_intersect(array_keys($values),cms_site_sync_table_columns($pdo,'site_settings'));
        if($columns!==[]){$sets=array_values($columns);$pdo->prepare('UPDATE site_settings SET '.implode(',',array_map(static fn($key)=>$key.'=:'.$key,$sets)).' WHERE id=1')->execute(array_intersect_key($values,array_flip($sets)));}
        return;
    }
    throw new InvalidArgumentException('این مجموعه برای اعمال داده پشتیبانی نمی‌شود.');
}

function cms_site_sync_api_key_lock(PDO $pdo,array $apiKey,string $scope): void
{
    $keyId=(int)($apiKey['id']??0);
    if($keyId<1||!$pdo->inTransaction())throw new RuntimeException('کلید API برای اعمال تغییرات معتبر نیست.');
    $sql='SELECT key_hash,scopes_json,revoked_at,expires_at FROM site_sync_api_keys WHERE id=:id LIMIT 1';
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')$sql.=' FOR UPDATE';
    $q=$pdo->prepare($sql);
    $q->execute(['id'=>$keyId]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!is_array($row)||$row['revoked_at']!==null||($row['expires_at']!==null&&strtotime((string)$row['expires_at'].' UTC')<=time())
        ||!hash_equals((string)$row['key_hash'],(string)($apiKey['key_hash']??'')))throw new RuntimeException('کلید API در حین عملیات لغو یا منقضی شده است.');
    $scopes=json_decode((string)$row['scopes_json'],true);
    if(!is_array($scopes)||!in_array($scope,$scopes,true))throw new RuntimeException('سطح دسترسی کلید API در حین عملیات تغییر کرده است.');
}

function cms_site_sync_apply_batch(PDO $pdo,array $apiKey,array $payload,string $idempotencyKey): array
{
    cms_site_sync_scope_require($apiKey,'write');
    if($pdo->inTransaction())throw new RuntimeException('تراکنش دیگری در حال اجراست.');
    if(preg_match('/\A[a-f0-9]{64}\z/D',$idempotencyKey)!==1)throw new InvalidArgumentException('کلید تکرارپذیری عملیات معتبر نیست.');
    if(($payload['apiVersion']??null)!==CMS_SITE_SYNC_API_VERSION
        ||!is_string($payload['batchId']??null)||preg_match('/\A[a-f0-9]{32}\z/D',$payload['batchId'])!==1
        ||!is_array($payload['items']??null)||!array_is_list($payload['items'])||count($payload['items'])<1||count($payload['items'])>CMS_SITE_SYNC_MAX_BATCH) {
        throw new InvalidArgumentException('ساختار دسته همگام‌سازی معتبر نیست.');
    }
    $payloadHash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    $jsonChanges=[];
    $pdo->beginTransaction();
    try{
        cms_site_sync_api_key_lock($pdo,$apiKey,'write');
        $actorId=(int)($apiKey['created_by']??0);
        if($actorId<1||!function_exists('cms_authorization_lock_permission')
            ||!cms_authorization_lock_permission($pdo,$actorId,'settings.manage'))throw new RuntimeException('مجوز مدیریت تنظیمات برای این کلید لغو شده است.');
        $existing=$pdo->prepare('SELECT payload_hash,response_json FROM site_sync_idempotency WHERE api_key_id=:id AND idempotency_key=:key LIMIT 1');
        $existing->execute(['id'=>$apiKey['id'],'key'=>$idempotencyKey]);$prior=$existing->fetch(PDO::FETCH_ASSOC);
        if(is_array($prior)){
            if(!hash_equals((string)$prior['payload_hash'],$payloadHash))throw new CmsSiteSyncConflictException('کلید تکرارپذیری با محتوای دیگری استفاده شده است.');
            $response=json_decode((string)$prior['response_json'],true,16,JSON_THROW_ON_ERROR);$pdo->commit();
            if(!is_array($response))throw new RuntimeException('پاسخ ذخیره‌شده عملیات معتبر نیست.');
            $response['replayed']=true;return $response;
        }
        $items=$payload['items'];
        $order=['categories'=>0,'content'=>1,'menus'=>2,'site'=>3,'media'=>4];
        usort($items,static fn($a,$b)=>($order[$a['collection']??'media']??9)<=>($order[$b['collection']??'media']??9));
        $results=[];
        foreach($items as $item){
            if(!is_array($item)||!is_string($item['collection']??null)||!is_string($item['id']??null)
                ||!in_array($item['collection'],['content','categories','menus','site'],true)
                ||!in_array($item['state']??null,['active'],true)||!is_array($item['data']??null)
                ||!is_string($item['revision']??null)||preg_match('/\A[a-f0-9]{64}\z/D',$item['revision'])!==1
                ||(($item['expectedRevision']??null)!==null&&(!is_string($item['expectedRevision'])||preg_match('/\A[a-f0-9]{64}\z/D',$item['expectedRevision'])!==1))) {
                throw new InvalidArgumentException('یکی از رکوردهای دسته همگام‌سازی معتبر نیست.');
            }
            $collection=$item['collection'];$id=$item['id'];$current=cms_site_sync_record_data($pdo,$collection,$id);
            $currentRevision=$current===null?null:cms_site_sync_record_revision($collection,$id,'active',$current);
            if($currentRevision!==($item['expectedRevision']??null))throw new CmsSiteSyncConflictException('تعارض نسخه: یکی از رکوردهای مقصد از زمان بررسی تغییر کرده است.');
            $revision=cms_site_sync_record_revision($collection,$id,'active',$item['data']);
            if(!hash_equals($revision,$item['revision']))throw new InvalidArgumentException('اثر انگشت رکورد ارسالی معتبر نیست.');
            cms_site_sync_apply_record($pdo,$apiKey,$collection,$id,$item['data'],$jsonChanges);
            $stored=cms_site_sync_record_data($pdo,$collection,$id);
            if(!is_array($stored)||!hash_equals($revision,cms_site_sync_record_revision($collection,$id,'active',$stored))) {
                throw new RuntimeException('داده ذخیره‌شده با نسخه ارسالی یکسان نیست؛ تراکنش لغو شد.');
            }
            cms_site_sync_record_change($pdo,$collection,$id,'active',isset($apiKey['created_by'])?(int)$apiKey['created_by']:null);
            $results[]=['collection'=>$collection,'id'=>$id,'revision'=>$revision,'state'=>'active'];
        }
        $response=['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'atomic'=>true,'batchId'=>$payload['batchId'],'applied'=>count($results),'items'=>$results,'replayed'=>false];
        $pdo->prepare('INSERT INTO site_sync_idempotency(api_key_id,idempotency_key,payload_hash,response_json) VALUES(:id,:key,:hash,:response)')
            ->execute(['id'=>$apiKey['id'],'key'=>$idempotencyKey,'hash'=>$payloadHash,'response'=>json_encode($response,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);
        $pdo->commit();return $response;
    }catch(Throwable $exception){
        if($pdo->inTransaction())$pdo->rollBack();
        foreach(array_reverse($jsonChanges) as $change){
            try{
                if($change['created']??false)cms_content_json_discard_created($change['type'],$change['id'],$change['hash']);
                else{$current=cms_content_json_load($change['type'],$change['id']);$restored=cms_content_json_save($change['type'],$change['id'],$change['content'],$current['hash']);
                    $pdo->beginTransaction();$update=$pdo->prepare('UPDATE content_items SET source_hash=:hash WHERE public_id=:id');$update->execute(['hash'=>$restored['hash'],'id'=>$change['id']]);$pdo->commit();}
            }catch(Throwable $restore){error_log('Kaveh site sync JSON rollback failed: '.get_class($restore));}
        }
        throw $exception;
    }
}

function cms_site_sync_collect_local_items(PDO $pdo): array
{
    $apiKey=['scopes'=>['read'],'key_hash'=>hash('sha256','kaveh-local-sync-snapshot')];$all=[];
    foreach(['content','categories','menus','media','site'] as $collection){
        $cursor=null;$pages=0;$limit=match($collection){'content'=>1,'menus'=>5,'media'=>20,'categories'=>50,default=>1};
        do{
            $page=cms_site_sync_collection_page($pdo,$apiKey,$collection,$cursor,$limit);
            foreach($page['items'] as $item)$all[$collection][(string)$item['id']]=$item;
            $cursor=$page['cursor'];$pages++;
            if($pages>1000)throw new RuntimeException('تعداد صفحه‌های تغییرات لوکال بیش از حد مجاز است.');
        }while($page['hasMore']);
    }
    return $all;
}

function cms_site_sync_collect_remote_items(): array
{
    $all=[];
    foreach(['content','categories','menus','media','site'] as $collection){
        $cursor=null;$pages=0;$limit=20;
        do{
            $query=['limit'=>$limit];if($cursor!==null)$query['cursor']=$cursor;
            try{$page=cms_site_sync_http_request('GET','collections/'.$collection.'/changes',$query);}
            catch(RuntimeException $exception){
                if(str_contains($exception->getMessage(),'HTTP 413')&&$limit>1){$limit=max(1,intdiv($limit,2));continue;}
                if(str_contains($exception->getMessage(),'HTTP 413'))throw new RuntimeException('یک رکورد از سقف ۵ مگابایت API بزرگ‌تر است و باید جداگانه بررسی شود.');
                throw $exception;
            }
            if(($page['collection']??null)!==$collection||!is_array($page['items']??null)||!is_bool($page['hasMore']??null))throw new RuntimeException('صفحه تغییرات سایت مقابل معتبر نیست.');
            foreach($page['items'] as $item){if(!is_array($item)||!is_string($item['id']??null))throw new RuntimeException('رکورد دریافتی سایت مقابل معتبر نیست.');$all[$collection][$item['id']]=$item;}
            $cursor=is_string($page['cursor']??null)?$page['cursor']:null;$pages++;
            if($pages>1000)throw new RuntimeException('تعداد صفحه‌های تغییرات سایت مقابل بیش از حد مجاز است.');
        }while($page['hasMore']);
    }
    return $all;
}

function cms_site_sync_compare(PDO $pdo): array
{
    $local=cms_site_sync_collect_local_items($pdo);$remote=cms_site_sync_collect_remote_items();$changes=[];
    foreach(['content','categories','menus','media','site'] as $collection){
        $ids=array_unique(array_merge(array_keys($local[$collection]??[]),array_keys($remote[$collection]??[])));
        foreach($ids as $id){
            $left=$local[$collection][$id]??null;$right=$remote[$collection][$id]??null;
            $leftState=is_array($left)?(string)($left['state']??'incomplete'):'missing';
            $rightState=is_array($right)?(string)($right['state']??'incomplete'):'missing';
            if($leftState==='incomplete'||$rightState==='incomplete')throw new RuntimeException('یکی از رکوردها ناقص است؛ همگام‌سازی برای جلوگیری از حذف ناخواسته متوقف شد.');
            if($leftState===$rightState&&$leftState==='deleted')continue;
            if($leftState===$rightState&&$leftState==='active'&&hash_equals((string)$left['revision'],(string)$right['revision']))continue;
            $state='different';
            if($leftState==='deleted'||$rightState==='deleted')$state='delete-conflict';
            elseif($leftState==='missing')$state='only-remote';
            elseif($rightState==='missing')$state='only-local';
            $data=is_array($left['data']??null)?$left['data']:(is_array($right['data']??null)?$right['data']:[]);
            $label=(string)($data['title']??$data['name']??$data['original_name']??($collection==='site'?'تنظیمات سایت':$id));
            $changes[]=['collection'=>$collection,'id'=>(string)$id,'state'=>$state,'label'=>mb_substr($label,0,160,'UTF-8'),
                'local'=>$left,'remote'=>$right];
        }
    }
    usort($changes,static fn($a,$b)=>[$a['collection'],$a['label'],$a['id']]<=>[$b['collection'],$b['label'],$b['id']]);
    if(count($changes)>5000)throw new RuntimeException('تعداد تغییرات برای یک مرحله بیش از حد مجاز است؛ ابتدا داده‌ها را در چند بخش همگام‌سازی کنید.');
    return $changes;
}

function cms_site_sync_local_media_read(PDO $pdo,string $publicId): array
{
    require_once __DIR__.'/media_storage.php';
    if(!cms_media_public_id_is_valid($publicId))throw new InvalidArgumentException('شناسه رسانه معتبر نیست.');
    $q=$pdo->prepare('SELECT stored_name,original_name,mime_type,file_size,width,height,alt_text,content_sha256 FROM media_items WHERE public_id=:id LIMIT 1');
    $q->execute(['id'=>$publicId]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!is_array($row))throw new RuntimeException('رسانه لوکال پیدا نشد.');
    $stored=(string)$row['stored_name'];
    if($stored===''||basename($stored)!==$stored||str_contains($stored,'..')||str_contains($stored,'/')||str_contains($stored,'\\'))throw new RuntimeException('مسیر رسانه لوکال معتبر نیست.');
    $dirs=cms_media_storage_directories();$file=$dirs['public_files'].DIRECTORY_SEPARATOR.$stored;
    if(is_link($file)||!is_file($file)||realpath(dirname($file))!==realpath($dirs['public_files']))throw new RuntimeException('فایل رسانه لوکال امن یا در دسترس نیست.');
    $bytes=file_get_contents($file);if(!is_string($bytes)||$bytes==='')throw new RuntimeException('خواندن فایل رسانه لوکال ناموفق بود.');
    $hash=hash('sha256',$bytes);
    if(is_string($row['content_sha256'])&&$row['content_sha256']!==''&&!hash_equals((string)$row['content_sha256'],$hash))throw new RuntimeException('SHA-256 رسانه لوکال با دیتابیس یکسان نیست.');
    return ['bytes'=>$bytes,'metadata'=>['sha256'=>$hash,'mime'=>$row['mime_type'],'name'=>$row['original_name'],
        'alt'=>$row['alt_text']??'','width'=>$row['width'],'height'=>$row['height']]];
}

function cms_site_sync_http_media_request(string $method,string $publicId,?string $bytes=null,array $metadata=[],?string $expectedSha256=null,?string $expectedRevision=null): array|string
{
    require_once __DIR__.'/media_storage.php';
    $config=cms_site_sync_peer_config_read();
    if(!$config['configured']||!function_exists('curl_init'))throw new RuntimeException('اتصال یا cURL برای انتقال رسانه در دسترس نیست.');
    if(!cms_media_public_id_is_valid($publicId))throw new InvalidArgumentException('شناسه رسانه معتبر نیست.');
    $url=$config['peer_url'].'/api/site-sync/v1/media/'.rawurlencode($publicId);
    $headers=['Authorization: Bearer '.$config['api_key'],'Accept: application/json, application/octet-stream'];
    if($method==='PUT'){
        if(!is_string($bytes)||$bytes===''||strlen($bytes)>CMS_MEDIA_MAX_VIDEO_BYTES)throw new InvalidArgumentException('حجم رسانه برای انتقال معتبر نیست.');
        $headers[]='Content-Type: application/octet-stream';
        $headers[]='X-Media-SHA256: '.(string)($metadata['sha256']??'');
        $headers[]='X-Media-Mime: '.(string)($metadata['mime']??'');
        $headers[]='X-Media-Name: '.rawurlencode((string)($metadata['name']??'media.bin'));
        $headers[]='X-Media-Alt: '.rawurlencode((string)($metadata['alt']??''));
        if(isset($metadata['width']))$headers[]='X-Media-Width: '.(string)$metadata['width'];
        if(isset($metadata['height']))$headers[]='X-Media-Height: '.(string)$metadata['height'];
        if($expectedSha256!==null)$headers[]='X-Media-Expected-Sha256: '.$expectedSha256;
        if($expectedRevision!==null)$headers[]='X-Media-Expected-Revision: '.$expectedRevision;
    }elseif($method!=='GET')throw new InvalidArgumentException('روش انتقال رسانه معتبر نیست.');
    $ch=curl_init($url);if($ch===false)throw new RuntimeException('ساخت اتصال رسانه ناموفق بود.');
    curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_POSTFIELDS=>$method==='PUT'?$bytes:'',
        CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>180,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_MAXFILESIZE=>CMS_MEDIA_MAX_VIDEO_BYTES]);
    $response=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$type=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);$error=curl_error($ch);curl_close($ch);
    if(!is_string($response)||$status<200||$status>=300)throw new RuntimeException('انتقال فایل رسانه ناموفق بود (HTTP '.$status.'). '.substr((string)$error,0,120));
    if($method==='GET'){
        if(strlen($response)>CMS_MEDIA_MAX_VIDEO_BYTES||$response===''||str_starts_with(strtolower($type),'application/json'))throw new RuntimeException('پاسخ فایل رسانه معتبر نیست.');
        return $response;
    }
    if(strlen($response)>65536||!str_starts_with(strtolower($type),'application/json'))throw new RuntimeException('پاسخ ثبت رسانه معتبر نیست.');
    $decoded=json_decode($response,true,16,JSON_THROW_ON_ERROR);
    if(!is_array($decoded)||($decoded['apiVersion']??null)!==CMS_SITE_SYNC_API_VERSION)throw new RuntimeException('نسخه API انتقال رسانه سازگار نیست.');
    return $decoded;
}

/** Store an authenticated binary after MIME, size, hash and overwrite-precondition checks. */
function cms_site_sync_media_upload(PDO $pdo,array $apiKey,string $publicId,string $bytes,array $headers): array
{
    cms_site_sync_scope_require($apiKey,'media:write');
    require_once __DIR__.'/media_storage.php';
    if(!cms_media_public_id_is_valid($publicId)||$bytes===''||strlen($bytes)>CMS_MEDIA_MAX_VIDEO_BYTES)throw new InvalidArgumentException('شناسه یا حجم رسانه معتبر نیست.');
    $hash=strtolower((string)($headers['sha256']??''));$mime=(string)($headers['mime']??'');
    if(preg_match('/\A[a-f0-9]{64}\z/D',$hash)!==1||!hash_equals($hash,hash('sha256',$bytes)))throw new InvalidArgumentException('SHA-256 فایل رسانه معتبر نیست.');
    $extension=match($mime){'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','video/mp4'=>'mp4','video/webm'=>'webm',default=>throw new InvalidArgumentException('نوع رسانه پشتیبانی نمی‌شود.')};
    $limit=str_starts_with($mime,'image/')?CMS_MEDIA_MAX_BYTES:CMS_MEDIA_MAX_VIDEO_BYTES;
    if(strlen($bytes)>$limit||(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes)!==$mime)throw new InvalidArgumentException('نوع یا حجم رسانه معتبر نیست.');
    $name=cms_media_original_name((string)($headers['name']??('media.'.$extension)));
    $alt=cms_media_alt_text_validate((string)($headers['alt']??''));
    $width=isset($headers['width'])?filter_var($headers['width'],FILTER_VALIDATE_INT):null;
    $height=isset($headers['height'])?filter_var($headers['height'],FILTER_VALIDATE_INT):null;
    if(($width!==null&&($width===false||$width<1||$width>CMS_MEDIA_MAX_DIMENSION))
        ||($height!==null&&($height===false||$height<1||$height>CMS_MEDIA_MAX_DIMENSION))
        ||($width!==null&&$height!==null&&$width*$height>CMS_MEDIA_MAX_PIXELS))throw new InvalidArgumentException('ابعاد رسانه معتبر نیست.');
    if(str_starts_with($mime,'image/')){
        $image=@getimagesizefromstring($bytes);
        if(!is_array($image)||($image['mime']??'')!==$mime||$image[0]>CMS_MEDIA_MAX_DIMENSION||$image[1]>CMS_MEDIA_MAX_DIMENSION
            ||($image[0]*$image[1])>CMS_MEDIA_MAX_PIXELS)throw new InvalidArgumentException('ساختار تصویر معتبر نیست.');
        $width=(int)$image[0];$height=(int)$image[1];
    }else{
        $signature=substr($bytes,0,12);
        $validMp4=$mime==='video/mp4'&&strlen($signature)>=8&&substr($signature,4,4)==='ftyp';
        $validWebm=$mime==='video/webm'&&str_starts_with($signature,"\x1A\x45\xDF\xA3");
        if(!$validMp4&&!$validWebm)throw new InvalidArgumentException('امضای محتوای ویدئو معتبر نیست.');
    }
    $actorId=(int)($apiKey['created_by']??0);if($actorId<1)throw new RuntimeException('کاربر مالک کلید API دیگر معتبر نیست.');
    $dirs=cms_media_storage_directories();$newName='s'.strtolower($publicId).'-'.substr(bin2hex(random_bytes(8)),0,16).'.'.$extension;
    $newPath=$dirs['public_files'].DIRECTORY_SEPARATOR.$newName;$oldPath=null;$created=false;$tmpPath=null;$commitAttempted=false;
    try{
        $pdo->beginTransaction();
        cms_site_sync_api_key_lock($pdo,$apiKey,'media:write');
        if(!function_exists('cms_authorization_lock_permission')||!cms_authorization_lock_permission($pdo,$actorId,'media.manage'))throw new RuntimeException('مجوز مدیریت رسانه برای این کلید لغو شده است.');
        $q=$pdo->prepare('SELECT id,stored_name,content_sha256,original_name,mime_type,file_size,width,height,alt_text FROM media_items WHERE public_id=:id LIMIT 1 FOR UPDATE');$q->execute(['id'=>$publicId]);$old=$q->fetch(PDO::FETCH_ASSOC);
        if(is_array($old)){
            $oldStored=(string)$old['stored_name'];
            if($oldStored===''||basename($oldStored)!==$oldStored||str_contains($oldStored,'..')||str_contains($oldStored,'/')||str_contains($oldStored,'\\'))throw new RuntimeException('مسیر رسانه مقصد معتبر نیست.');
            $oldPath=$dirs['public_files'].DIRECTORY_SEPARATOR.$oldStored;
            $oldHash=(string)($old['content_sha256']??'');
            if($oldHash===''&&!is_link($oldPath)&&is_file($oldPath))$oldHash=(string)hash_file('sha256',$oldPath);
            if(is_link($oldPath)||!is_file($oldPath)||realpath(dirname($oldPath))!==realpath($dirs['public_files']))throw new RuntimeException('فایل رسانه مقصد امن یا در دسترس نیست.');
            $actualOldHash=(string)hash_file('sha256',$oldPath);
            if($oldHash===''||!hash_equals($oldHash,$actualOldHash))throw new RuntimeException('SHA-256 فایل فعلی رسانه با رکورد دیتابیس یکسان نیست.');
            $sameFile=hash_equals($oldHash,$hash);
            $sameMetadata=(string)$old['original_name']===$name&&(string)$old['mime_type']===$mime
                &&(int)$old['file_size']===strlen($bytes)&&($old['width']===null?$width===null:(int)$old['width']===$width)
                &&($old['height']===null?$height===null:(int)$old['height']===$height)&&(string)$old['alt_text']===$alt;
            if($sameFile&&$sameMetadata){$pdo->commit();return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'public_id'=>$publicId,'sha256'=>$hash,'unchanged'=>true];}
            $currentData=cms_site_sync_record_data($pdo,'media',$publicId);
            $currentRevision=is_array($currentData)?cms_site_sync_record_revision('media',$publicId,'active',$currentData):'';
            $expectedRevision=strtolower((string)($headers['expected_revision']??''));
            if($expectedRevision===''||$currentRevision===''||!hash_equals($currentRevision,$expectedRevision))throw new CmsSiteSyncConflictException('فراداده یا فایل رسانه مقصد پس از مقایسه تغییر کرده است؛ دوباره مقایسه کن.');
            $expected=strtolower((string)($headers['expected_sha256']??''));
            if($expected===''||!hash_equals($oldHash,$expected))throw new CmsSiteSyncConflictException('نسخه باینری رسانه مقصد پس از مقایسه تغییر کرده است؛ دوباره مقایسه کن.');
            if($sameFile){
                $pdo->prepare('UPDATE media_items SET original_name=:name,mime_type=:mime,file_size=:size,width=:width,height=:height,alt_text=:alt WHERE id=:id')
                    ->execute(['name'=>$name,'mime'=>$mime,'size'=>strlen($bytes),'width'=>$width,'height'=>$height,'alt'=>$alt,'id'=>$old['id']]);
                cms_site_sync_record_change($pdo,'media',$publicId,'active',$actorId);$pdo->commit();
                return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'public_id'=>$publicId,'sha256'=>$hash,'metadata_updated'=>true];
            }
        }elseif((($headers['expected_sha256']??null)!==null&&$headers['expected_sha256']!=='')||(($headers['expected_revision']??null)!==null&&$headers['expected_revision']!=='')){
            throw new CmsSiteSyncConflictException('رسانه مقصد پس از بررسی ایجاد شده است؛ دوباره مقایسه کن.');
        }
        $tmpPath=$dirs['temporary'].DIRECTORY_SEPARATOR.'sync-'.bin2hex(random_bytes(16)).'.tmp';
        if(file_put_contents($tmpPath,$bytes,LOCK_EX)!==strlen($bytes)||is_link($tmpPath)||(new finfo(FILEINFO_MIME_TYPE))->file($tmpPath)!==$mime)throw new RuntimeException('ذخیره موقت رسانه همگام‌شده ناموفق بود.');
        if(PHP_OS_FAMILY!=='Windows'&&!@chmod($tmpPath,0600))throw new RuntimeException('تنظیم مجوز فایل موقت رسانه ناموفق بود.');
        if(file_exists($newPath)||is_link($newPath)||!@rename($tmpPath,$newPath))throw new RuntimeException('انتقال فایل رسانه به پوشه مقصد ناموفق بود.');
        $tmpPath=null;$created=true;
        if(PHP_OS_FAMILY!=='Windows'&&!@chmod($newPath,0644))throw new RuntimeException('تنظیم مجوز فایل رسانه عمومی ناموفق بود.');
        if((int)filesize($newPath)!==strlen($bytes)||!hash_equals($hash,(string)hash_file('sha256',$newPath)))throw new RuntimeException('بررسی فایل رسانه پس از انتقال ناموفق بود.');
        if(is_array($old)){
            $pdo->prepare('UPDATE media_items SET stored_name=:stored,content_sha256=:hash,original_name=:name,mime_type=:mime,file_size=:size,width=:width,height=:height,alt_text=:alt WHERE id=:id')
                ->execute(['stored'=>$newName,'hash'=>$hash,'name'=>$name,'mime'=>$mime,'size'=>strlen($bytes),'width'=>$width,'height'=>$height,'alt'=>$alt,'id'=>$old['id']]);
        }else{
            $pdo->prepare('INSERT INTO media_items(public_id,stored_name,content_sha256,original_name,mime_type,file_size,width,height,alt_text,created_by) VALUES(:id,:stored,:hash,:name,:mime,:size,:width,:height,:alt,:actor)')
                ->execute(['id'=>$publicId,'stored'=>$newName,'hash'=>$hash,'name'=>$name,'mime'=>$mime,'size'=>strlen($bytes),'width'=>$width,'height'=>$height,'alt'=>$alt,'actor'=>$actorId]);
        }
        cms_site_sync_record_change($pdo,'media',$publicId,'active',$actorId);
        $commitAttempted=true;$pdo->commit();
    }catch(Throwable $exception){
        if($pdo->inTransaction())$pdo->rollBack();
        if(is_string($tmpPath)&&is_file($tmpPath)&&!is_link($tmpPath))@unlink($tmpPath);
        if($created&&!$commitAttempted&&is_file($newPath)&&!is_link($newPath))@unlink($newPath);
        if($created&&$commitAttempted)error_log('Kaveh site sync media commit needs reconciliation for '.$publicId);
        throw $exception;
    }
    if(is_string($oldPath)&&$oldPath!==''&&is_file($oldPath)&&!is_link($oldPath))@unlink($oldPath);
    return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'public_id'=>$publicId,'sha256'=>$hash,'mime'=>$mime,'file_size'=>strlen($bytes),'unchanged'=>false];
}

function cms_site_sync_media_transfer(PDO $pdo,int $actorId,string $direction,string $publicId,array $source,array $target): array
{
    if($direction==='send'){
        $media=cms_site_sync_local_media_read($pdo,$publicId);
        if(!hash_equals((string)($source['data']['sha256']??''),(string)$media['metadata']['sha256']))throw new RuntimeException('رسانه لوکال پس از مقایسه تغییر کرده است؛ دوباره بررسی کن.');
        $expected=is_array($target['data']??null)?(string)($target['data']['sha256']??''):null;
        return cms_site_sync_http_media_request('PUT',$publicId,$media['bytes'],$media['metadata'],$expected,is_array($target)?(string)$target['revision']:null);
    }
    $bytes=cms_site_sync_http_media_request('GET',$publicId);
    if(!is_string($bytes)||strlen($bytes)!==(int)($source['data']['file_size']??-1)||!hash_equals((string)($source['data']['sha256']??''),hash('sha256',$bytes)))throw new RuntimeException('فایل رسانه دریافتی با نسخه بررسی‌شده یکسان نیست.');
    $localKey=cms_site_sync_local_api_key($pdo,$actorId);
    $metadata=['sha256'=>$source['data']['sha256'],'mime'=>$source['data']['mime_type'],'name'=>$source['data']['original_name'],
        'alt'=>$source['data']['alt_text']??'','width'=>$source['data']['width']??null,'height'=>$source['data']['height']??null];
    if(is_array($target['data']??null)){$metadata['expected_sha256']=$target['data']['sha256']??'';$metadata['expected_revision']=$target['revision'];}
    return cms_site_sync_media_upload($pdo,$localKey,$publicId,$bytes,$metadata);
}

function cms_site_sync_apply_direction(PDO $pdo,int $actorId,string $direction,array $selection): array
{
    if(!in_array($direction,['send','receive'],true)||$selection===[]||count($selection)>CMS_SITE_SYNC_MAX_BATCH)throw new InvalidArgumentException('انتخاب یا جهت انتقال معتبر نیست.');
    $containsMedia=false;foreach($selection as $selectedItem)if(is_array($selectedItem)&&($selectedItem['collection']??null)==='media')$containsMedia=true;
    if($containsMedia&&count($selection)!==1)throw new InvalidArgumentException('رسانه را جداگانه و هر بار فقط یک فایل همگام‌سازی کن تا انتقال فایل و رکوردهای دیگر نیمه‌کاره نمانند.');
    $changes=cms_site_sync_compare($pdo);$indexed=[];
    foreach($changes as $change)$indexed[$change['collection'].':'.$change['id']]=$change;
    $items=[];$mediaResults=[];$seen=[];$localKey=null;
    foreach($selection as $selected){
        if(!is_array($selected)||!is_string($selected['collection']??null)||!is_string($selected['id']??null))throw new InvalidArgumentException('یکی از انتخاب‌های انتقال معتبر نیست.');
        $key=$selected['collection'].':'.$selected['id'];
        if(isset($seen[$key])||!isset($indexed[$key]))throw new InvalidArgumentException('یکی از موارد انتخاب‌شده تغییر کرده یا دیگر در فهرست نیست؛ دوباره بررسی کن.');
        $seen[$key]=true;$change=$indexed[$key];
        if($change['state']==='delete-conflict')throw new RuntimeException('تعارض حذف و ویرایش فقط قابل بررسی است و حذف خودکار انجام نمی‌شود.');
        $local=$change['local'];$remote=$change['remote'];
        $localRevision=is_array($local)?(string)$local['revision']:null;
        $remoteRevision=is_array($remote)?(string)$remote['revision']:null;
        if(($selected['localRevision']??null)!==$localRevision||($selected['remoteRevision']??null)!==$remoteRevision)throw new RuntimeException('یکی از رکوردها از زمان بررسی تغییر کرده است؛ دوباره تفاوت‌ها را بررسی کن.');
        $source=$direction==='send'?$local:$remote;$target=$direction==='send'?$remote:$local;
        if(!is_array($source)||($source['state']??null)!=='active')throw new InvalidArgumentException('منبع انتخاب‌شده رکورد فعال ندارد.');
        if(is_array($target)&&($target['state']??null)==='deleted')throw new RuntimeException('مقصد دارای نشانگر حذف است؛ بازنویسی آن نیازمند تصمیم جداگانه است.');
        if($change['collection']==='media'){
            $mediaResults[]=cms_site_sync_media_transfer($pdo,$actorId,$direction,$change['id'],$source,is_array($target)?$target:[]);
            continue;
        }
        $items[]=['collection'=>$change['collection'],'id'=>$change['id'],'state'=>'active',
            'revision'=>$source['revision'],'expectedRevision'=>is_array($target)?$target['revision']:null,'data'=>$source['data']];
    }
    $batchResult=['applied'=>0,'items'=>[],'media'=>count($mediaResults)];
    if($items!==[]){
        $payload=['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'batchId'=>bin2hex(random_bytes(16)),'items'=>$items];
        $idempotencyKey=bin2hex(random_bytes(32));
        if($direction==='send')$batchResult=cms_site_sync_http_request('POST','apply',[],$payload,null,$idempotencyKey);
        else{
            if($localKey===null)$localKey=cms_site_sync_local_api_key($pdo,$actorId);
            $batchResult=cms_site_sync_apply_batch($pdo,$localKey,$payload,$idempotencyKey);
        }
    }
    $applied=(int)($batchResult['applied']??count($items))+count($mediaResults);
    cms_site_sync_history_append($direction,count($selection),'success');
    return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'atomic'=>$items===[]||($batchResult['atomic']??false),
        'applied'=>$applied,'items'=>$batchResult['items']??[],'media'=>$mediaResults];
}

function cms_site_sync_capabilities(): array
{
    return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'maxJsonBytes'=>CMS_SITE_SYNC_MAX_JSON_BYTES,'maxPageSize'=>CMS_SITE_SYNC_MAX_PAGE,
        'maxBatchSize'=>CMS_SITE_SYNC_MAX_BATCH,'idempotency'=>true,'collections'=>[
            ['name'=>'content','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['content_type','slug','title','excerpt','status','published_at','seo_keyword','seo_title','seo_description','robots','content','category_slugs']],
            ['name'=>'categories','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['slug','name','description']],
            ['name'=>'menus','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['name','slug','status','custom_html','template_key','overlay_enabled','sticky_enabled','items']],
            ['name'=>'site','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['site_name','site_tagline','language','timezone','contact_email','contact_phone','primary_menu_slug','footer_html','footer_template_key','footer_menu_slug','homepage_page_public_id','blog_homepage_page_public_id','favicon_media_public_id','default_article_category_slug']],
            ['name'=>'media','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['public_id','original_name','mime_type','file_size','width','height','alt_text','sha256']],
        ]];
}

function cms_site_sync_http_request(string $method,string $route,array $query=[],?array $payload=null,?string $peerConfig=null,?string $idempotencyKey=null): array
{
    $config=$peerConfig===null?cms_site_sync_peer_config_read():json_decode($peerConfig,true);
    if(!is_array($config)||!is_string($config['peer_url']??null)||!is_string($config['api_key']??null))throw new RuntimeException('اتصال سایت مقابل تنظیم نشده است.');
    $url=cms_site_sync_peer_url_validate($config['peer_url']).'/api/site-sync/v1/'.ltrim($route,'/');
    $resolvedAddresses=cms_site_sync_peer_resolve($config['peer_url']);
    if($query!==[])$url.='?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
    if(!function_exists('curl_init'))throw new RuntimeException('افزونه cURL برای اتصال امن در دسترس نیست.');
    $body=$payload===null?'':json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    if(strlen($body)>CMS_SITE_SYNC_MAX_JSON_BYTES)throw new InvalidArgumentException('حجم درخواست همگام‌سازی بیش از ۵ مگابایت است.');
    $ch=curl_init($url);if($ch===false)throw new RuntimeException('ساخت اتصال سایت مقابل ناموفق بود.');
    $options=[CURLOPT_HTTPHEADER=>[
        'Authorization: Bearer '.$config['api_key'],'Accept: application/json','Content-Type: application/json',...($idempotencyKey!==null?['Idempotency-Key: '.$idempotencyKey]:[])],
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>30,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_MAXFILESIZE=>CMS_SITE_SYNC_MAX_JSON_BYTES];
    if($method==='GET')$options[CURLOPT_HTTPGET]=true;
    else{$options[CURLOPT_CUSTOMREQUEST]=$method;$options[CURLOPT_POSTFIELDS]=$body;}
    if($resolvedAddresses!==[])$options[CURLOPT_RESOLVE]=$resolvedAddresses;
    curl_setopt_array($ch,$options);
    $response=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$type=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);$error=curl_error($ch);curl_close($ch);
    if(!is_string($response)||strlen($response)>CMS_SITE_SYNC_MAX_JSON_BYTES||$status<200||$status>=300||!str_starts_with(strtolower($type),'application/json')){
        throw new RuntimeException('ارتباط امن با API سایت مقابل ناموفق بود (HTTP '.$status.'). '.substr((string)$error,0,120));
    }
    $decoded=json_decode($response,true,64,JSON_THROW_ON_ERROR);
    if(!is_array($decoded)||($decoded['apiVersion']??null)!==CMS_SITE_SYNC_API_VERSION)throw new RuntimeException('نسخه یا ساختار پاسخ API سایت مقابل معتبر نیست.');
    return $decoded;
}


if (!class_exists('CmsSiteSyncConflictException')) {
    class CmsSiteSyncConflictException extends RuntimeException {}
}


function cms_site_sync_history_append(string $action,int $items,string $result): void
{
    if(!in_array($action,['scan','send','receive','configure','key-create','key-revoke'],true)||!in_array($result,['success','failed'],true)||$items<0||$items>CMS_SITE_SYNC_MAX_HISTORY)return;
    try{$workspace=cms_site_sync_workspace();$path=$workspace['history'].DIRECTORY_SEPARATOR.gmdate('Y-m').'.jsonl';
        if(is_link($path))return;$line=json_encode(['at'=>gmdate(DATE_ATOM),'action'=>$action,'items'=>$items,'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if(is_string($line))@file_put_contents($path,$line."\n",FILE_APPEND|LOCK_EX);
    }catch(Throwable $e){error_log('Kaveh site sync history failed: '.get_class($e));}
}
