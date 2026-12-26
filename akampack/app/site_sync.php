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
        'peer'=>$root.DIRECTORY_SEPARATOR.'peer.json'];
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
function cms_site_sync_api_key_create(PDO $pdo,int $actorId,string $label,array $scopes=['read','write','media:read','media:write'],?string $expiresAt=null): array
{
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
    $rows=$pdo->query('SELECT id,key_id,label,scopes_json,created_at,last_used_at,expires_at,revoked_at FROM site_sync_api_keys ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as &$row){$scopes=json_decode((string)$row['scopes_json'],true);$row['scopes']=is_array($scopes)?$scopes:[];unset($row['scopes_json']);}
    unset($row);return $rows;
}

function cms_site_sync_api_key_revoke(PDO $pdo,int $keyId,int $actorId): bool
{
    if($keyId<1||$actorId<1||$pdo->inTransaction())throw new InvalidArgumentException('درخواست لغو کلید معتبر نیست.');
    $q=$pdo->prepare('UPDATE site_sync_api_keys SET revoked_at=UTC_TIMESTAMP() WHERE id=:id AND revoked_at IS NULL');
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
    if(!is_array($scopes)||array_diff($scopes,['read','write','media:read','media:write'])!==[])return null;
    $pdo->prepare('UPDATE site_sync_api_keys SET last_used_at=UTC_TIMESTAMP() WHERE id=:id')->execute(['id'=>$row['id']]);
    $row['scopes']=$scopes;return $row;
}

function cms_site_sync_scope_require(array $apiKey,string $scope): void
{
    if(!in_array($scope,$apiKey['scopes']??[],true))throw new RuntimeException('کلید API مجوز لازم برای این عملیات را ندارد.');
}

function cms_site_sync_record_change(PDO $pdo,string $collection,string $recordId,string $state='active',?int $actorId=null): void
{
    $allowed=['content','categories','menus','media','site'];
    if(!in_array($collection,$allowed,true)||$recordId===''||strlen($recordId)>190
        ||preg_match('//u',$recordId)!==1||!in_array($state,['active','deleted'],true))return;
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
        $safe=['site_name','site_tagline','homepage_page_id','blog_homepage_page_id','favicon_media_public_id','default_article_category_id'];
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

function cms_site_sync_record_revision(string $collection,string $recordId,string $state,?array $data): string
{
    return hash('sha256',json_encode(['collection'=>$collection,'id'=>$recordId,'state'=>$state,'data'=>$data??[]],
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

function cms_site_sync_capabilities(): array
{
    return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'maxJsonBytes'=>CMS_SITE_SYNC_MAX_JSON_BYTES,'maxPageSize'=>CMS_SITE_SYNC_MAX_PAGE,
        'maxBatchSize'=>CMS_SITE_SYNC_MAX_BATCH,'idempotency'=>true,'collections'=>[
            ['name'=>'content','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['content_type','slug','title','excerpt','status','published_at','seo_keyword','seo_title','seo_description','robots','content','category_slugs']],
            ['name'=>'categories','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['slug','name','description']],
            ['name'=>'menus','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['name','slug','status','custom_html','template_key','overlay_enabled','sticky_enabled','items']],
            ['name'=>'site','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['site_name','site_tagline','homepage_page_public_id','blog_homepage_page_public_id','favicon_media_public_id','default_article_category_slug']],
            ['name'=>'media','mode'=>'bidirectional','supportsDelete'=>false,'readableFields'=>['public_id','original_name','mime_type','file_size','width','height','alt_text','sha256']],
        ]];
}

function cms_site_sync_http_request(string $method,string $route,array $query=[],?array $payload=null,?string $peerConfig=null): array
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
        'Authorization: Bearer '.$config['api_key'],'Accept: application/json','Content-Type: application/json'],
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

function cms_site_sync_history_append(string $action,int $items,string $result): void
{
    if(!in_array($action,['scan','send','receive','configure','key-create','key-revoke'],true)||!in_array($result,['success','failed'],true)||$items<0||$items>CMS_SITE_SYNC_MAX_HISTORY)return;
    try{$workspace=cms_site_sync_workspace();$path=$workspace['history'].DIRECTORY_SEPARATOR.gmdate('Y-m').'.jsonl';
        if(is_link($path))return;$line=json_encode(['at'=>gmdate(DATE_ATOM),'action'=>$action,'items'=>$items,'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if(is_string($line))@file_put_contents($path,$line."\n",FILE_APPEND|LOCK_EX);
    }catch(Throwable $e){error_log('Kaveh site sync history failed: '.get_class($e));}
}
