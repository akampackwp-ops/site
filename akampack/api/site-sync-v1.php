<?php
declare(strict_types=1);

define('CMS_SKIP_MODULE_BOOT', true);
require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/site_sync.php';
require_once dirname(__DIR__) . '/app/media_storage.php';
require_once dirname(__DIR__) . '/app/media_repository.php';

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Vary: Authorization');

$send = static function (int $status,array $body): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['apiVersion'=>CMS_SITE_SYNC_API_VERSION]+$body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
};

try {
    $method=strtoupper((string)($_SERVER['REQUEST_METHOD']??''));
    $route=trim((string)($_GET['route']??''),'/');
    $authorization=(string)($_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'');
    if($authorization===''&&function_exists('getallheaders')){
        foreach(getallheaders() as $name=>$value)if(strtolower((string)$name)==='authorization')$authorization=(string)$value;
    }
    $pdo=cms_auth_db();
    $apiKey=cms_site_sync_api_key_authenticate($pdo,$authorization);
    if($apiKey===null)$send(401,['error'=>'unauthorized','message'=>'کلید API معتبر نیست یا لغو شده است.']);
    if($method==='GET'&&$route==='capabilities'){
        cms_site_sync_scope_require($apiKey,'read');
        $send(200,cms_site_sync_capabilities());
    }
    if($method==='GET'&&preg_match('/\Acollections\/(content|categories|menus|media|site)\/changes\z/D',$route,$match)===1){
        $cursor=is_string($_GET['cursor']??null)&&$_GET['cursor']!==''?$_GET['cursor']:null;
        $limit=isset($_GET['limit'])?filter_var($_GET['limit'],FILTER_VALIDATE_INT):50;
        if(!is_int($limit)||$limit<1||$limit>CMS_SITE_SYNC_MAX_PAGE)$send(422,['error'=>'invalid_limit','message'=>'اندازه صفحه معتبر نیست.']);
        $page=cms_site_sync_collection_page($pdo,$apiKey,$match[1],$cursor,$limit);
        $send(200,$page);
    }
    if($method==='PUT'&&preg_match('/\Amedia\/([0-9A-HJKMNP-TV-Z]{26})\z/D',$route,$match)===1){
        cms_site_sync_scope_require($apiKey,'media:write');
        $length=filter_var($_SERVER['CONTENT_LENGTH']??null,FILTER_VALIDATE_INT);
        if($length===false||$length===null||$length<1||$length>CMS_MEDIA_MAX_VIDEO_BYTES)$send(413,['error'=>'payload_too_large','message'=>'حجم فایل رسانه معتبر نیست.']);
        $bytes=file_get_contents('php://input',false,null,0,CMS_MEDIA_MAX_VIDEO_BYTES+1);
        if(!is_string($bytes)||strlen($bytes)!==$length||strlen($bytes)>CMS_MEDIA_MAX_VIDEO_BYTES)$send(413,['error'=>'payload_too_large','message'=>'دریافت فایل رسانه کامل نیست.']);
        $headers=[
            'sha256'=>(string)($_SERVER['HTTP_X_MEDIA_SHA256']??''),
            'mime'=>(string)($_SERVER['HTTP_X_MEDIA_MIME']??''),
            'name'=>rawurldecode((string)($_SERVER['HTTP_X_MEDIA_NAME']??'')),
            'alt'=>rawurldecode((string)($_SERVER['HTTP_X_MEDIA_ALT']??'')),
            'width'=>$_SERVER['HTTP_X_MEDIA_WIDTH']??null,
            'height'=>$_SERVER['HTTP_X_MEDIA_HEIGHT']??null,
            'expected_sha256'=>$_SERVER['HTTP_X_MEDIA_EXPECTED_SHA256']??null,
        ];
        $result=cms_site_sync_media_upload($pdo,$apiKey,$match[1],$bytes,$headers);
        $send(200,$result);
    }
    if($method==='GET'&&preg_match('/\Amedia\/([0-9A-HJKMNP-TV-Z]{26})\z/D',$route,$match)===1){
        cms_site_sync_scope_require($apiKey,'media:read');
        $publicId=$match[1];$q=$pdo->prepare('SELECT stored_name,mime_type,file_size,content_sha256 FROM media_items WHERE public_id=:id LIMIT 1');
        $q->execute(['id'=>$publicId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))$send(404,['error'=>'not_found','message'=>'رسانه پیدا نشد.']);
        $stored=(string)$row['stored_name'];
        if($stored===''||basename($stored)!==$stored||str_contains($stored,'..')||str_contains($stored,'/')||str_contains($stored,'\\'))$send(404,['error'=>'not_found','message'=>'رسانه پیدا نشد.']);
        $dirs=cms_media_storage_directories();$file=$dirs['public_files'].DIRECTORY_SEPARATOR.$stored;
        if(is_link($file)||!is_file($file)||realpath(dirname($file))!==realpath($dirs['public_files']))$send(404,['error'=>'not_found','message'=>'رسانه پیدا نشد.']);
        $hash=(string)($row['content_sha256']??'');
        if($hash!==''&&!hash_equals($hash,(string)hash_file('sha256',$file)))$send(409,['error'=>'media_integrity','message'=>'صحت رسانه تأیید نشد.']);
        while(ob_get_level()>0)ob_end_clean();
        header('Content-Type: '.(string)$row['mime_type']);
        header('Content-Length: '.(string)filesize($file));
        header('Content-Disposition: attachment; filename="'.$publicId.'.bin"');
        readfile($file);exit;
    }
    if($method==='POST'&&$route==='apply'){
        cms_site_sync_scope_require($apiKey,'write');
        $length=filter_var($_SERVER['CONTENT_LENGTH']??null,FILTER_VALIDATE_INT);
        if($length!==false&&$length!==null&&($length<1||$length>CMS_SITE_SYNC_MAX_JSON_BYTES))$send(413,['error'=>'payload_too_large','message'=>'حجم بسته همگام‌سازی بیش از حد مجاز است.']);
        $body=file_get_contents('php://input',false,null,0,CMS_SITE_SYNC_MAX_JSON_BYTES+1);
        if(!is_string($body)||$body===''||strlen($body)>CMS_SITE_SYNC_MAX_JSON_BYTES)$send(413,['error'=>'payload_too_large','message'=>'حجم بسته همگام‌سازی معتبر نیست.']);
        $payload=json_decode($body,true,64,JSON_THROW_ON_ERROR);
        $idempotency=(string)($_SERVER['HTTP_IDEMPOTENCY_KEY']??'');
        if(!is_array($payload))$send(422,['error'=>'invalid_payload','message'=>'ساختار بسته همگام‌سازی معتبر نیست.']);
        if(!function_exists('cms_site_sync_apply_batch'))$send(501,['error'=>'not_ready','message'=>'اعمال دسته‌ای داده هنوز فعال نشده است.']);
        $result=cms_site_sync_apply_batch($pdo,$apiKey,$payload,$idempotency);
        $send(200,$result);
    }
    if($method==='POST'&&preg_match('/\Amedia\/([0-9A-HJKMNP-TV-Z]{26})\/upload\z/D',$route,$match)===1){
        cms_site_sync_scope_require($apiKey,'media:write');
        $upload=$_FILES['file']??null;
        if(!is_array($upload)||!is_string($upload['tmp_name']??null)||!is_int($upload['error']??null)
            ||!is_int($upload['size']??null)||$upload['error']!==UPLOAD_ERR_OK) {
            $send(422,['error'=>'invalid_media_upload','message'=>'فایل رسانه بارگذاری نشده یا معتبر نیست.']);
        }
        $publicId=$match[1];$q=$pdo->prepare('SELECT content_sha256 FROM media_items WHERE public_id=:id LIMIT 1');$q->execute(['id'=>$publicId]);$currentHash=$q->fetchColumn();
        $ifMatch=(string)($_SERVER['HTTP_IF_MATCH']??'');$ifNoneMatch=(string)($_SERVER['HTTP_IF_NONE_MATCH']??'');
        $altText=is_string($_POST['alt_text']??null)?$_POST['alt_text']:'';
        $actorId=(int)($apiKey['created_by']??0);
        if($actorId<1)$actorId=(int)$pdo->query("SELECT id FROM users WHERE status='active' ORDER BY id LIMIT 1")->fetchColumn();
        if($currentHash===false){
            if($ifNoneMatch!=='*'||$ifMatch!=='')$send(412,['error'=>'media_precondition','message'=>'رسانه مقصد از زمان بررسی تغییر کرده است.']);
            $result=cms_media_repository_create($pdo,$actorId,$upload,$altText,$publicId);
        }else{
            $ifMatch=trim($ifMatch,'"');
            if($ifMatch===''||!preg_match('/\A[a-f0-9]{64}\z/D',$ifMatch)||$ifNoneMatch!=='*') {
                if($ifNoneMatch!=='')$send(412,['error'=>'media_precondition','message'=>'شرط نسخه رسانه معتبر نیست.']);
                $send(428,['error'=>'media_precondition_required','message'=>'برای جایگزینی رسانه، If-Match الزامی است.']);
            }
            if(!hash_equals((string)$currentHash,$ifMatch))$send(412,['error'=>'media_precondition','message'=>'رسانه مقصد از زمان بررسی تغییر کرده است.']);
            $result=cms_media_repository_replace($pdo,$actorId,$publicId,$upload,$altText,$ifMatch);
        }
        $send(200,['media'=>$result,'state'=>'active']);
    }
    $send(404,['error'=>'not_found','message'=>'مسیر API همگام‌سازی پیدا نشد.']);
} catch (CmsSiteSyncConflictException $exception) {
    $send(409,['error'=>'revision_conflict','message'=>$exception->getMessage()]);
} catch (InvalidArgumentException $exception) {
    $send(422,['error'=>'invalid_request','message'=>$exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('Kaveh site sync API v1 failed: '.get_class($exception).' / '.$exception->getMessage());
    $send(500,['error'=>'internal_error','message'=>'درخواست همگام‌سازی در سایت مقصد ناموفق بود.']);
}
