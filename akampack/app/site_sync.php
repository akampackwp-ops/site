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
    return rtrim($value,'/');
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

function cms_site_sync_api_key_create(PDO $pdo,int $actorId,string $label,array $scopes=['read','write','media:read'],?string $expiresAt=null): array
{
    if(!cms_site_sync_schema_available($pdo))throw new RuntimeException('برای فعال‌سازی همگام‌سازی، ابتدا مهاجرت دیتابیس ۰۲۵ را اجرا کن.');
    if($actorId<1||$pdo->inTransaction())throw new InvalidArgumentException('کاربر یا وضعیت پایگاه داده معتبر نیست.');
    $label=trim($label);
    if($label===''||strlen($label)>120||preg_match('//u',$label)!==1)throw new InvalidArgumentException('برای کلید API یک نام معتبر وارد کن.');
    $allowed=['read','write','media:read'];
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
    $rows=$pdo->query('SELECT id,key_id,label,scopes_json,created_at,last_used_at,expires_at,revoked_at FROM site_sync_api_keys WHERE label<>'__local_sync__' ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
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
    $q=$pdo->prepare('SELECT id,key_id,key_hash,label,scopes_json,created_by,expires_at,revoked_at FROM site_sync_api_keys WHERE key_hash=:hash LIMIT 1');
    $q->execute(['hash'=>$hash]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!is_array($row)||$row['revoked_at']!==null||($row['expires_at']!==null&&strtotime((string)$row['expires_at'])<=time())
        ||!hash_equals((string)$row['key_hash'],$hash))return null;
    $scopes=json_decode((string)$row['scopes_json'],true);
    if(!is_array($scopes)||array_diff($scopes,['read','write','media:read'])!==[])return null;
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
        if(is_array($existing)&&in_array('read',$existing['scopes'],true)&&in_array('write',$existing['scopes'],true))return $existing;
    }
    $created=cms_site_sync_api_key_create($pdo,$actorId,'__local_sync__',['read','write','media:read']);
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
            ||!in_array($data['status']??null,['draft','published','scheduled'],true)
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
        $allowed=['site_name','site_tagline','homepage_page_public_id','blog_homepage_page_public_id','favicon_media_public_id','default_article_category_slug'];
        if(array_diff(array_keys($data),$allowed)!==[])throw new InvalidArgumentException('فیلد تنظیمات سایت مجاز نیست.');
        $values=[];
        foreach(['site_name','site_tagline','favicon_media_public_id'] as $key)if(array_key_exists($key,$data))$values[$key]=$data[$key];
        foreach(['homepage_page_public_id'=>'homepage_page_id','blog_homepage_page_public_id'=>'blog_homepage_page_id'] as $source=>$target){
            if(array_key_exists($source,$data)){
                $idValue=$data[$source];$values[$target]=null;
                if(is_string($idValue)&&$idValue!==''){$q=$pdo->prepare('SELECT id FROM content_items WHERE public_id=:id');$q->execute(['id'=>$idValue]);$values[$target]=$q->fetchColumn()?:null;}
            }
        }
        if(array_key_exists('default_article_category_slug',$data)){
            $values['default_article_category_id']=null;
            if(is_string($data['default_article_category_slug'])&&$data['default_article_category_slug']!==''){
                $q=$pdo->prepare('SELECT id FROM content_categories WHERE slug=:slug');$q->execute(['slug'=>$data['default_article_category_slug']]);$values['default_article_category_id']=$q->fetchColumn()?:null;
            }
        }
        $columns=array_intersect(array_keys($values),cms_site_sync_table_columns($pdo,'site_settings'));
        if($columns!==[]){$sets=array_values($columns);$pdo->prepare('UPDATE site_settings SET '.implode(',',array_map(static fn($key)=>$key.'=:'.$key,$sets)).' WHERE id=1')->execute(array_intersect_key($values,array_flip($sets)));}
        return;
    }
    throw new InvalidArgumentException('این مجموعه برای اعمال داده پشتیبانی نمی‌شود.');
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
        $lock=$pdo->prepare('SELECT id FROM site_sync_api_keys WHERE id=:id AND revoked_at IS NULL FOR UPDATE');$lock->execute(['id'=>$apiKey['id']]);
        if($lock->fetchColumn()===false)throw new RuntimeException('کلید API حین عملیات لغو شده است.');
        $existing=$pdo->prepare('SELECT payload_hash,response_json FROM site_sync_idempotency WHERE api_key_id=:id AND idempotency_key=:key LIMIT 1');
        $existing->execute(['id'=>$apiKey['id'],'key'=>$idempotencyKey]);$prior=$existing->fetch(PDO::FETCH_ASSOC);
        if(is_array($prior)){
            if(!hash_equals((string)$prior['payload_hash'],$payloadHash))throw new RuntimeException('کلید تکرارپذیری با محتوای دیگری استفاده شده است.');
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
            if($currentRevision!==($item['expectedRevision']??null))throw new RuntimeException('تعارض نسخه: یکی از رکوردهای مقصد از زمان بررسی تغییر کرده است.');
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
        $cursor=null;$pages=0;
        do{
            $page=cms_site_sync_collection_page($pdo,$apiKey,$collection,$cursor,20);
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
        $cursor=null;$pages=0;
        do{
            $query=['limit'=>20];if($cursor!==null)$query['cursor']=$cursor;
            $page=cms_site_sync_http_request('GET','collections/'.$collection.'/changes',$query);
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
            if($leftState==='missing')$state='only-remote';
            elseif($rightState==='missing')$state='only-local';
            elseif($leftState==='deleted'||$rightState==='deleted')$state='delete-conflict';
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

function cms_site_sync_apply_direction(PDO $pdo,int $actorId,string $direction,array $selection): array
{
    if(!in_array($direction,['send','receive'],true)||$selection===[]||count($selection)>CMS_SITE_SYNC_MAX_BATCH)throw new InvalidArgumentException('انتخاب یا جهت انتقال معتبر نیست.');
    $changes=cms_site_sync_compare($pdo);$indexed=[];
    foreach($changes as $change)$indexed[$change['collection'].':'.$change['id']]=$change;
    $items=[];$seen=[];
    foreach($selection as $selected){
        if(!is_array($selected)||!is_string($selected['collection']??null)||!is_string($selected['id']??null))throw new InvalidArgumentException('یکی از انتخاب‌های انتقال معتبر نیست.');
        $key=$selected['collection'].':'.$selected['id'];
        if(isset($seen[$key])||!isset($indexed[$key]))throw new InvalidArgumentException('یکی از موارد انتخاب‌شده تغییر کرده یا دیگر در فهرست نیست؛ دوباره بررسی کن.');
        $seen[$key]=true;$change=$indexed[$key];
        if($change['state']==='delete-conflict')throw new RuntimeException('تعارض حذف و ویرایش فعلاً فقط قابل بررسی است و حذف خودکار انجام نمی‌شود.');
        if($change['collection']==='media')throw new RuntimeException('انتقال فایل رسانه در این نسخه هنوز به مسیر انتقال باینری امن متصل نشده است.');
        $local=$change['local'];$remote=$change['remote'];
        $localRevision=is_array($local)?(string)$local['revision']:null;
        $remoteRevision=is_array($remote)?(string)$remote['revision']:null;
        if(($selected['localRevision']??null)!==$localRevision||($selected['remoteRevision']??null)!==$remoteRevision)throw new RuntimeException('یکی از رکوردها از زمان بررسی تغییر کرده است؛ دوباره تفاوت‌ها را بررسی کن.');
        $source=$direction==='send'?$local:$remote;$target=$direction==='send'?$remote:$local;
        if(!is_array($source)||($source['state']??null)!=='active')throw new InvalidArgumentException('منبع انتخاب‌شده رکورد فعال ندارد.');
        if(is_array($target)&&($target['state']??null)==='deleted')throw new RuntimeException('مقصد دارای نشانگر حذف است؛ بازنویسی آن نیازمند تصمیم جداگانه است.');
        $items[]=['collection'=>$change['collection'],'id'=>$change['id'],'state'=>'active',
            'revision'=>$source['revision'],'expectedRevision'=>is_array($target)?$target['revision']:null,'data'=>$source['data']];
    }
    $payload=['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'batchId'=>bin2hex(random_bytes(16)),'items'=>$items];
    $idempotencyKey=bin2hex(random_bytes(32));
    if($direction==='send'){
        $result=cms_site_sync_http_request('POST','apply',[],$payload,null,$idempotencyKey);
    }else{
        $localKey=cms_site_sync_local_api_key($pdo,$actorId);
        $result=cms_site_sync_apply_batch($pdo,$localKey,$payload,$idempotencyKey);
    }
    cms_site_sync_history_append($direction==='send'?'send':'receive',count($items),'success');
    return $result;
}

function cms_site_sync_capabilities(): array
{
    return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'maxJsonBytes'=>CMS_SITE_SYNC_MAX_JSON_BYTES,'maxPageSize'=>CMS_SITE_SYNC_MAX_PAGE,
        'maxBatchSize'=>CMS_SITE_SYNC_MAX_BATCH,'idempotency'=>true,'collections'=>[
            ['name'=>'content','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['content_type','slug','title','excerpt','status','published_at','seo_keyword','seo_title','seo_description','robots','content','category_slugs']],
            ['name'=>'categories','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['slug','name','description']],
            ['name'=>'menus','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['name','slug','status','custom_html','template_key','overlay_enabled','sticky_enabled','items']],
            ['name'=>'site','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['site_name','site_tagline','language','timezone','contact_email','contact_phone','primary_menu_slug','footer_html','footer_template_key','footer_menu_slug','homepage_page_public_id','blog_homepage_page_public_id','favicon_media_public_id','default_article_category_slug']],
            ['name'=>'media','mode'=>'pull-only','supportsDelete'=>false,'readableFields'=>['public_id','original_name','mime_type','file_size','width','height','alt_text','sha256']],
        ]];
}

function cms_site_sync_http_request(string $method,string $route,array $query=[],?array $payload=null,?string $peerConfig=null,?string $idempotencyKey=null): array
{
    $config=$peerConfig===null?cms_site_sync_peer_config_read():json_decode($peerConfig,true);
    if(!is_array($config)||!is_string($config['peer_url']??null)||!is_string($config['api_key']??null))throw new RuntimeException('اتصال سایت مقابل تنظیم نشده است.');
    $url=cms_site_sync_peer_url_validate($config['peer_url']).'/api/site-sync/v1/'.ltrim($route,'/');
    if($query!==[])$url.='?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
    if(!function_exists('curl_init'))throw new RuntimeException('افزونه cURL برای اتصال امن در دسترس نیست.');
    $body=$payload===null?'':json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    if(strlen($body)>CMS_SITE_SYNC_MAX_JSON_BYTES)throw new InvalidArgumentException('حجم درخواست همگام‌سازی بیش از ۵ مگابایت است.');
    $ch=curl_init($url);if($ch===false)throw new RuntimeException('ساخت اتصال سایت مقابل ناموفق بود.');
    curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>[
        'Authorization: Bearer '.$config['api_key'],'Accept: application/json','Content-Type: application/json',...($idempotencyKey!==null?['Idempotency-Key: '.$idempotencyKey]:[])],
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>30,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_MAXFILESIZE=>CMS_SITE_SYNC_MAX_JSON_BYTES]);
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

/** Apply an atomic, revision-checked batch. Media binaries use the separate media endpoint. */
function cms_site_sync_apply_batch(PDO $pdo,array $apiKey,array $payload,string $idempotencyKey): array
{
    cms_site_sync_scope_require($apiKey,'write');
    if($pdo->inTransaction())throw new InvalidArgumentException('پایگاه داده در تراکنش دیگری قرار دارد.');
    if(preg_match('/\A[a-f0-9]{64}\z/D',$idempotencyKey)!==1)throw new InvalidArgumentException('شناسه Idempotency-Key معتبر نیست.');
    if(preg_match('/\A[a-f0-9]{32}\z/D',(string)($payload['batchId']??''))!==1
        ||!is_array($payload['records']??null)||!array_is_list($payload['records'])||count($payload['records'])<1
        ||count($payload['records'])>CMS_SITE_SYNC_MAX_BATCH)throw new InvalidArgumentException('ساختار دسته همگام‌سازی معتبر نیست.');
    $payloadHash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    $existing=$pdo->prepare('SELECT payload_hash,response_json FROM site_sync_idempotency WHERE api_key_id=:key_id AND idempotency_key=:idempotency LIMIT 1');
    $existing->execute(['key_id'=>$apiKey['id'],'idempotency'=>$idempotencyKey]);$prior=$existing->fetch(PDO::FETCH_ASSOC);
    if(is_array($prior)){
        if(!hash_equals((string)$prior['payload_hash'],$payloadHash))throw new CmsSiteSyncConflictException('این Idempotency-Key قبلاً برای محتوای دیگری استفاده شده است.');
        $response=json_decode((string)$prior['response_json'],true,32,JSON_THROW_ON_ERROR);
        if(!is_array($response))throw new RuntimeException('پاسخ ذخیره‌شده idempotency معتبر نیست.');
        return $response;
    }
    $actorId=(int)($apiKey['created_by']??0);
    if($actorId<1)throw new RuntimeException('کاربر مالک کلید API دیگر معتبر نیست.');
    $priority=['categories'=>0,'content'=>1,'menus'=>2,'site'=>3];
    $records=$payload['records'];$seen=[];$prepared=[];
    foreach($records as $record){
        if(!is_array($record)||!in_array($record['collection']??null,['categories','content','menus','site'],true)
            ||!is_string($record['id']??null)||$record['id']===''||strlen($record['id'])>190
            ||!in_array($record['state']??null,['active'],true)||!is_array($record['data']??null)
            ||!array_key_exists('expectedRevision',$record))throw new InvalidArgumentException('یکی از رکوردهای دسته همگام‌سازی معتبر نیست.');
        $expected=$record['expectedRevision'];
        if($expected!==null&&(!is_string($expected)||preg_match('/\A[a-f0-9]{64}\z/D',$expected)!==1))throw new InvalidArgumentException('نسخه مورد انتظار رکورد معتبر نیست.');
        $key=$record['collection'].':'.$record['id'];
        if(isset($seen[$key]))throw new InvalidArgumentException('یک رکورد بیش از یک‌بار در یک دسته آمده است.');
        $seen[$key]=true;$record['_priority']=$priority[$record['collection']];$prepared[]=$record;
    }
    usort($prepared,static fn($a,$b)=>$a['_priority']<=>$b['_priority']);
    $createdSources=[];$updatedSources=[];$applied=[];
    try{
        $pdo->beginTransaction();
        if(function_exists('cms_authorization_lock_permission')&&!cms_authorization_lock_permission($pdo,$actorId,'settings.manage'))throw new RuntimeException('مجوز کلید API برای اعمال تغییرات لغو شده است.');
        foreach($prepared as $record){
            $collection=(string)$record['collection'];$id=(string)$record['id'];$data=$record['data'];
            $current=cms_site_sync_record_data($pdo,$collection,$id);
            $currentRevision=$current===null?null:cms_site_sync_record_revision($collection,$id,'active',$current);
            $expected=$record['expectedRevision'];
            if($currentRevision!==$expected)throw new CmsSiteSyncConflictException('نسخه رکورد «'.$id.'» در مقصد تغییر کرده است؛ دوباره مقایسه کن.');
            if($collection==='categories'){
                require_once __DIR__.'/content_repository.php';
                $slug=(string)($data['slug']??$id);$name=$data['name']??null;$description=$data['description']??null;
                if($slug!==$id||!cms_content_slug_is_valid($slug)||!is_string($name)||trim($name)===''||strlen($name)>360
                    ||($description!==null&&!is_string($description)))throw new InvalidArgumentException('اطلاعات دسته‌بندی معتبر نیست.');
                if($current===null){$q=$pdo->prepare('INSERT INTO content_categories(name,slug,description) VALUES(:name,:slug,:description)');$q->execute(['name'=>trim($name),'slug'=>$slug,'description'=>$description]);}
                else{$q=$pdo->prepare('UPDATE content_categories SET name=:name,description=:description WHERE slug=:slug');$q->execute(['name'=>trim($name),'description'=>$description,'slug'=>$slug]);}
                cms_site_sync_record_change($pdo,'categories',$slug,'active',$actorId);
            }elseif($collection==='content'){
                require_once __DIR__.'/content_repository.php';
                $type=(string)($data['content_type']??'');
                if(!cms_content_json_type_is_valid($type)||!cms_content_json_id_is_valid($id))throw new InvalidArgumentException('شناسه یا نوع محتوا معتبر نیست.');
                $categoryIds=[];
                foreach(($data['category_slugs']??[]) as $slug){
                    if(!is_string($slug))throw new InvalidArgumentException('دسته‌بندی محتوای ارسالی معتبر نیست.');
                    $q=$pdo->prepare('SELECT id FROM content_categories WHERE slug=:slug LIMIT 1');$q->execute(['slug'=>$slug]);$categoryId=$q->fetchColumn();
                    if($categoryId===false)throw new InvalidArgumentException('دسته‌بندی وابسته به محتوا باید ابتدا همگام‌سازی شود.');
                    $categoryIds[]=(int)$categoryId;
                }
                $metadata=cms_content_metadata_validate(['content_type'=>$type,'title'=>$data['title']??null,'slug'=>$data['slug']??null,
                    'excerpt'=>$data['excerpt']??null,'seo_keyword'=>$data['seo_keyword']??null,'seo_title'=>$data['seo_title']??null,
                    'seo_description'=>$data['seo_description']??null,'robots'=>$data['robots']??null,'category_ids'=>$categoryIds]);
                $status=$data['status']??'draft';
                if(!is_string($status)||!in_array($status,['draft','published','archived'],true))throw new InvalidArgumentException('وضعیت محتوا معتبر نیست.');
                $content=$data['content']??null;
                if(!is_array($content)||array_is_list($content)||$content===[])throw new InvalidArgumentException('ساختار محتوای ارسالی معتبر نیست.');
                cms_media_repository_lock_content_references($pdo,['next_source'=>['content'=>$content]]);
                if($current===null){
                    $slugCheck=$pdo->prepare('SELECT public_id FROM content_items WHERE content_type=:type AND slug=:slug LIMIT 1');
                    $slugCheck->execute(['type'=>$type,'slug'=>$metadata['slug']]);
                    if($slugCheck->fetchColumn()!==false)throw new CmsSiteSyncConflictException('نامک محتوای مقصد با رکورد دیگری تداخل دارد.');
                    $saved=cms_content_json_save($type,$id,$content,null);$createdSources[]=['type'=>$type,'id'=>$id,'hash'=>$saved['hash']];
                    $q=$pdo->prepare('INSERT INTO content_items(public_id,content_type,slug,title,excerpt,status,published_at,source_json_path,source_hash,seo_keyword,seo_title,seo_description,robots,author_id)
                        VALUES(:public_id,:type,:slug,:title,:excerpt,:status,:published_at,:source_path,:source_hash,:seo_keyword,:seo_title,:seo_description,:robots,:author)');
                    $q->execute(['public_id'=>$id,'type'=>$type,'slug'=>$metadata['slug'],'title'=>$metadata['title'],'excerpt'=>$metadata['excerpt'],
                        'status'=>$status,'published_at'=>$data['published_at']??null,'source_path'=>$saved['relative_path'],'source_hash'=>$saved['hash'],
                        'seo_keyword'=>$metadata['seo_keyword'],'seo_title'=>$metadata['seo_title'],'seo_description'=>$metadata['seo_description'],
                        'robots'=>$metadata['robots']??'index,follow','author'=>$actorId]);
                    $dbId=(int)$pdo->lastInsertId();
                }else{
                    $q=$pdo->prepare('SELECT id,source_hash,content_type FROM content_items WHERE public_id=:id LIMIT 1');$q->execute(['id'=>$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
                    if(!is_array($row)||$row['content_type']!==$type)throw new CmsSiteSyncConflictException('نوع محتوای مقصد با نسخه ارسالی متفاوت است.');
                    $source=cms_content_json_load($type,$id);
                    if(!hash_equals((string)$source['hash'],(string)$row['source_hash']))throw new RuntimeException('فایل JSON مقصد با رکورد دیتابیس همگام نیست.');
                    $saved=cms_content_json_save($type,$id,$content,$source['hash']);
                    $updatedSources[]=['type'=>$type,'id'=>$id,'content'=>$source['document']['content']];
                    $dbId=(int)$row['id'];
                    $q=$pdo->prepare('UPDATE content_items SET slug=:slug,title=:title,excerpt=:excerpt,status=:status,published_at=:published_at,
                        source_hash=:source_hash,seo_keyword=:seo_keyword,seo_title=:seo_title,seo_description=:seo_description,robots=:robots WHERE id=:id');
                    $q->execute(['slug'=>$metadata['slug'],'title'=>$metadata['title'],'excerpt'=>$metadata['excerpt'],'status'=>$status,
                        'published_at'=>$data['published_at']??null,'source_hash'=>$saved['hash'],'seo_keyword'=>$metadata['seo_keyword'],
                        'seo_title'=>$metadata['seo_title'],'seo_description'=>$metadata['seo_description'],'robots'=>$metadata['robots']??'index,follow','id'=>$dbId]);
                }
                $pdo->prepare('DELETE FROM content_item_categories WHERE content_item_id=:id')->execute(['id'=>$dbId]);
                foreach($categoryIds as $categoryId)$pdo->prepare('INSERT INTO content_item_categories(content_item_id,category_id) VALUES(:content,:category)')->execute(['content'=>$dbId,'category'=>$categoryId]);
                cms_site_sync_record_change($pdo,'content',$id,'active',$actorId);
            }elseif($collection==='menus'){
                require_once __DIR__.'/menu_repository.php';
                $slug=(string)($data['slug']??$id);$name=$data['name']??null;$status=$data['status']??'draft';
                if($slug!==$id||!is_string($name)||trim($name)===''||strlen($name)>360||!in_array($status,['draft','published'],true)
                    ||!is_array($data['items']??null)||count($data['items'])>1000)throw new InvalidArgumentException('اطلاعات منو معتبر نیست.');
                $q=$pdo->prepare('SELECT id FROM site_menus WHERE slug=:slug LIMIT 1');$q->execute(['slug'=>$slug]);$menuId=$q->fetchColumn();
                $fields=['name'=>trim($name),'status'=>$status,'custom_html'=>$data['custom_html']??null,'template_key'=>$data['template_key']??'minimal',
                    'overlay_enabled'=>(int)($data['overlay_enabled']??0),'sticky_enabled'=>(int)($data['sticky_enabled']??0)];
                if($menuId===false){$q=$pdo->prepare('INSERT INTO site_menus(name,slug,status,custom_html,template_key,overlay_enabled,sticky_enabled) VALUES(:name,:slug,:status,:custom_html,:template_key,:overlay_enabled,:sticky_enabled)');
                    $q->execute($fields+['slug'=>$slug]);$menuId=(int)$pdo->lastInsertId();}
                else{$q=$pdo->prepare('UPDATE site_menus SET name=:name,status=:status,custom_html=:custom_html,template_key=:template_key,overlay_enabled=:overlay_enabled,sticky_enabled=:sticky_enabled WHERE id=:id');
                    $q->execute($fields+['id'=>(int)$menuId]);$pdo->prepare('DELETE FROM site_menu_items WHERE menu_id=:id')->execute(['id'=>$menuId]);}
                $pending=$data['items'];$mapped=[];$rounds=0;
                while($pending!==[]&&$rounds++<=count($pending)){
                    $next=[];
                    foreach($pending as $item){
                        if(!is_array($item)||!is_string($item['key']??null))throw new InvalidArgumentException('ساختار آیتم منو معتبر نیست.');
                        $parent=$item['parent_key']??null;if($parent!==null&&!isset($mapped[(string)$parent])){$next[]=$item;continue;}
                        $linkType=$item['link_type']??'static';$contentId=null;$url=(string)($item['url']??'');
                        if($linkType==='dynamic'){
                            $publicId=$item['content_public_id']??null;if(!is_string($publicId))throw new InvalidArgumentException('پیوند پویا شناسه برگه ندارد.');
                            $lookup=$pdo->prepare("SELECT id,slug FROM content_items WHERE public_id=:id AND content_type='page' AND status='published'");$lookup->execute(['id'=>$publicId]);$page=$lookup->fetch(PDO::FETCH_ASSOC);
                            if(!is_array($page))throw new InvalidArgumentException('برگه پیوند پویای منو در مقصد منتشر نشده است.');
                            $contentId=(int)$page['id'];$url='/page/'.rawurlencode((string)$page['slug']).'/';
                        }elseif($linkType==='static'){$url=cms_menu_url_validate($url);}else throw new InvalidArgumentException('نوع پیوند منو معتبر نیست.');
                        $row=['menu_id'=>(int)$menuId,'parent_id'=>$parent===null?null:$mapped[(string)$parent],'title'=>(string)($item['title']??''),
                            'link_type'=>$linkType,'content_id'=>$contentId,'url'=>$url,'target'=>(string)($item['target']??'_self'),
                            'status'=>(string)($item['status']??'active'),'sort_order'=>(int)($item['sort_order']??0)];
                        if(trim($row['title'])===''||strlen($row['title'])>360||!in_array($row['target'],['_self','_blank'],true)
                            ||!in_array($row['status'],['active','disabled'],true)||$row['sort_order']<0||$row['sort_order']>1000000)throw new InvalidArgumentException('مقادیر آیتم منو معتبر نیست.');
                        $q=$pdo->prepare('INSERT INTO site_menu_items(menu_id,parent_id,title,link_type,content_id,url,target,status,sort_order) VALUES(:menu_id,:parent_id,:title,:link_type,:content_id,:url,:target,:status,:sort_order)');
                        $q->execute($row);$mapped[(string)$item['key']]=(int)$pdo->lastInsertId();
                    }
                    $pending=$next;
                }
                if($pending!==[])throw new InvalidArgumentException('ساختار والد و فرزند منو معتبر نیست.');
                cms_site_sync_record_change($pdo,'menus',$slug,'active',$actorId);
            }elseif($collection==='site'){
                if($id!=='settings')throw new InvalidArgumentException('شناسه تنظیمات سایت معتبر نیست.');
                $safe=['site_name','site_tagline','language','timezone','contact_email','contact_phone','primary_menu_slug','footer_html','footer_template_key','footer_menu_slug','favicon_media_public_id'];
                $values=array_intersect_key($data,array_flip($safe));
                if(isset($data['homepage_page_public_id'])){$values['homepage_page_id']=null;if($data['homepage_page_public_id']!==null){$q=$pdo->prepare("SELECT id FROM content_items WHERE public_id=:id AND content_type='page' AND status='published'");$q->execute(['id'=>$data['homepage_page_public_id']]);$values['homepage_page_id']=$q->fetchColumn()?:throw new InvalidArgumentException('برگه صفحه اصلی در مقصد منتشر نشده است.');}}
                if(isset($data['blog_homepage_page_public_id'])){$values['blog_homepage_page_id']=null;if($data['blog_homepage_page_public_id']!==null){$q=$pdo->prepare("SELECT id FROM content_items WHERE public_id=:id AND content_type='page' AND status='published'");$q->execute(['id'=>$data['blog_homepage_page_public_id']]);$values['blog_homepage_page_id']=$q->fetchColumn()?:throw new InvalidArgumentException('برگه وبلاگ در مقصد منتشر نشده است.');}}
                if(isset($data['default_article_category_slug'])){$values['default_article_category_id']=null;if($data['default_article_category_slug']!==null){$q=$pdo->prepare('SELECT id FROM content_categories WHERE slug=:slug');$q->execute(['slug'=>$data['default_article_category_slug']]);$values['default_article_category_id']=$q->fetchColumn()?:throw new InvalidArgumentException('دسته پیش‌فرض در مقصد وجود ندارد.');}}
                if(isset($values['favicon_media_public_id'])&&$values['favicon_media_public_id']!==null){$q=$pdo->prepare('SELECT public_id FROM media_items WHERE public_id=:id');$q->execute(['id'=>$values['favicon_media_public_id']]);if($q->fetchColumn()===false)throw new InvalidArgumentException('فایکون باید پیش از تنظیمات سایت دریافت شود.');}
                $columns=$pdo->query('SHOW COLUMNS FROM site_settings')->fetchAll(PDO::FETCH_COLUMN);
                $values=array_intersect_key($values,array_flip($columns));if($values!==[]){$sets=[];foreach(array_keys($values) as $key)$sets[]=$key.'=VALUES('.$key.')';
                    $insert=$values;$insert['id']=1;$insert['updated_by']=$actorId;
                    $keys=array_keys($insert);$sql='INSERT INTO site_settings('.implode(',',$keys).') VALUES(:'.implode(',:',$keys).') ON DUPLICATE KEY UPDATE '.implode(',',$sets).',updated_by=VALUES(updated_by)';
                    $pdo->prepare($sql)->execute($insert);}
                cms_site_sync_record_change($pdo,'site','settings','active',$actorId);
            }
            $fresh=cms_site_sync_record_data($pdo,$collection,$id);
            $applied[]=['collection'=>$collection,'id'=>$id,'revision'=>$fresh===null?'':cms_site_sync_record_revision($collection,$id,'active',$fresh)];
        }
        $response=['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'batchId'=>$payload['batchId'],'applied'=>$applied,'atomic'=>true];
        $pdo->prepare('INSERT INTO site_sync_idempotency(api_key_id,idempotency_key,payload_hash,response_json) VALUES(:key_id,:idempotency,:hash,:response)')
            ->execute(['key_id'=>$apiKey['id'],'idempotency'=>$idempotencyKey,'hash'=>$payloadHash,
                'response'=>json_encode($response,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);
        $pdo->commit();
        return $response;
    }catch(Throwable $exception){
        if($pdo->inTransaction())$pdo->rollBack();
        foreach(array_reverse($updatedSources) as $source){try{$current=cms_content_json_load($source['type'],$source['id']);cms_content_json_save($source['type'],$source['id'],$source['content'],$current['hash']);}catch(Throwable $restore){error_log('Site sync JSON rollback failed: '.get_class($restore));}}
        foreach($createdSources as $source){try{cms_content_json_discard_created($source['type'],$source['id'],$source['hash']);}catch(Throwable $restore){error_log('Site sync JSON cleanup failed: '.get_class($restore));}}
        throw $exception;
    }
}


/** Receive a single media binary with a hash precondition; existing files are replaced only explicitly. */
function cms_site_sync_media_upload(PDO $pdo,array $apiKey,string $publicId,string $bytes,array $headers): array
{
    cms_site_sync_scope_require($apiKey,'media:write');
    require_once __DIR__.'/media_storage.php';require_once __DIR__.'/media_repository.php';
    if(!cms_media_public_id_is_valid($publicId)||$bytes===''||strlen($bytes)>CMS_MEDIA_MAX_VIDEO_BYTES)throw new InvalidArgumentException('شناسه یا حجم فایل رسانه معتبر نیست.');
    $hash=strtolower((string)($headers['sha256']??''));
    $mime=(string)($headers['mime']??'');
    if(preg_match('/\A[a-f0-9]{64}\z/D',$hash)!==1||!hash_equals($hash,hash('sha256',$bytes)))throw new InvalidArgumentException('SHA-256 فایل رسانه با محتوای ارسالی یکسان نیست.');
    $ext=match($mime){'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','video/mp4'=>'mp4','video/webm'=>'webm',default=>throw new InvalidArgumentException('نوع رسانه پشتیبانی نمی‌شود.')};
    $max=str_starts_with($mime,'image/')?CMS_MEDIA_MAX_BYTES:CMS_MEDIA_MAX_VIDEO_BYTES;
    if(strlen($bytes)>$max||(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes)!==$mime)throw new InvalidArgumentException('نوع یا حجم فایل رسانه معتبر نیست.');
    $original=cms_media_original_name((string)($headers['name']??'media.'.$ext));
    $alt=cms_media_alt_text_validate((string)($headers['alt']??''));
    $width=isset($headers['width'])?filter_var($headers['width'],FILTER_VALIDATE_INT):null;
    $height=isset($headers['height'])?filter_var($headers['height'],FILTER_VALIDATE_INT):null;
    if(($width!==null&&($width===false||$width<1||$width>CMS_MEDIA_MAX_DIMENSION))||($height!==null&&($height===false||$height<1||$height>CMS_MEDIA_MAX_DIMENSION))
        ||($width!==null&&$height!==null&&$width*$height>CMS_MEDIA_MAX_PIXELS))throw new InvalidArgumentException('ابعاد رسانه معتبر نیست.');
    $actorId=(int)($apiKey['created_by']??0);if($actorId<1)throw new RuntimeException('کاربر مالک کلید API دیگر معتبر نیست.');
    $dirs=cms_media_storage_directories();$newName='s'.strtolower($publicId).'-'.substr(bin2hex(random_bytes(8)),0,16).'.'.$ext;
    $newPath=$dirs['public_files'].DIRECTORY_SEPARATOR.$newName;$oldPath=null;$created=false;
    try{
        $pdo->beginTransaction();
        if(function_exists('cms_authorization_lock_permission')&&!cms_authorization_lock_permission($pdo,$actorId,'media.manage'))throw new RuntimeException('مجوز مدیریت رسانه برای این کلید لغو شده است.');
        $q=$pdo->prepare('SELECT id,stored_name,content_sha256 FROM media_items WHERE public_id=:id LIMIT 1 FOR UPDATE');$q->execute(['id'=>$publicId]);$old=$q->fetch(PDO::FETCH_ASSOC);
        if(is_array($old)){
            $oldHash=(string)($old['content_sha256']??'');
            $oldPath=$dirs['public_files'].DIRECTORY_SEPARATOR.(string)$old['stored_name'];
            if($oldHash===''&&!is_link($oldPath)&&is_file($oldPath))$oldHash=(string)hash_file('sha256',$oldPath);
            if($oldHash!==''&&hash_equals($oldHash,$hash)){$pdo->commit();return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'public_id'=>$publicId,'sha256'=>$hash,'unchanged'=>true];}
            $expected=strtolower((string)($headers['expected_sha256']??''));
            if($expected===''||$oldHash===''||!hash_equals($oldHash,$expected))throw new CmsSiteSyncConflictException('رسانه مقصد تغییر کرده است؛ برای جایگزینی دوباره آن را بررسی کن.');
            $oldStored=(string)$old['stored_name'];
            if($oldStored===''||basename($oldStored)!==$oldStored||str_contains($oldStored,'..')||str_contains($oldStored,'/')||str_contains($oldStored,'\\')||is_link($oldPath)||!is_file($oldPath))throw new RuntimeException('مسیر رسانه فعلی در مقصد امن یا معتبر نیست.');
        }
        if(file_exists($newPath)||is_link($newPath)||file_put_contents($newPath,$bytes,LOCK_EX)!==strlen($bytes))throw new RuntimeException('ذخیره فایل رسانه ناموفق بود.');
        $created=true;if(PHP_OS_FAMILY!=='Windows')@chmod($newPath,0644);
        if(is_array($old)){
            $q=$pdo->prepare('UPDATE media_items SET stored_name=:stored,original_name=:name,mime_type=:mime,file_size=:size,width=:width,height=:height,alt_text=:alt,content_sha256=:hash WHERE id=:id');
            $q->execute(['stored'=>$newName,'name'=>$original,'mime'=>$mime,'size'=>strlen($bytes),'width'=>$width,'height'=>$height,'alt'=>$alt,'hash'=>$hash,'id'=>$old['id']]);
        }else{
            $q=$pdo->prepare('INSERT INTO media_items(public_id,stored_name,original_name,mime_type,file_size,width,height,alt_text,content_sha256,created_by) VALUES(:id,:stored,:name,:mime,:size,:width,:height,:alt,:hash,:actor)');
            $q->execute(['id'=>$publicId,'stored'=>$newName,'name'=>$original,'mime'=>$mime,'size'=>strlen($bytes),'width'=>$width,'height'=>$height,'alt'=>$alt,'hash'=>$hash,'actor'=>$actorId]);
        }
        cms_site_sync_record_change($pdo,'media',$publicId,'active',$actorId);
        $pdo->commit();
        if(is_string($oldPath)&&is_file($oldPath)&&!is_link($oldPath))@unlink($oldPath);
        return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'public_id'=>$publicId,'sha256'=>$hash,'unchanged'=>false];
    }catch(Throwable $exception){
        if($pdo->inTransaction())$pdo->rollBack();
        if($created&&is_file($newPath)&&!is_link($newPath))@unlink($newPath);
        throw $exception;
    }
}

function cms_site_sync_history_append(string $action,int $items,string $result): void
{
    if(!in_array($action,['scan','send','receive','configure','key-create','key-revoke'],true)||!in_array($result,['success','failed'],true)||$items<0||$items>CMS_SITE_SYNC_MAX_HISTORY)return;
    try{$workspace=cms_site_sync_workspace();$path=$workspace['history'].DIRECTORY_SEPARATOR.gmdate('Y-m').'.jsonl';
        if(is_link($path))return;$line=json_encode(['at'=>gmdate(DATE_ATOM),'action'=>$action,'items'=>$items,'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if(is_string($line))@file_put_contents($path,$line."\n",FILE_APPEND|LOCK_EX);
    }catch(Throwable $e){error_log('Kaveh site sync history failed: '.get_class($e));}
}
