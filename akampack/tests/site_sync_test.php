<?php
declare(strict_types=1);

// Keep this suite independent from a real installed CMS config. The
// authorization lock below mirrors the production locking query against the
// in-memory fixture tables, so the media write path is exercised instead of
// exiting early from auth.php when CI has no site config.php.
if (!function_exists('cms_authorization_lock_permission')) {
    function cms_authorization_lock_permission(PDO $pdo, int $userId, string $permission): bool
    {
        if ($userId < 1 || !$pdo->inTransaction()
            || preg_match('/\\A[a-z][a-z0-9_.-]{1,99}\\z/D', $permission) !== 1) {
            return false;
        }
        $sql = 'SELECT u.id
            FROM users u
            INNER JOIN user_roles ur ON ur.user_id = u.id
            INNER JOIN role_permissions rp ON rp.role_id = ur.role_id
            INNER JOIN permissions p ON p.id = rp.permission_id
            WHERE u.id = :user_id AND u.status = \'active\' AND p.slug = :permission
            LIMIT 1';
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') $sql .= ' FOR UPDATE';
        $statement = $pdo->prepare($sql);
        $statement->execute(['user_id' => $userId, 'permission' => $permission]);
        return $statement->fetchColumn() !== false;
    }
}
require_once dirname(__DIR__) . '/app/installation_preflight.php';
require_once dirname(__DIR__) . '/app/site_sync.php';
require_once dirname(__DIR__) . '/app/media_repository.php';
require_once dirname(__DIR__) . '/app/site_sync_media.php';

$checks=0;
$assert=static function(bool $condition,string $label)use(&$checks):void{$checks++;if(!$condition)throw new RuntimeException('Site sync test failed: '.$label);};
$throws=static function(callable $fn):bool{try{$fn();return false;}catch(Throwable){return true;}};

$assert(cms_site_sync_peer_url_validate('https://example.com')==='https://example.com','HTTPS peer origin is accepted');
$assert($throws(static fn()=>cms_site_sync_peer_url_validate('http://example.com')),'remote HTTP is rejected');
$assert($throws(static fn()=>cms_site_sync_peer_url_validate('https://user:pass@example.com')),'credentials in peer URL are rejected');
$assert($throws(static fn()=>cms_site_sync_peer_url_validate('https://example.com/path')),'peer URL path is rejected');
$assert($throws(static fn()=>cms_site_sync_peer_url_validate('https://example.com/?key=x')),'query strings are rejected');
$assert($throws(static fn()=>cms_site_sync_peer_url_validate('https://localhost')),'localhost is rejected as a peer');
$assert($throws(static fn()=>cms_site_sync_peer_url_validate('https://127.0.0.1')),'loopback IPs are rejected as peers');
$assert($throws(static fn()=>cms_site_sync_peer_url_validate('https://10.0.0.1')),'private IPs are rejected as peers');
$assert(cms_site_sync_path_within('/srv/private/site-sync/staging','/srv/private'),'private path containment accepts children');
$assert(!cms_site_sync_path_within('/srv/private-other/file','/srv/private'),'private path containment rejects prefix lookalikes');

$private=sys_get_temp_dir().DIRECTORY_SEPARATOR.'kaveh-sync-v1-'.bin2hex(random_bytes(8));
if(!mkdir($private,0700,true))throw new RuntimeException('Could not create temporary private root.');
try{
    $workspace=cms_site_sync_workspace($private);
    if(!defined('CMS_PRIVATE_PATH'))define('CMS_PRIVATE_PATH',$private);
    $assert(is_dir($workspace['staging'])&&is_dir($workspace['history']),'private workspace directories are created');
    $secret='ssk_'.rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
    cms_site_sync_peer_config_save('https://example.com',$secret,'Online host',$private);
    $config=cms_site_sync_peer_config_read($private);
    $assert($config['configured']===true&&$config['peer_name']==='Online host','peer configuration round-trips');
    $assert(hash_equals($secret,$config['api_key']),'Bearer API key is preserved in private config');
    $assert(!str_contains(file_get_contents($workspace['peer']),'shared_secret'),'legacy shared-secret format is not stored');

    $pdo=new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY,status TEXT NOT NULL)');
    $pdo->exec("INSERT INTO users(id,status) VALUES(7,'active')");
    $pdo->exec('CREATE TABLE user_roles (id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER NOT NULL,role_id INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE role_permissions (id INTEGER PRIMARY KEY AUTOINCREMENT,role_id INTEGER NOT NULL,permission_id INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE permissions (id INTEGER PRIMARY KEY,slug TEXT NOT NULL UNIQUE)');
    $pdo->exec("INSERT INTO permissions(id,slug) VALUES(1,'settings.manage'),(2,'media.manage')");
    $pdo->exec('INSERT INTO user_roles(user_id,role_id) VALUES(7,1)');
    $pdo->exec('INSERT INTO role_permissions(role_id,permission_id) VALUES(1,1),(1,2)');
    $pdo->exec('CREATE TABLE site_sync_api_keys (id INTEGER PRIMARY KEY AUTOINCREMENT,key_id TEXT,key_hash TEXT,label TEXT,scopes_json TEXT,created_by INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP,last_used_at TEXT,expires_at TEXT,revoked_at TEXT)');
    $pdo->exec('CREATE TABLE site_sync_changes (seq INTEGER PRIMARY KEY AUTOINCREMENT,collection TEXT NOT NULL,record_id TEXT NOT NULL,state TEXT NOT NULL,changed_at TEXT DEFAULT CURRENT_TIMESTAMP,actor_id INTEGER)');
    $pdo->exec('CREATE TABLE site_sync_idempotency (id INTEGER PRIMARY KEY AUTOINCREMENT,api_key_id INTEGER,idempotency_key TEXT,payload_hash TEXT,response_json TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    $pdo->exec('CREATE TABLE content_categories (id INTEGER PRIMARY KEY AUTOINCREMENT,slug TEXT UNIQUE NOT NULL,name TEXT NOT NULL,description TEXT NULL)');
    $pdo->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY AUTOINCREMENT,public_id TEXT UNIQUE NOT NULL,stored_name TEXT NOT NULL,content_sha256 TEXT NOT NULL,original_name TEXT NOT NULL,mime_type TEXT NOT NULL,file_size INTEGER NOT NULL,width INTEGER NULL,height INTEGER NULL,alt_text TEXT NULL,created_by INTEGER NOT NULL)');
    $key=cms_site_sync_api_key_create($pdo,7,'Local bridge');
    $assert(preg_match('/\Assk_[A-Za-z0-9_-]{43}\z/D',$key['secret'])===1,'API key has the expected one-time secret format');
    $stored=$pdo->query('SELECT key_hash FROM site_sync_api_keys')->fetchColumn();
    $assert(is_string($stored)&&hash_equals($stored,hash('sha256',$key['secret'])),'only a SHA-256 hash is persisted');
    $assert(!hash_equals((string)$stored,$key['secret']),'plaintext API key is not stored');
    $assert($key['scopes']===['read','write','media:read','media:write'],'default key scopes include bidirectional media access');
    $authenticated=cms_site_sync_api_key_authenticate($pdo,'Bearer '.$key['secret']);
    $assert(is_array($authenticated)&&$authenticated['key_id']===$key['key_id'],'valid Bearer API key authenticates');
    $assert($throws(static fn()=>cms_site_sync_api_key_create($pdo,7,'Bad scope',['admin'])),'unknown API scopes are rejected');

    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=',true);
    if(!is_string($png)||$png==='')throw new RuntimeException('Could not create media fixture bytes.');
    $mediaId='01ARZ3NDEKTSV4RRFFQ69G5FAZ';
    $mediaPath=$workspace['staging'].DIRECTORY_SEPARATOR.'media-fixture.png';
    file_put_contents($mediaPath,$png,LOCK_EX);
    $mediaHash=hash('sha256',$png);
    $mediaHeaders=['sha256'=>$mediaHash,'mime'=>'image/png','name'=>'fixture.png','alt'=>'Fixture image'];
    $mediaCreated=cms_site_sync_media_upload_file($pdo,$authenticated,$mediaId,$mediaPath,$mediaHeaders);
    $assert(($mediaCreated['sha256']??null)===$mediaHash,'binary media is stored after SHA-256 verification');
    $mediaRecord=cms_site_sync_record_data($pdo,'media',$mediaId);
    $assert(is_array($mediaRecord)&&$mediaRecord['alt_text']==='Fixture image','media metadata and stable public ID are persisted');
    $mediaRevision=cms_site_sync_record_revision('media',$mediaId,'active',$mediaRecord);
    $mediaHeaders['expected_sha256']=$mediaHash;$mediaHeaders['expected_revision']=$mediaRevision;$mediaHeaders['alt']='Updated fixture alt';
    $mediaUpdated=cms_site_sync_media_upload_file($pdo,$authenticated,$mediaId,$mediaPath,$mediaHeaders);
    $assert(($mediaUpdated['metadataOnly']??false)===true,'media metadata-only changes use revision preconditions');
    $mediaRecord2=cms_site_sync_record_data($pdo,'media',$mediaId);
    $assert($mediaRecord2['alt_text']==='Updated fixture alt','media alt text updates without rewriting identical binary');
    $staleMediaHeaders=$mediaHeaders;$staleMediaHeaders['alt']='Stale update';
    $assert($throws(static fn()=>cms_site_sync_media_upload_file($pdo,$authenticated,$mediaId,$mediaPath,$staleMediaHeaders)),'stale media record revision is rejected');
    @unlink($mediaPath);

    $categoryData=['slug'=>'sync-category','name'=>'Sync category','description'=>null];
    $categoryRevision=cms_site_sync_record_revision('categories','sync-category','active',$categoryData);
    $batch=['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'batchId'=>bin2hex(random_bytes(16)),'items'=>[
        ['collection'=>'categories','id'=>'sync-category','state'=>'active','revision'=>$categoryRevision,'expectedRevision'=>null,'data'=>$categoryData],
    ]];
    $idempotency=bin2hex(random_bytes(32));
    $applied=cms_site_sync_apply_batch($pdo,$authenticated,$batch,$idempotency);
    $assert(($applied['atomic']??false)===true&&($applied['applied']??0)===1,'apply batch atomically creates an allowlisted category');
    $assert($pdo->query("SELECT COUNT(*) FROM content_categories WHERE slug='sync-category'")->fetchColumn()===1,'applied category is persisted');
    $replayed=cms_site_sync_apply_batch($pdo,$authenticated,$batch,$idempotency);
    $assert(($replayed['replayed']??false)===true&&$pdo->query('SELECT COUNT(*) FROM site_sync_changes')->fetchColumn()===3,'identical idempotency retry does not duplicate changes');
    $staleBatch=$batch;$staleBatch['batchId']=bin2hex(random_bytes(16));
    $assert($throws(static fn()=>cms_site_sync_apply_batch($pdo,$authenticated,$staleBatch,bin2hex(random_bytes(32)))),'stale create precondition is rejected');
    $validSecond=['slug'=>'rollback-category','name'=>'Rollback category','description'=>null];
    $invalidSecond=['slug'=>'../invalid','name'=>'Invalid category','description'=>null];
    $atomicBatch=['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'batchId'=>bin2hex(random_bytes(16)),'items'=>[
        ['collection'=>'categories','id'=>'rollback-category','state'=>'active','revision'=>cms_site_sync_record_revision('categories','rollback-category','active',$validSecond),'expectedRevision'=>null,'data'=>$validSecond],
        ['collection'=>'categories','id'=>'../invalid','state'=>'active','revision'=>cms_site_sync_record_revision('categories','../invalid','active',$invalidSecond),'expectedRevision'=>null,'data'=>$invalidSecond],
    ]];
    $assert($throws(static fn()=>cms_site_sync_apply_batch($pdo,$authenticated,$atomicBatch,bin2hex(random_bytes(32)))),'invalid item aborts the entire batch');
    $assert($pdo->query("SELECT COUNT(*) FROM content_categories WHERE slug='rollback-category'")->fetchColumn()===0,'failed batch rolls back earlier category writes');

    cms_site_sync_record_change($pdo,'content','01ARZ3NDEKTSV4RRFFQ69G5FAV','deleted',7);
    $apiKey=['key_hash'=>str_repeat('a',64),'scopes'=>['read']];
    $page=cms_site_sync_collection_page($pdo,$apiKey,'content',null,10);
    $assert(count($page['items'])===1&&$page['items'][0]['state']==='deleted','change feed emits logical tombstones');
    $assert($page['complete']===true&&$page['items'][0]['data']===[],'tombstones carry no content payload');
    $cursor=cms_site_sync_cursor_decode($page['cursor'],'content',$apiKey['key_hash']);
    $contentSequence=(int)$pdo->query("SELECT MAX(seq) FROM site_sync_changes WHERE collection='content'")->fetchColumn();
    $globalSnapshot=(int)$pdo->query('SELECT MAX(seq) FROM site_sync_changes')->fetchColumn();
    $assert($cursor['after']===$contentSequence&&$cursor['snapshot']===$globalSnapshot,'opaque cursor advances to the latest collection event within a globally stable snapshot');
    $assert($throws(static fn()=>cms_site_sync_cursor_decode($page['cursor'],'menus',$apiKey['key_hash'])),'cursor cannot be reused for another collection');
    $tampered=substr($page['cursor'],0,-1).(str_ends_with($page['cursor'],'0')?'1':'0');
    $assert($throws(static fn()=>cms_site_sync_cursor_decode($tampered,'content',$apiKey['key_hash'])),'cursor tampering is rejected');
    cms_site_sync_record_change($pdo,'content','01ARZ3NDEKTSV4RRFFQ69G5FAW','deleted',7);
    $stable=cms_site_sync_collection_page($pdo,$apiKey,'content',$page['cursor'],10);
    $assert($stable['items']===[]&&$stable['complete']===true,'existing cursor remains pinned to its original snapshot');
    $fresh=cms_site_sync_collection_page($pdo,$apiKey,'content',null,10);
    $assert(count($fresh['items'])===2&&$fresh['cursor']!==$page['cursor'],'a new snapshot includes later changes');
    $assert($throws(static fn()=>cms_site_sync_collection_page($pdo,$apiKey,'content',null,101)),'page size is bounded');

    $revisionA=cms_site_sync_record_revision('content','item-1','active',['title'=>'A']);
    $revisionB=cms_site_sync_record_revision('content','item-1','active',['title'=>'B']);
    $assert($revisionA!==$revisionB&&$revisionA===cms_site_sync_record_revision('content','item-1','active',['title'=>'A']),'record revisions are deterministic opaque hashes');
    $caps=cms_site_sync_capabilities();
    $assert($caps['apiVersion']==='1.0'&&$caps['maxJsonBytes']===5242880,'versioned API capabilities are published');
    $assert(function_exists('cms_site_sync_media_upload_file'),'authenticated binary media upload service is available');
    $mediaMode=array_values(array_filter($caps['collections'],static fn($item)=>$item['name']==='media'))[0]['mode']??'';
    $assert($mediaMode==='bidirectional','media binary transfer is advertised in both directions');
    $assert(function_exists('cms_site_sync_apply_batch')&&function_exists('cms_site_sync_apply_direction'),'versioned batch apply and UI orchestration are available');
    $assert($revisionA===cms_site_sync_record_revision('content','item-1','active',['title'=>'A']),'revision hashes remain stable for repeated data');
    $assert(array_column($caps['collections'],'name')===['content','categories','menus','site','media'],'only approved site-data collections are exposed');
    $assert(count(array_filter($caps['collections'],static fn($item)=>$item['supportsDelete']===false))===5,'automatic destructive synchronization is disabled for all collections');
    $assert(cms_site_sync_api_key_revoke($pdo,$key['id'],7),'API key can be revoked');
    $assert(cms_site_sync_api_key_authenticate($pdo,'Bearer '.$key['secret'])===null,'revoked API key is rejected immediately');
}finally{
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($private,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($iterator as $entry){if($entry->isDir()&&!$entry->isLink())@rmdir($entry->getPathname());else@unlink($entry->getPathname());}
    @rmdir($private);
}
echo 'Site sync v1 tests passed: '.$checks.' assertions.'.PHP_EOL;
