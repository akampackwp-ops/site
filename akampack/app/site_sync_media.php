<?php
declare(strict_types=1);

require_once __DIR__ . '/media_storage.php';
require_once __DIR__ . '/media_repository.php';

/** Read and verify a local media file without exposing its storage name. */
function cms_site_sync_local_media_read(PDO $pdo,string $publicId): array
{
    if(!cms_media_public_id_is_valid($publicId))throw new InvalidArgumentException('شناسه رسانه معتبر نیست.');
    $q=$pdo->prepare('SELECT stored_name,original_name,mime_type,file_size,width,height,alt_text,content_sha256 FROM media_items WHERE public_id=:id LIMIT 1');
    $q->execute(['id'=>$publicId]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!is_array($row))throw new InvalidArgumentException('رسانه لوکال پیدا نشد.');
    $stored=(string)$row['stored_name'];
    if($stored===''||basename($stored)!==$stored||str_contains($stored,'..')||str_contains($stored,'/')||str_contains($stored,'\\'))throw new RuntimeException('مسیر رسانه لوکال معتبر نیست.');
    $dirs=cms_media_storage_directories();$file=$dirs['public_files'].DIRECTORY_SEPARATOR.$stored;
    if(is_link($file)||!is_file($file)||realpath(dirname($file))!==realpath($dirs['public_files']))throw new RuntimeException('فایل رسانه لوکال امن یا در دسترس نیست.');
    $size=(int)filesize($file);if($size<1||$size>CMS_MEDIA_MAX_VIDEO_BYTES)throw new RuntimeException('حجم رسانه لوکال از سقف انتقال بیشتر است.');
    $bytes=file_get_contents($file);if(!is_string($bytes)||strlen($bytes)!==$size)throw new RuntimeException('خواندن کامل فایل رسانه لوکال ناموفق بود.');
    $hash=hash('sha256',$bytes);
    if(is_string($row['content_sha256'])&&$row['content_sha256']!==''&&!hash_equals((string)$row['content_sha256'],$hash))throw new RuntimeException('SHA-256 رسانه لوکال با دیتابیس یکسان نیست.');
    return ['bytes'=>$bytes,'metadata'=>['sha256'=>$hash,'mime'=>$row['mime_type'],'name'=>$row['original_name'],
        'alt'=>$row['alt_text']??'','width'=>$row['width'],'height'=>$row['height']]];
}

/** Stream a media file through the versioned API; no binary is embedded in JSON. */
function cms_site_sync_http_media_request(string $method,string $publicId,?string $bytes=null,array $metadata=[],?string $expectedSha256=null): array|string
{
    $config=cms_site_sync_peer_config_read();
    if(!$config['configured'])throw new RuntimeException('اتصال سایت مقابل تنظیم نشده است.');
    if(!function_exists('curl_init'))throw new RuntimeException('افزونه cURL برای انتقال رسانه در دسترس نیست.');
    if(!preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D',$publicId))throw new InvalidArgumentException('شناسه رسانه معتبر نیست.');
    $url=$config['peer_url'].'/api/site-sync/v1/media/'.$publicId;
    $resolvedAddresses=cms_site_sync_peer_resolve($config['peer_url']);
    $headers=['Authorization: Bearer '.$config['api_key'],'Accept: application/octet-stream'];
    if($method==='PUT'){
        if(!is_string($bytes)||$bytes===''||strlen($bytes)>CMS_MEDIA_MAX_VIDEO_BYTES)throw new InvalidArgumentException('حجم رسانه برای انتقال معتبر نیست.');
        $headers=['Authorization: Bearer '.$config['api_key'],'Accept: application/json','Content-Type: application/octet-stream',
            'X-Media-SHA256: '.(string)($metadata['sha256']??''),'X-Media-Mime: '.(string)($metadata['mime']??''),
            'X-Media-Name: '.rawurlencode((string)($metadata['name']??'media.bin')),
            'X-Media-Alt: '.rawurlencode((string)($metadata['alt']??''))];
        if(isset($metadata['width']))$headers[]='X-Media-Width: '.(string)$metadata['width'];
        if(isset($metadata['height']))$headers[]='X-Media-Height: '.(string)$metadata['height'];
        if($expectedSha256!==null)$headers[]='X-Media-Expected-Sha256: '.$expectedSha256;
    }
    $ch=curl_init($url);if($ch===false)throw new RuntimeException('ساخت اتصال رسانه ناموفق بود.');
    $options=[CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>180,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_MAXFILESIZE=>CMS_MEDIA_MAX_VIDEO_BYTES];
    if($method==='PUT'){$options[CURLOPT_CUSTOMREQUEST]='PUT';$options[CURLOPT_POSTFIELDS]=$bytes;}
    else{$options[CURLOPT_HTTPGET]=true;}
    if($resolvedAddresses!==[])$options[CURLOPT_RESOLVE]=$resolvedAddresses;
    curl_setopt_array($ch,$options);
    $response=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$type=strtolower(trim(explode(';',(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE))[0]));$error=curl_error($ch);curl_close($ch);
    if(!is_string($response)||$status<200||$status>=300)throw new RuntimeException('انتقال فایل رسانه ناموفق بود (HTTP '.$status.'). '.substr((string)$error,0,120));
    if($method==='GET'){
        if($response===''||strlen($response)>CMS_MEDIA_MAX_VIDEO_BYTES||!in_array($type,['image/jpeg','image/png','image/webp','video/mp4','video/webm'],true))throw new RuntimeException('پاسخ فایل رسانه معتبر نیست.');
        return $response;
    }
    if(strlen($response)>65536||$type!=='application/json')throw new RuntimeException('پاسخ ثبت رسانه معتبر نیست.');
    $decoded=json_decode($response,true,16,JSON_THROW_ON_ERROR);
    if(!is_array($decoded)||($decoded['apiVersion']??null)!==CMS_SITE_SYNC_API_VERSION)throw new RuntimeException('نسخه API انتقال رسانه سازگار نیست.');
    return $decoded;
}

/** Store a media binary using a hash precondition; retain the previous file until SQL commits. */
function cms_site_sync_media_upload(PDO $pdo,array $apiKey,string $publicId,string $bytes,array $headers): array
{
    cms_site_sync_scope_require($apiKey,'media:write');
    if(!cms_media_public_id_is_valid($publicId)||$bytes===''||strlen($bytes)>CMS_MEDIA_MAX_VIDEO_BYTES)throw new InvalidArgumentException('شناسه یا حجم رسانه معتبر نیست.');
    $hash=strtolower((string)($headers['sha256']??''));$mime=(string)($headers['mime']??'');
    if(preg_match('/\A[a-f0-9]{64}\z/D',$hash)!==1||!hash_equals($hash,hash('sha256',$bytes)))throw new InvalidArgumentException('SHA-256 فایل رسانه معتبر نیست.');
    $extension=match($mime){'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','video/mp4'=>'mp4','video/webm'=>'webm',default=>throw new InvalidArgumentException('نوع رسانه پشتیبانی نمی‌شود.')};
    $limit=str_starts_with($mime,'image/')?CMS_MEDIA_MAX_BYTES:CMS_MEDIA_MAX_VIDEO_BYTES;
    if(strlen($bytes)>$limit||(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes)!==$mime)throw new InvalidArgumentException('نوع یا حجم رسانه معتبر نیست.');
    if(($mime==='video/mp4'&&(strlen($bytes)<12||substr($bytes,4,4)!=='ftyp'))
        ||($mime==='video/webm'&&!str_starts_with($bytes,"\x1A\x45\xDF\xA3")))throw new InvalidArgumentException('امضای محتوای ویدئو معتبر نیست.');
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
            ||$image[0]*$image[1]>CMS_MEDIA_MAX_PIXELS)throw new InvalidArgumentException('ساختار تصویر معتبر نیست.');
        $width=(int)$image[0];$height=(int)$image[1];
    }
    $actorId=(int)($apiKey['created_by']??0);if($actorId<1)throw new RuntimeException('کاربر مالک کلید API دیگر معتبر نیست.');
    $dirs=cms_media_storage_directories();$newName='s'.strtolower($publicId).'-'.substr(bin2hex(random_bytes(8)),0,16).'.'.$extension;
    $newPath=$dirs['public_files'].DIRECTORY_SEPARATOR.$newName;$oldPath=null;$created=false;
    try{
        $pdo->beginTransaction();
        if(function_exists('cms_authorization_lock_permission')&&!cms_authorization_lock_permission($pdo,$actorId,'media.manage'))throw new RuntimeException('مجوز مدیریت رسانه برای این کلید لغو شده است.');
        $q=$pdo->prepare('SELECT id,stored_name,content_sha256 FROM media_items WHERE public_id=:id LIMIT 1 FOR UPDATE');$q->execute(['id'=>$publicId]);$old=$q->fetch(PDO::FETCH_ASSOC);
        if(is_array($old)){
            $oldStored=(string)$old['stored_name'];
            if($oldStored===''||basename($oldStored)!==$oldStored||str_contains($oldStored,'..')||str_contains($oldStored,'/')||str_contains($oldStored,'\\'))throw new RuntimeException('مسیر رسانه مقصد معتبر نیست.');
            $oldPath=$dirs['public_files'].DIRECTORY_SEPARATOR.$oldStored;
            if(is_link($oldPath)||!is_file($oldPath)||realpath(dirname($oldPath))!==realpath($dirs['public_files']))throw new RuntimeException('فایل رسانه مقصد امن یا در دسترس نیست.');
            $storedHash=(string)($old['content_sha256']??'');
            $oldHash=(string)hash_file('sha256',$oldPath);
            if($oldHash===''||($storedHash!==''&&!hash_equals($storedHash,$oldHash)))throw new RuntimeException('SHA-256 فایل رسانه مقصد با رکورد دیتابیس یکسان نیست.');
            $expected=strtolower((string)($headers['expected_sha256']??''));
            if($oldHash!==''&&hash_equals($oldHash,$hash)){
                $metadataDiffers=(string)($old['content_sha256']??'')!==$hash;
                $currentMeta=$pdo->prepare('SELECT original_name,mime_type,file_size,width,height,alt_text FROM media_items WHERE id=:id');
                $currentMeta->execute(['id'=>$old['id']]);$meta=$currentMeta->fetch(PDO::FETCH_ASSOC)?:[];
                $metadataDiffers=$metadataDiffers
                    ||(string)($meta['original_name']??'')!==$name||(string)($meta['mime_type']??'')!==$mime
                    ||(int)($meta['file_size']??0)!==strlen($bytes)||($meta['width']??null)!=$width
                    ||($meta['height']??null)!=$height||(string)($meta['alt_text']??'')!==$alt;
                if(!$metadataDiffers){$pdo->commit();return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'public_id'=>$publicId,'sha256'=>$hash,'unchanged'=>true];}
                if($expected===''||!hash_equals($oldHash,$expected))throw new CmsSiteSyncConflictException('فراداده رسانه مقصد از زمان بررسی تغییر کرده است؛ دوباره مقایسه کن.');
                $pdo->prepare('UPDATE media_items SET original_name=:name,mime_type=:mime,file_size=:size,width=:width,height=:height,alt_text=:alt,content_sha256=:hash WHERE id=:id')
                    ->execute(['name'=>$name,'mime'=>$mime,'size'=>strlen($bytes),'width'=>$width,'height'=>$height,'alt'=>$alt,'hash'=>$hash,'id'=>$old['id']]);
                cms_site_sync_record_change($pdo,'media',$publicId,'active',$actorId);
                $pdo->commit();
                return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'public_id'=>$publicId,'sha256'=>$hash,'unchanged'=>false,'metadataOnly'=>true];
            }
            if($expected===''||$oldHash===''||!hash_equals($oldHash,$expected))throw new CmsSiteSyncConflictException('رسانه مقصد از زمان بررسی تغییر کرده است؛ دوباره مقایسه کن.');
        }
        if(file_exists($newPath)||is_link($newPath)||file_put_contents($newPath,$bytes,LOCK_EX)!==strlen($bytes))throw new RuntimeException('ذخیره فایل رسانه ناموفق بود.');
        $created=true;if(PHP_OS_FAMILY!=='Windows')@chmod($newPath,0644);
        if(is_array($old)){
            $pdo->prepare('UPDATE media_items SET stored_name=:stored,original_name=:name,mime_type=:mime,file_size=:size,width=:width,height=:height,alt_text=:alt,content_sha256=:hash WHERE id=:id')
                ->execute(['stored'=>$newName,'name'=>$name,'mime'=>$mime,'size'=>strlen($bytes),'width'=>$width,'height'=>$height,'alt'=>$alt,'hash'=>$hash,'id'=>$old['id']]);
        }else{
            $pdo->prepare('INSERT INTO media_items(public_id,stored_name,original_name,mime_type,file_size,width,height,alt_text,content_sha256,created_by) VALUES(:id,:stored,:name,:mime,:size,:width,:height,:alt,:hash,:actor)')
                ->execute(['id'=>$publicId,'stored'=>$newName,'name'=>$name,'mime'=>$mime,'size'=>strlen($bytes),'width'=>$width,'height'=>$height,'alt'=>$alt,'hash'=>$hash,'actor'=>$actorId]);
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

/** Move a selected media item in either direction after the compare revisions are revalidated. */
function cms_site_sync_media_transfer(PDO $pdo,int $actorId,string $direction,string $publicId,array $source,array $target): array
{
    $sourceData=$source['data']??null;$targetData=$target['data']??null;
    if(!is_array($sourceData)||!is_string($sourceData['sha256']??null))throw new RuntimeException('فراداده فایل منبع معتبر نیست.');
    $expected=is_array($targetData)?(string)($targetData['sha256']??''):'';$expected=$expected!==''?$expected:null;
    if($direction==='send'){
        $media=cms_site_sync_local_media_read($pdo,$publicId);
        if(!hash_equals((string)$sourceData['sha256'],(string)$media['metadata']['sha256']))throw new RuntimeException('رسانه لوکال پس از مقایسه تغییر کرده است؛ دوباره بررسی کن.');
        return cms_site_sync_http_media_request('PUT',$publicId,$media['bytes'],$media['metadata'],$expected);
    }
    $bytes=cms_site_sync_http_media_request('GET',$publicId);
    if(!is_string($bytes)||strlen($bytes)!==(int)($sourceData['file_size']??-1)||!hash_equals((string)$sourceData['sha256'],hash('sha256',$bytes)))throw new RuntimeException('فایل رسانه دریافتی با نسخه بررسی‌شده یکسان نیست.');
    $localKey=cms_site_sync_local_api_key($pdo,$actorId);
    $headers=['sha256'=>$sourceData['sha256'],'mime'=>$sourceData['mime_type'],'name'=>$sourceData['original_name'],
        'alt'=>$sourceData['alt_text']??'','width'=>$sourceData['width']??null,'height'=>$sourceData['height']??null];
    if($expected!==null)$headers['expected_sha256']=$expected;
    return cms_site_sync_media_upload($pdo,$localKey,$publicId,$bytes,$headers);
}
