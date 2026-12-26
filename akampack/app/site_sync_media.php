<?php
declare(strict_types=1);

require_once __DIR__ . '/media_storage.php';
require_once __DIR__ . '/media_repository.php';

/** Resolve a local media row to a verified file path and metadata. */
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
    $hash=(string)hash_file('sha256',$file);
    if($hash===''||(string)($row['content_sha256']??'')!==''&&!hash_equals((string)$row['content_sha256'],$hash))throw new RuntimeException('SHA-256 رسانه لوکال با دیتابیس یکسان نیست.');
    return ['path'=>$file,'size'=>$size,'metadata'=>['sha256'=>$hash,'mime'=>$row['mime_type'],'name'=>$row['original_name'],
        'alt'=>$row['alt_text']??'','width'=>$row['width'],'height'=>$row['height']]];
}

/** Stream a media file through the versioned API without buffering the binary in PHP memory. */
function cms_site_sync_http_media_request(string $method,string $publicId,?string $sourcePath=null,array $metadata=[],?string $expectedSha256=null,?string $expectedRevision=null): array|string
{
    $config=cms_site_sync_peer_config_read();
    if(!$config['configured'])throw new RuntimeException('اتصال سایت مقابل تنظیم نشده است.');
    if(!function_exists('curl_init'))throw new RuntimeException('افزونه cURL برای انتقال رسانه در دسترس نیست.');
    if(!preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D',$publicId))throw new InvalidArgumentException('شناسه رسانه معتبر نیست.');
    $url=$config['peer_url'].'/api/site-sync/v1/media/'.$publicId;
    $resolvedAddresses=cms_site_sync_peer_resolve($config['peer_url']);
    $headers=['Authorization: Bearer '.$config['api_key'],'Accept: application/octet-stream'];
    $options=[CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>180,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_MAXFILESIZE=>CMS_MEDIA_MAX_VIDEO_BYTES];
    if($method==='PUT'){
        if(!is_string($sourcePath)||is_link($sourcePath)||!is_file($sourcePath))throw new InvalidArgumentException('فایل رسانه برای ارسال معتبر نیست.');
        $size=(int)filesize($sourcePath);
        if($size<1||$size>CMS_MEDIA_MAX_VIDEO_BYTES||!hash_equals((string)($metadata['sha256']??''),(string)hash_file('sha256',$sourcePath)))throw new InvalidArgumentException('فایل رسانه پیش از ارسال تغییر کرده یا حجم آن معتبر نیست.');
        $input=@fopen($sourcePath,'rb');if($input===false)throw new RuntimeException('بازکردن فایل رسانه برای ارسال ناموفق بود.');
        $headers=['Authorization: Bearer '.$config['api_key'],'Accept: application/json','Content-Type: application/octet-stream',
            'X-Media-SHA256: '.(string)$metadata['sha256'],'X-Media-Mime: '.(string)$metadata['mime'],
            'X-Media-Name: '.rawurlencode((string)($metadata['name']??'media.bin')),
            'X-Media-Alt: '.rawurlencode((string)($metadata['alt']??''))];
        if(isset($metadata['width']))$headers[]='X-Media-Width: '.(string)$metadata['width'];
        if(isset($metadata['height']))$headers[]='X-Media-Height: '.(string)$metadata['height'];
        if($expectedSha256!==null)$headers[]='X-Media-Expected-Sha256: '.$expectedSha256;
        if($expectedRevision!==null)$headers[]='X-Media-Expected-Revision: '.$expectedRevision;
        $options[CURLOPT_HTTPHEADER]=$headers;$options[CURLOPT_UPLOAD]=true;$options[CURLOPT_INFILE]=$input;
        $options[CURLOPT_INFILESIZE]=$size;$options[CURLOPT_CUSTOMREQUEST]='PUT';$options[CURLOPT_RETURNTRANSFER]=true;
    }elseif($method==='GET'){
        $workspace=cms_site_sync_workspace();$downloadPath=$workspace['staging'].DIRECTORY_SEPARATOR.'media-'.bin2hex(random_bytes(12)).'.part';
        if(file_exists($downloadPath)||is_link($downloadPath))throw new RuntimeException('مسیر موقت دریافت رسانه موجود است.');
        $output=@fopen($downloadPath,'xb');if($output===false)throw new RuntimeException('ساخت فایل موقت دریافت رسانه ناموفق بود.');
        if(PHP_OS_FAMILY!=='Windows')@chmod($downloadPath,0600);
        $options[CURLOPT_HTTPGET]=true;$options[CURLOPT_FILE]=$output;$options[CURLOPT_RETURNTRANSFER]=false;
    }else{
        throw new InvalidArgumentException('روش انتقال رسانه پشتیبانی نمی‌شود.');
    }
    $ch=curl_init($url);if($ch===false){if(isset($input)&&is_resource($input))fclose($input);if(isset($output)&&is_resource($output))fclose($output);if(isset($downloadPath))@unlink($downloadPath);throw new RuntimeException('ساخت اتصال رسانه ناموفق بود.');}
    if($resolvedAddresses!==[])$options[CURLOPT_RESOLVE]=$resolvedAddresses;
    curl_setopt_array($ch,$options);$response=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    $type=strtolower(trim(explode(';',(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE))[0]));$error=curl_error($ch);curl_close($ch);
    if(isset($input)&&is_resource($input))fclose($input);
    if(isset($output)&&is_resource($output))fclose($output);
    if($method==='GET'){
        $size=is_file($downloadPath)?(int)filesize($downloadPath):0;
        if($response!==true||$status!==200||$size<1||$size>CMS_MEDIA_MAX_VIDEO_BYTES
            ||!in_array($type,['image/jpeg','image/png','image/webp','video/mp4','video/webm'],true)){
            @unlink($downloadPath);throw new RuntimeException('دریافت فایل رسانه ناموفق یا نامعتبر است (HTTP '.$status.'). '.substr((string)$error,0,120));
        }
        return $downloadPath;
    }
    if(!is_string($response)||$status<200||$status>=300||strlen($response)>65536||$type!=='application/json'){
        throw new RuntimeException('ارسال فایل رسانه ناموفق بود (HTTP '.$status.'). '.substr((string)$error,0,120));
    }
    $decoded=json_decode($response,true,16,JSON_THROW_ON_ERROR);
    if(!is_array($decoded)||($decoded['apiVersion']??null)!==CMS_SITE_SYNC_API_VERSION)throw new RuntimeException('نسخه API انتقال رسانه سازگار نیست.');
    return $decoded;
}

/** Store a staged media file with MIME, size, hash and overwrite-precondition checks. */
function cms_site_sync_media_upload_file(PDO $pdo,array $apiKey,string $publicId,string $sourcePath,array $headers): array
{
    cms_site_sync_scope_require($apiKey,'media:write');
    if(!cms_media_public_id_is_valid($publicId)||is_link($sourcePath)||!is_file($sourcePath))throw new InvalidArgumentException('شناسه یا فایل رسانه معتبر نیست.');
    $workspace=cms_site_sync_workspace();$realSource=realpath($sourcePath);
    if($realSource===false||!cms_site_sync_path_within($realSource,$workspace['staging']))throw new InvalidArgumentException('فایل موقت رسانه خارج از فضای staging است.');
    $size=(int)filesize($realSource);
    if($size<1||$size>CMS_MEDIA_MAX_VIDEO_BYTES)throw new InvalidArgumentException('حجم رسانه از سقف انتقال بیشتر است.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($realSource);
    if(!is_string($mime)||$mime!==(string)($headers['mime']??''))throw new InvalidArgumentException('نوع MIME فایل رسانه با metadata یکسان نیست.');
    $hash=(string)hash_file('sha256',$realSource);
    if(!preg_match('/\A[a-f0-9]{64}\z/D',(string)($headers['sha256']??''))||!hash_equals((string)$headers['sha256'],$hash))throw new InvalidArgumentException('SHA-256 فایل رسانه معتبر نیست.');
    $extension=match($mime){'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','video/mp4'=>'mp4','video/webm'=>'webm',default=>throw new InvalidArgumentException('نوع رسانه پشتیبانی نمی‌شود.')};
    if(str_starts_with($mime,'image/')){
        if($size>CMS_MEDIA_MAX_BYTES)throw new InvalidArgumentException('حجم تصویر بیش از ۱۰ مگابایت است.');
        $image=@getimagesize($realSource);
        if(!is_array($image)||($image['mime']??'')!==$mime||$image[0]<1||$image[1]<1||$image[0]>CMS_MEDIA_MAX_DIMENSION
            ||$image[1]>CMS_MEDIA_MAX_DIMENSION||$image[0]*$image[1]>CMS_MEDIA_MAX_PIXELS)throw new InvalidArgumentException('ساختار یا ابعاد تصویر معتبر نیست.');
        $width=(int)$image[0];$height=(int)$image[1];
    }else{
        $handle=@fopen($realSource,'rb');$signature=$handle!==false?fread($handle,12):false;if(is_resource($handle))fclose($handle);
        $validMp4=$mime==='video/mp4'&&is_string($signature)&&strlen($signature)>=8&&substr($signature,4,4)==='ftyp';
        $validWebm=$mime==='video/webm'&&is_string($signature)&&str_starts_with($signature,"\x1A\x45\xDF\xA3");
        if(!$validMp4&&!$validWebm)throw new InvalidArgumentException('امضای محتوای ویدئو معتبر نیست.');
        $width=null;$height=null;
    }
    $name=cms_media_original_name((string)($headers['name']??('media.'.$extension)));
    $alt=cms_media_alt_text_validate((string)($headers['alt']??''));
    $actorId=(int)($apiKey['created_by']??0);if($actorId<1)throw new RuntimeException('کاربر مالک کلید API دیگر معتبر نیست.');
    $dirs=cms_media_storage_directories();$newName='s'.strtolower($publicId).'-'.substr(bin2hex(random_bytes(8)),0,16).'.'.$extension;
    $newPath=$dirs['public_files'].DIRECTORY_SEPARATOR.$newName;$oldPath=null;$created=false;$commitAttempted=false;
    try{
        $pdo->beginTransaction();
        cms_site_sync_api_key_lock($pdo,$apiKey,'media:write');
        if(!function_exists('cms_authorization_lock_permission')||!cms_authorization_lock_permission($pdo,$actorId,'media.manage'))throw new RuntimeException('مجوز مدیریت رسانه برای این کلید لغو شده است.');
        $sql='SELECT id,stored_name,content_sha256,original_name,mime_type,file_size,width,height,alt_text FROM media_items WHERE public_id=:id LIMIT 1';
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')$sql.=' FOR UPDATE';
        $q=$pdo->prepare($sql);$q->execute(['id'=>$publicId]);$old=$q->fetch(PDO::FETCH_ASSOC);
        if(is_array($old)){
            $oldStored=(string)$old['stored_name'];
            if($oldStored===''||basename($oldStored)!==$oldStored||str_contains($oldStored,'..')||str_contains($oldStored,'/')||str_contains($oldStored,'\\'))throw new RuntimeException('مسیر رسانه مقصد معتبر نیست.');
            $oldPath=$dirs['public_files'].DIRECTORY_SEPARATOR.$oldStored;
            if(is_link($oldPath)||!is_file($oldPath)||realpath(dirname($oldPath))!==realpath($dirs['public_files']))throw new RuntimeException('فایل رسانه مقصد امن یا در دسترس نیست.');
            $storedHash=(string)($old['content_sha256']??'');$oldHash=(string)hash_file('sha256',$oldPath);
            if($oldHash===''||($storedHash!==''&&!hash_equals($storedHash,$oldHash)))throw new RuntimeException('SHA-256 فایل رسانه مقصد با رکورد دیتابیس یکسان نیست.');
            $sameFile=hash_equals($oldHash,$hash);
            $metadataSame=(string)$old['original_name']===$name&&(string)$old['mime_type']===$mime
                &&(int)$old['file_size']===$size&&($old['width']===null?$width===null:(int)$old['width']===$width)
                &&($old['height']===null?$height===null:(int)$old['height']===$height)&&(string)$old['alt_text']===$alt;
            if($sameFile&&$metadataSame){$pdo->commit();return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'public_id'=>$publicId,'sha256'=>$hash,'unchanged'=>true];}
            $currentData=cms_site_sync_record_data($pdo,'media',$publicId);
            $currentRevision=is_array($currentData)?cms_site_sync_record_revision('media',$publicId,'active',$currentData):'';
            $expectedRevision=strtolower((string)($headers['expected_revision']??''));
            if($expectedRevision===''||$currentRevision===''||!hash_equals($currentRevision,$expectedRevision))throw new CmsSiteSyncConflictException('فراداده یا فایل رسانه مقصد پس از مقایسه تغییر کرده است؛ دوباره مقایسه کن.');
            $expected=strtolower((string)($headers['expected_sha256']??''));
            if($expected===''||!hash_equals($oldHash,$expected))throw new CmsSiteSyncConflictException('نسخه باینری رسانه مقصد پس از مقایسه تغییر کرده است؛ دوباره مقایسه کن.');
            if($sameFile){
                $pdo->prepare('UPDATE media_items SET original_name=:name,mime_type=:mime,file_size=:size,width=:width,height=:height,alt_text=:alt WHERE id=:id')
                    ->execute(['name'=>$name,'mime'=>$mime,'size'=>$size,'width'=>$width,'height'=>$height,'alt'=>$alt,'id'=>$old['id']]);
                cms_site_sync_record_change($pdo,'media',$publicId,'active',$actorId);$commitAttempted=true;$pdo->commit();
                return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'public_id'=>$publicId,'sha256'=>$hash,'unchanged'=>false,'metadataOnly'=>true];
            }
        }
        $input=@fopen($realSource,'rb');$output=@fopen($newPath,'xb');
        if($input===false||$output===false){if(is_resource($input))fclose($input);if(is_resource($output))fclose($output);throw new RuntimeException('ساخت فایل مقصد رسانه ناموفق بود.');}
        $created=true;$copied=stream_copy_to_stream($input,$output);fflush($output);fclose($input);fclose($output);
        if(!is_int($copied)||$copied!==$size)throw new RuntimeException('کپی کامل فایل رسانه ناموفق بود.');
        if(PHP_OS_FAMILY!=='Windows'&&!@chmod($newPath,0644))throw new RuntimeException('تنظیم مجوز فایل رسانه عمومی ناموفق بود.');
        if(!hash_equals($hash,(string)hash_file('sha256',$newPath)))throw new RuntimeException('صحت فایل رسانه پس از ذخیره تأیید نشد.');
        if(is_array($old)){
            $pdo->prepare('UPDATE media_items SET stored_name=:stored,original_name=:name,mime_type=:mime,file_size=:size,width=:width,height=:height,alt_text=:alt,content_sha256=:hash WHERE id=:id')
                ->execute(['stored'=>$newName,'name'=>$name,'mime'=>$mime,'size'=>$size,'width'=>$width,'height'=>$height,'alt'=>$alt,'hash'=>$hash,'id'=>$old['id']]);
        }else{
            $pdo->prepare('INSERT INTO media_items(public_id,stored_name,original_name,mime_type,file_size,width,height,alt_text,content_sha256,created_by) VALUES(:id,:stored,:name,:mime,:size,:width,:height,:alt,:hash,:actor)')
                ->execute(['id'=>$publicId,'stored'=>$newName,'name'=>$name,'mime'=>$mime,'size'=>$size,'width'=>$width,'height'=>$height,'alt'=>$alt,'hash'=>$hash,'actor'=>$actorId]);
        }
        cms_site_sync_record_change($pdo,'media',$publicId,'active',$actorId);$pdo->commit();
        if(is_string($oldPath)&&is_file($oldPath)&&!is_link($oldPath)){try{@unlink($oldPath);}catch(Throwable $cleanup){error_log('Old sync media cleanup failed: '.$cleanup->getMessage());}}
        return ['apiVersion'=>CMS_SITE_SYNC_API_VERSION,'public_id'=>$publicId,'sha256'=>$hash,'unchanged'=>false];
    }catch(Throwable $exception){
        if($pdo->inTransaction())$pdo->rollBack();
        if($created&&!$commitAttempted&&is_file($newPath)&&!is_link($newPath))@unlink($newPath);
        if($created&&$commitAttempted)error_log('Kaveh site sync media commit needs reconciliation for '.$publicId);
        throw $exception;
    }
}

/** Move a selected media item in either direction after the compare revisions are revalidated. */
function cms_site_sync_media_transfer(PDO $pdo,int $actorId,string $direction,string $publicId,array $source,array $target): array
{
    $sourceData=$source['data']??null;$targetData=$target['data']??null;
    if(!is_array($sourceData)||!is_string($sourceData['sha256']??null))throw new RuntimeException('فراداده فایل منبع معتبر نیست.');
    $expected=is_array($targetData)?(string)($targetData['sha256']??''):'';$expected=$expected!==''?$expected:null;
    $expectedRevision=is_array($target)?(string)$target['revision']:null;
    if($direction==='send'){
        $media=cms_site_sync_local_media_read($pdo,$publicId);
        if(!hash_equals((string)$sourceData['sha256'],(string)$media['metadata']['sha256']))throw new RuntimeException('رسانه لوکال پس از مقایسه تغییر کرده است؛ دوباره بررسی کن.');
        return cms_site_sync_http_media_request('PUT',$publicId,$media['path'],$media['metadata'],$expected,$expectedRevision);
    }
    $path=cms_site_sync_http_media_request('GET',$publicId);
    try{
        if(!is_string($path)||!is_file($path)||filesize($path)!==(int)($sourceData['file_size']??-1)
            ||!hash_equals((string)$sourceData['sha256'],(string)hash_file('sha256',$path)))throw new RuntimeException('فایل رسانه دریافتی با نسخه بررسی‌شده یکسان نیست.');
        $localKey=cms_site_sync_local_api_key($pdo,$actorId);
        $headers=['sha256'=>$sourceData['sha256'],'mime'=>$sourceData['mime_type'],'name'=>$sourceData['original_name'],
            'alt'=>$sourceData['alt_text']??''];
        if($expected!==null)$headers['expected_sha256']=$expected;
        if($expectedRevision!==null)$headers['expected_revision']=$expectedRevision;
        return cms_site_sync_media_upload_file($pdo,$localKey,$publicId,$path,$headers);
    }finally{if(is_string($path)&&is_file($path)&&!is_link($path))@unlink($path);}
}
