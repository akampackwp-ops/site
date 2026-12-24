<?php
declare(strict_types=1);

require_once __DIR__ . '/social.php';

function cms_social_ip_in_cidr(string $ip,string $network,int $prefix):bool {
    $address=@inet_pton($ip);$base=@inet_pton($network);
    if($address===false||$base===false||strlen($address)!==strlen($base)||$prefix<0||$prefix>strlen($address)*8)return false;
    $bytes=intdiv($prefix,8);$bits=$prefix%8;
    if($bytes>0&&substr($address,0,$bytes)!==substr($base,0,$bytes))return false;
    if($bits===0)return true;
    $mask=(0xff<<(8-$bits))&0xff;
    return(ord($address[$bytes])&$mask)===(ord($base[$bytes])&$mask);
}
function cms_social_safe_ip(string $ip): bool {
    $packed=@inet_pton($ip);
    if($packed===false)return false;
    if(strlen($packed)===4){
        // Exclude non-global IPv4 special-purpose space, including shared CGNAT.
        foreach([['0.0.0.0',8],['10.0.0.0',8],['100.64.0.0',10],['127.0.0.0',8],['169.254.0.0',16],['172.16.0.0',12],['192.0.0.0',24],['192.0.2.0',24],['192.88.99.0',24],['192.168.0.0',16],['198.18.0.0',15],['198.51.100.0',24],['203.0.113.0',24],['224.0.0.0',4],['240.0.0.0',4]]as[$network,$prefix])if(cms_social_ip_in_cidr($ip,$network,$prefix))return false;
    }
    if(strlen($packed)===16){
        if(substr($packed,0,12)===str_repeat("\0",10)."\xff\xff")return false;
        // Only ordinary global-unicast IPv6 is accepted. This excludes ULA,
        // link-local, multicast, unspecified, and IPv4-compatible space.
        if((ord($packed[0])&0xe0)!==0x20)return false;
        $hex=bin2hex($packed);
        // Reject documentation, 6to4, Teredo, and NAT64 translation prefixes:
        // they can encode or route to non-public IPv4 destinations.
        if(str_starts_with($hex,'20010db8')||str_starts_with($hex,'200100')||str_starts_with($hex,'200101')||str_starts_with($hex,'2002')||str_starts_with($hex,'0064ff9b0000000000000000')||str_starts_with($hex,'0064ff9b0001'))return false;
    }
    $flags=(strlen($packed)===16?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE;
    return filter_var($ip,FILTER_VALIDATE_IP,$flags)!==false;
}
function cms_social_build_resolve_entries(string $host,array $records):array {
    if(preg_match('~\A(?=.{1,253}\z)(?=.*\\.)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*\z~iD',$host)!==1||count($records)>64)throw new RuntimeException('پاسخ DNS دامنه سرویس معتبر یا در محدوده مجاز نیست.');
    $resolve=[];
    foreach($records as $record){
        if(!is_array($record)||!is_string($record['type']??null))throw new RuntimeException('ساختار رکورد DNS معتبر نیست.');
        $type=strtoupper($record['type']);
        if($type==='CNAME'){
            $target=$record['target']??null;
            if(!is_string($target)||$target===''||strlen($target)>254)throw new RuntimeException('رکورد CNAME ناقص است.');
            $target=strtolower($target);if(str_ends_with($target,'.'))$target=substr($target,0,-1);
            if(preg_match('~\A(?=.{1,253}\z)(?=.*\\.)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*\z~D',$target)!==1)throw new RuntimeException('مقصد رکورد CNAME معتبر نیست.');
            continue;
        }
        if($type==='A'){$ip=$record['ip']??null;$validFamily=is_string($ip)&&filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)!==false;}
        elseif($type==='AAAA'){$ip=$record['ipv6']??null;$validFamily=is_string($ip)&&filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)!==false;}
        else throw new RuntimeException('نوع رکورد DNS پشتیبانی نمی‌شود.');
        if(!$validFamily||!cms_social_safe_ip($ip))throw new RuntimeException('رکورد DNS دارای IP نامعتبر یا غیرعمومی است.');
        $resolve[]=$host.':443:'.($type==='AAAA'?'['.$ip.']':$ip);
    }
    $resolve=array_values(array_unique($resolve));
    if($resolve===[])throw new RuntimeException('IP عمومی سرویس قابل تأیید نیست.');
    if(count($resolve)>32)throw new RuntimeException('تعداد نشانی‌های IP دامنه سرویس بیش از حد مجاز است.');
    return$resolve;
}
function cms_social_resolve_url(string $url): array {
    if(strlen($url)>2048||preg_match('/[\\x00-\\x20\\x7f\\\\\\\\]/',$url)===1)throw new RuntimeException('طول یا نویسه‌های آدرس سرویس انتشار معتبر نیست.');
    $parts=parse_url($url);
    if(!is_array($parts)||strtolower((string)($parts['scheme']??''))!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||isset($parts['fragment'])||(int)($parts['port']??443)!==443)throw new RuntimeException('آدرس سرویس انتشار معتبر نیست.');
    $host=strtolower((string)$parts['host']);
    if(str_starts_with($host,'[')&&str_ends_with($host,']'))$host=substr($host,1,-1);
    if($host!==rtrim($host,'.')||$host===''||$host==='localhost'||str_ends_with($host,'.local')||str_ends_with($host,'.localhost'))throw new RuntimeException('دامنه سرویس انتشار مجاز نیست.');
    if(filter_var($host,FILTER_VALIDATE_IP)){if(!cms_social_safe_ip($host))throw new RuntimeException('IP مقصد خصوصی یا رزروشده است.');return[];}
    if(preg_match('/\A(?:0x[0-9a-f]+|[0-9]+)(?:\\.(?:0x[0-9a-f]+|[0-9]+))*\z/iD',$host)===1)throw new RuntimeException('نمایش عددی مبهم میزبان مجاز نیست.');
    if(preg_match('~\A(?=.{1,253}\z)(?=.*\\.)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*\z~D',$host)!==1)throw new RuntimeException('نام دامنه سرویس انتشار معتبر نیست.');
    $records=@dns_get_record($host,DNS_A|DNS_AAAA);if(!is_array($records))throw new RuntimeException('پاسخ DNS دامنه سرویس قابل خواندن نیست.');return cms_social_build_resolve_entries($host,$records);
}
function cms_social_http(string $url,array $options=[],int $timeout=60,int $maxBytes=16777216):array {
    if(!function_exists('curl_init'))throw new RuntimeException('افزونه cURL در PHP فعال نیست.');
    $allowedOptions=[CURLOPT_POST,CURLOPT_HTTPHEADER,CURLOPT_POSTFIELDS];
    foreach($options as $option=>$value){
        if(!is_int($option)||!in_array($option,$allowedOptions,true))throw new InvalidArgumentException('گزینه انتقال شبکه اجتماعی مجاز نیست.');
        if($option===CURLOPT_POST&&!is_bool($value))throw new InvalidArgumentException('روش ارسال شبکه اجتماعی معتبر نیست.');
        if($option===CURLOPT_HTTPHEADER&&!is_array($value))throw new InvalidArgumentException('هدرهای درخواست شبکه اجتماعی معتبر نیستند.');
        if($option===CURLOPT_POSTFIELDS&&!is_array($value)&&!is_string($value))throw new InvalidArgumentException('بدنه درخواست شبکه اجتماعی معتبر نیست.');
    }
    $headers=$options[CURLOPT_HTTPHEADER]??[];
    if(!array_is_list($headers)||count($headers)>100)throw new InvalidArgumentException('فهرست هدرهای درخواست شبکه اجتماعی معتبر نیست.');
    foreach($headers as $header){
        if(!is_string($header)||$header===''||strlen($header)>8192||str_contains($header,"\r")||str_contains($header,"\n"))throw new InvalidArgumentException('هدر درخواست شبکه اجتماعی دارای مقدار نامعتبر است.');
        $separator=strpos($header,':');
        if($separator===false||$separator===0||preg_match('/\A[A-Za-z0-9!#$%&\\x27*+.^_`|~-]+\z/D',substr($header,0,$separator))!==1||preg_match('/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/',$header)===1)throw new InvalidArgumentException('ساختار هدر درخواست شبکه اجتماعی معتبر نیست.');
    }
    if($maxBytes<1||$maxBytes>16777216)throw new InvalidArgumentException('محدودیت اندازه پاسخ شبکه اجتماعی معتبر نیست.');
    $resolve=cms_social_resolve_url($url);$raw='';$received=0;$tooLarge=false;$ch=curl_init($url);
    if($ch===false)throw new RuntimeException('ساخت درخواست امن شبکه اجتماعی ناموفق بود.');
    $safe=[CURLOPT_URL=>$url,CURLOPT_RESOLVE=>$resolve,CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>max(5,min($timeout,90)),CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',CURLOPT_NOPROXY=>'*',CURLOPT_MAXFILESIZE=>$maxBytes,CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$raw,&$received,&$tooLarge,$maxBytes):int{$len=strlen($chunk);if($received+$len>$maxBytes){$tooLarge=true;return 0;}$raw.=$chunk;$received+=$len;return$len;}];
    try{
        if(!curl_setopt_array($ch,array_replace($options,$safe)))throw new RuntimeException('اعمال تنظیمات امنیتی درخواست شبکه اجتماعی ناموفق بود.');
        $ok=curl_exec($ch);$error=curl_error($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    }finally{curl_close($ch);}
    if($tooLarge)$error='حجم پاسخ سرویس بیش از حد مجاز است.';elseif($ok!==true&&$error==='')$error='ارتباط با سرویس انتشار ناموفق بود.';
    return['raw'=>$raw,'status'=>$status,'error'=>$error];
}
class CmsSocialDeliveryUncertainException extends RuntimeException {}

function cms_social_validate_idempotency_key(string $key):void {
    if($key!==''&&(strlen($key)>191||preg_match('/\A[A-Za-z0-9._:-]+\z/D',$key)!==1))throw new InvalidArgumentException('کلید یکتاسازی درخواست معتبر نیست.');
}

function cms_social_decode(array $response):array {
    $data=json_decode((string)$response['raw'],true);
    if($response['error']!==''||$response['status']<200||$response['status']>=300||!is_array($data)||$data===[]){
        $message=$response['error']!==''?$response['error']:'پاسخ سرویس انتشار معتبر نیست (HTTP '.$response['status'].').';
        // A timeout/no HTTP response, server-side error, or malformed success
        // response can happen after the provider accepted a post. Never offer
        // an ordinary retry for these ambiguous outcomes.
        if((string)$response['error']!==''||(int)$response['status']===0||(int)$response['status']>=500||((int)$response['status']>=200&&(int)$response['status']<300&&(!is_array($data)||$data===[]))){
            throw new CmsSocialDeliveryUncertainException($message);
        }
        throw new RuntimeException($message);
    }
    return$data;
}
function cms_social_caption(array $social,string $platform,string $articleUrl='',string $socialTitle=''):string {
    $entry=$social[$platform]??null;
    if(!is_array($entry)&&!is_string($entry))$entry=$social['telegram']??$social['default']??'';
    if(is_string($entry))$main=trim($entry);
    elseif(is_array($entry))$main=trim((string)($entry['caption']??$entry['text']??$entry['content']??''));
    else $main='';
    $socialTitle=trim($socialTitle);
    if($socialTitle!==''&&$articleUrl!==''){
        if($platform==='instagram'){
            $parts=[$socialTitle];
            if($main!==''&&$main!==$socialTitle)$parts[]=$main;
            $rawTags=is_array($entry)?($entry['hashtags']??[]):[];
            $tags=[];
            if(is_array($rawTags))foreach($rawTags as$tag){
                if(!is_string($tag))continue;
                $tag=preg_replace('/\s+/u','',trim($tag))??'';
                $tag=str_replace('-','_',$tag);
                if($tag==='')continue;
                if(!str_starts_with($tag,'#'))$tag='#'.$tag;
                if(preg_match('/\A#[\p{L}\p{N}_]+\z/uD',$tag)===1)$tags[]=$tag;
            }
            $tags=array_values(array_unique($tags));
            if(count($tags)<4)throw new RuntimeException('برای انتشار اینستاگرام دقیقاً چهار هشتگ مرتبط لازم است؛ سفارش را اصلاح یا دوباره تولید کنید.');
            $parts[]=implode(' ',array_slice($tags,0,4));
            $caption=implode("\n\n",$parts);
        }else{
            $caption=$socialTitle."\n\nمشاهده کامل در: ".$articleUrl;
        }
    }elseif(is_array($entry)){
        $parts=[];if($main!=='')$parts[]=$main;
        $cta=trim((string)($entry['cta']??''));if($cta!==''&&stripos($main,$cta)===false)$parts[]=$cta;
        $hashtags=$entry['hashtags']??[];if(is_array($hashtags)){$tags=[];foreach($hashtags as$tag)if(is_string($tag)&&trim($tag)!=='')$tags[]=trim($tag);if($tags)$parts[]=implode(' ',array_unique($tags));}
        $caption=trim(implode("\n\n",$parts));
    }else $caption=$main;
    if($caption===''||preg_match('//u',$caption)!==1)throw new RuntimeException('کپشن شبکه '.$platform.' خالی یا نامعتبر است.');
    $max=$platform==='instagram'?2200:1024;
    $length=function_exists('mb_strlen')?mb_strlen($caption,'UTF-8'):strlen($caption);
    if($length>$max)throw new RuntimeException('طول کپشن برای '.$platform.' از حد مجاز بیشتر است.');
    return$caption;
}
function cms_social_api_json(string $url,array $headers,array $payload,string $idempotencyKey=''):array {
    foreach($headers as $header){if(!is_string($header)||str_contains($header,"\r")||str_contains($header,"\n"))throw new InvalidArgumentException('هدر درخواست شبکه اجتماعی معتبر نیست.');}
    if($idempotencyKey!==''&&(strlen($idempotencyKey)>200||preg_match('/\A[A-Za-z0-9._:-]+\z/D',$idempotencyKey)!==1))throw new InvalidArgumentException('کلید یکتاسازی درخواست معتبر نیست.');
    $headers[]='Content-Type: application/json';$headers[]='Accept: application/json';if($idempotencyKey!=='')$headers[]='Idempotency-Key: '.$idempotencyKey;
    $response=cms_social_http($url,[CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_POSTFIELDS=>json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)],60);
    return cms_social_decode($response);
}
function cms_social_api_ok(array $data,string $platform):bool {
    if($platform==='rubika')return strtoupper((string)($data['status']??''))==='OK';
    return ($data['ok']??null)===true;
}
function cms_social_temp_instagram_image(string $imagePath):string {
    if(!function_exists('imagecreatefromstring')||!function_exists('imagecreatetruecolor')||!function_exists('imagejpeg'))throw new RuntimeException('برای آماده‌سازی تصویر اینستاگرام، افزونه GD در PHP فعال باشد.');
    if(is_link($imagePath)||!is_file($imagePath)||!is_readable($imagePath))throw new RuntimeException('مسیر تصویر اینستاگرام معتبر نیست.');
    $sourceHandle=@fopen($imagePath,'rb');if(!$sourceHandle)throw new RuntimeException('فایل تصویر شبکه اجتماعی قابل خواندن نیست.');
    try{
        $sourceStat=@fstat($sourceHandle);$sourcePathStat=@lstat($imagePath);
        if(!is_array($sourceStat)||!is_array($sourcePathStat)||(($sourceStat['mode']??0)&0170000)!==0100000||(($sourcePathStat['mode']??0)&0170000)!==0100000||($sourceStat['dev']??null)!==($sourcePathStat['dev']??null)||($sourceStat['ino']??null)!==($sourcePathStat['ino']??null)||!is_int($sourceStat['size']??null)||$sourceStat['size']<100||$sourceStat['size']>20971520)throw new RuntimeException('اندازه یا هویت فایل تصویر اینستاگرام معتبر نیست.');
        $bytes=@stream_get_contents($sourceHandle,20971521);$sourceAfter=@fstat($sourceHandle);$pathAfter=@lstat($imagePath);
        if(!is_string($bytes)||strlen($bytes)>20971520||!is_array($sourceAfter)||!is_array($pathAfter)||($sourceAfter['dev']??null)!==($sourceStat['dev']??null)||($sourceAfter['ino']??null)!==($sourceStat['ino']??null)||($pathAfter['dev']??null)!==($sourceStat['dev']??null)||($pathAfter['ino']??null)!==($sourceStat['ino']??null)||($sourceAfter['size']??null)!==($sourceStat['size']??null)||strlen($bytes)!==$sourceStat['size'])throw new RuntimeException('فایل تصویر اینستاگرام هنگام خواندن تغییر کرده یا از حد مجاز بزرگ‌تر است.');
    }finally{fclose($sourceHandle);}
    $info=@getimagesizefromstring($bytes);if(!is_array($info)||empty($info[0])||empty($info[1])||($info[0]*$info[1])>12000000)throw new RuntimeException('ابعاد تصویر اینستاگرام معتبر نیست.');
    $source=null;$crop=null;$dest=null;
    try{
        $source=@imagecreatefromstring($bytes);
        if(!($source instanceof GdImage))throw new RuntimeException('خواندن تصویر اینستاگرام ناموفق بود.');
        $sw=imagesx($source);$sh=imagesy($source);
        if($sw<1||$sh<1)throw new RuntimeException('ابعاد تصویر اینستاگرام معتبر نیست.');
        $ratio=4/5;$sourceRatio=$sw/$sh;
        if($sourceRatio>$ratio){$cropW=(int)round($sh*$ratio);$cropH=$sh;$cropX=(int)(($sw-$cropW)/2);$cropY=0;}
        else{$cropW=$sw;$cropH=(int)round($sw/$ratio);$cropX=0;$cropY=(int)(($sh-$cropH)/2);}
        if($cropW<1||$cropH<1||$cropX<0||$cropY<0||$cropX+$cropW>$sw||$cropY+$cropH>$sh)throw new RuntimeException('ابعاد برش تصویر اینستاگرام معتبر نیست.');
        $crop=@imagecrop($source,['x'=>$cropX,'y'=>$cropY,'width'=>$cropW,'height'=>$cropH]);
        if(!($crop instanceof GdImage))throw new RuntimeException('برش تصویر اینستاگرام ناموفق بود.');
        imagedestroy($source);$source=null;
        $dest=@imagecreatetruecolor(1080,1350);
        if(!($dest instanceof GdImage))throw new RuntimeException('حافظه کافی برای آماده‌سازی تصویر اینستاگرام وجود ندارد.');
        $white=@imagecolorallocate($dest,255,255,255);
        if($white===false||!@imagefill($dest,0,0,$white))throw new RuntimeException('آماده‌سازی پس‌زمینه تصویر اینستاگرام ناموفق بود.');
        if(!@imagecopyresampled($dest,$crop,0,0,0,0,1080,1350,imagesx($crop),imagesy($crop)))throw new RuntimeException('تغییر اندازه تصویر اینستاگرام ناموفق بود.');
        imagedestroy($crop);$crop=null;
    }catch(Throwable $error){
        foreach([$source,$crop,$dest]as$gdImage)if($gdImage instanceof GdImage)imagedestroy($gdImage);
        throw$error;
    }
    $temp=tempnam(sys_get_temp_dir(),'cs-ig-');if($temp===false){imagedestroy($dest);throw new RuntimeException('فایل موقت تصویر ساخته نشد.');}
    $tempCreated=@lstat($temp);
    if(!is_array($tempCreated)||(($tempCreated['mode']??0)&0170000)!==0100000){imagedestroy($dest);throw new RuntimeException('هویت فایل موقت تصویر معتبر نیست.');}
    $tempHandle=@fopen($temp,'r+b');
    if(!$tempHandle){
        imagedestroy($dest);$current=@lstat($temp);
        if(is_array($current)&&($current['dev']??null)===($tempCreated['dev']??null)&&($current['ino']??null)===($tempCreated['ino']??null))@unlink($temp);
        throw new RuntimeException('فایل موقت تصویر قابل ایمن‌سازی نیست.');
    }
    try{
        $created=@fstat($tempHandle);$createdPath=@lstat($temp);
        if(!is_array($created)||!is_array($createdPath)||(($created['mode']??0)&0170000)!==0100000||($created['dev']??null)!==($createdPath['dev']??null)||($created['ino']??null)!==($createdPath['ino']??null)||(PHP_OS_FAMILY!=='Windows'&&!@chmod($temp,0600)))throw new RuntimeException('هویت فایل موقت تصویر قابل تأیید نیست.');
        clearstatcache(true,$temp);$secured=@fstat($tempHandle);$securedPath=@lstat($temp);
        if(!is_array($secured)||!is_array($securedPath)||($secured['dev']??null)!==($created['dev']??null)||($secured['ino']??null)!==($created['ino']??null)||($securedPath['dev']??null)!==($created['dev']??null)||($securedPath['ino']??null)!==($created['ino']??null)||(PHP_OS_FAMILY!=='Windows'&&((($secured['mode']??0)&0777)!==0600||(($securedPath['mode']??0)&0777)!==0600)))throw new RuntimeException('مجوز فایل موقت تصویر قابل تأیید نیست.');
        $beforeWrite=@lstat($temp);
        if(!is_array($beforeWrite)||($beforeWrite['dev']??null)!==($created['dev']??null)||($beforeWrite['ino']??null)!==($created['ino']??null))throw new RuntimeException('فایل موقت تصویر پیش از ذخیره جایگزین شده است.');
        $bufferLevel=ob_get_level();
        if(!ob_start())throw new RuntimeException('بافر موقت JPEG ایجاد نشد.');
        try{$encoded=@imagejpeg($dest,null,90);$jpeg=ob_get_contents();}
        finally{while(ob_get_level()>$bufferLevel)@ob_end_clean();}
        imagedestroy($dest);$dest=null;
        if(!$encoded||!is_string($jpeg)||strlen($jpeg)<1000||strlen($jpeg)>4194304||!ftruncate($tempHandle,0)||fseek($tempHandle,0)!==0)throw new RuntimeException('تولید JPEG موقت ناموفق یا خارج از اندازه مجاز است.');
        $written=0;$jpegLength=strlen($jpeg);
        while($written<$jpegLength){$count=fwrite($tempHandle,substr($jpeg,$written));if(!is_int($count)||$count<1)throw new RuntimeException('نوشتن JPEG موقت کامل نشد.');$written+=$count;}
        unset($jpeg);
        if(!fflush($tempHandle))throw new RuntimeException('ثبت JPEG موقت ناموفق بود.');
    }catch(Throwable $error){
        if(isset($dest)&&$dest instanceof GdImage)imagedestroy($dest);
        if(is_resource($tempHandle))fclose($tempHandle);
        $current=@lstat($temp);if(is_array($current)&&is_array($created??null)&&($current['dev']??null)===($created['dev']??null)&&($current['ino']??null)===($created['ino']??null))@unlink($temp);
        throw$error;
    }
    $after=@fstat($tempHandle);$afterPath=@lstat($temp);$size=is_array($after)?($after['size']??false):false;
    $valid=($encoded??false)&&is_array($after)&&is_array($afterPath)&&($after['dev']??null)===($created['dev']??null)&&($after['ino']??null)===($created['ino']??null)&&($afterPath['dev']??null)===($created['dev']??null)&&($afterPath['ino']??null)===($created['ino']??null)&&(PHP_OS_FAMILY==='Windows'||((($after['mode']??0)&0777)===0600&&(($afterPath['mode']??0)&0777)===0600))&&is_int($size)&&$size>=1000&&$size<=4194304;
    fclose($tempHandle);
    if(!$valid){$current=@lstat($temp);if(is_array($current)&&($current['dev']??null)===($created['dev']??null)&&($current['ino']??null)===($created['ino']??null))@unlink($temp);throw new RuntimeException('تصویر نهایی اینستاگرام معتبر یا امن نیست.');}
    return$temp;
}
function cms_social_find_instagram_url($value):string {
    if(!is_array($value))return'';
    foreach(['platform_post_url','instagram_url','instagram_permalink','permalink','post_url','post_permalink','published_url','share_url','url','link']as$key){$v=$value[$key]??null;if(is_string($v)&&filter_var($v,FILTER_VALIDATE_URL)&&strtolower((string)parse_url($v,PHP_URL_SCHEME))==='https'&&in_array(strtolower((string)parse_url($v,PHP_URL_HOST)),['instagram.com','www.instagram.com','m.instagram.com'],true)&&preg_match('~^/(p|reel|tv)/[^/?#]+/?$~',(string)parse_url($v,PHP_URL_PATH))===1)return$v;}
    foreach($value as$child){$found=cms_social_find_instagram_url($child);if($found!=='')return$found;}return'';
}
function cms_social_chirpie_media_id(array $response):string {
    $data=$response['data']??null;
    $media=is_array($data)?($data['data']??$data):null;
    if(!is_array($media))throw new RuntimeException('ساختار پاسخ بارگذاری رسانه Chirpie معتبر نیست.');
    $id=$media['id']??null;
    if((!is_string($id)&&!is_int($id))||trim((string)$id)===''||strlen((string)$id)>255||preg_match('/[\\x00-\\x20\\x7F]/',(string)$id)===1){
        throw new RuntimeException('Chirpie شناسه رسانه معتبر برنگرداند.');
    }
    return(string)$id;
}

function cms_social_chirpie_post_result(array $response):array {
    $data=$response['data']??null;
    $postId=is_array($data)?($data['id']??null):null;
    if(!is_array($data)||!is_string($postId)||trim($postId)===''||strlen($postId)>255||preg_match('/[\\x00-\\x20\\x7F]/',$postId)===1||!is_string($data['status']??null)){
        throw new CmsSocialDeliveryUncertainException('پاسخ Chirpie شناسه و وضعیت معتبر پست را ندارد؛ نتیجه انتشار باید دستی بررسی شود.');
    }
    $status=$data['status'];
    if($status==='failed')throw new RuntimeException((string)($data['error_message']??'Chirpie انتشار پست را ناموفق اعلام کرد.'));
    if(!in_array($status,['published','processing'],true)){
        throw new CmsSocialDeliveryUncertainException('وضعیت بازگشتی Chirpie برای انتشار قابل تشخیص نیست؛ نتیجه باید دستی بررسی شود.');
    }
    return$data;
}

function cms_social_send_instagram(string $apiKey,string $accountId,string $imagePath,string $caption,string $altText='',string $idempotencyKey=''):array {
    cms_social_validate_idempotency_key($idempotencyKey);
    $temp=cms_social_temp_instagram_image($imagePath);
    $tempIdentity=null;
    try{
        $tempIdentity=@lstat($temp);
        if(!is_array($tempIdentity)||(($tempIdentity['mode']??0)&0170000)!==0100000||(PHP_OS_FAMILY!=='Windows'&&(($tempIdentity['mode']??0)&0777)!==0600))throw new RuntimeException('هویت یا مجوز فایل موقت اینستاگرام معتبر نیست.');
        $upload=cms_social_http('https://chirpie.ai/api/v1/media',[CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>array_values(array_filter(['Authorization: Bearer '.$apiKey,'Accept: application/json',$idempotencyKey!==''?'Idempotency-Key: cs-media-'.$idempotencyKey:''])),CURLOPT_POSTFIELDS=>['file'=>new CURLFile($temp,'image/jpeg','content-studio.jpg')]],90,10485760);
        $uploaded=cms_social_decode($upload);
        $mediaId=cms_social_chirpie_media_id($uploaded);
        $mediaPayload=trim($altText)!==''?['media'=>[['id'=>$mediaId,'alt'=>function_exists('mb_substr')?mb_substr($altText,0,1000,'UTF-8'):substr($altText,0,1000)]]]:['media_ids'=>[$mediaId]];
        $posted=cms_social_api_json('https://chirpie.ai/api/v1/posts',['Authorization: Bearer '.$apiKey,'Accept: application/json'],['account_id'=>$accountId,'text'=>$caption]+$mediaPayload+['draft'=>false],$idempotencyKey!==''?'cs-post-'.$idempotencyKey:'');
        $postData=cms_social_chirpie_post_result($posted);
        $url=cms_social_find_instagram_url(is_array($postData)?$postData:[]);
        if($url===''){$shortcode=is_array($postData)?(string)($postData['shortcode']??$postData['short_code']??''):'';if(preg_match('/\A[A-Za-z0-9_-]{5,30}\z/D',$shortcode))$url='https://www.instagram.com/p/'.rawurlencode($shortcode).'/';}
        return['ok'=>true,'message'=>'درخواست انتشار به Chirpie ارسال شد.','url'=>$url,'provider_id'=>(string)($postData['id']??''),'provider_status'=>(string)($postData['status']??'accepted')];
    }finally{
        $current=@lstat($temp);
        if(is_array($tempIdentity)&&is_array($current)&&($current['dev']??null)===($tempIdentity['dev']??null)&&($current['ino']??null)===($tempIdentity['ino']??null)&&(($current['mode']??0)&0170000)===0100000)@unlink($temp);
    }
}
function cms_social_prepare_upload_image(string $imagePath):array {
    if(is_link($imagePath)||!is_file($imagePath)||!is_readable($imagePath))throw new RuntimeException('فایل تصویر شبکه اجتماعی معتبر نیست.');
    $source=@fopen($imagePath,'rb');
    if(!$source)throw new RuntimeException('فایل تصویر شبکه اجتماعی قابل خواندن نیست.');
    try{
        $before=@fstat($source);$pathBefore=@lstat($imagePath);
        if(!is_array($before)||!is_array($pathBefore)||(($before['mode']??0)&0170000)!==0100000||(($pathBefore['mode']??0)&0170000)!==0100000||($before['dev']??null)!==($pathBefore['dev']??null)||($before['ino']??null)!==($pathBefore['ino']??null)||!is_int($before['size']??null)||$before['size']<100||$before['size']>20971520)throw new RuntimeException('اندازه یا هویت فایل تصویر شبکه اجتماعی معتبر نیست.');
        $bytes=@stream_get_contents($source,20971521);$after=@fstat($source);$pathAfter=@lstat($imagePath);
        if(!is_string($bytes)||strlen($bytes)!==$before['size']||strlen($bytes)>20971520||!is_array($after)||!is_array($pathAfter)||($after['dev']??null)!==($before['dev']??null)||($after['ino']??null)!==($before['ino']??null)||($pathAfter['dev']??null)!==($before['dev']??null)||($pathAfter['ino']??null)!==($before['ino']??null)||($after['size']??null)!==($before['size']??null))throw new RuntimeException('فایل تصویر شبکه اجتماعی هنگام خواندن تغییر کرده است.');
    }finally{fclose($source);}
    $mime=(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    $extensions=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
    if(!is_string($mime)||!isset($extensions[$mime]))throw new RuntimeException('فرمت واقعی تصویر شبکه اجتماعی پشتیبانی نمی‌شود.');
    $dimensions=@getimagesizefromstring($bytes);
    if(!is_array($dimensions)||($dimensions['mime']??null)!==$mime||!is_int($dimensions[0]??null)||!is_int($dimensions[1]??null)||$dimensions[0]<1||$dimensions[1]<1||$dimensions[0]*$dimensions[1]>12000000)throw new RuntimeException('محتوا یا ابعاد تصویر شبکه اجتماعی معتبر نیست.');
    $temp=tempnam(sys_get_temp_dir(),'cs-social-');
    if(!is_string($temp))throw new RuntimeException('فایل موقت تصویر شبکه اجتماعی ساخته نشد.');
    $created=@lstat($temp);
    if(!is_array($created)||(($created['mode']??0)&0170000)!==0100000){throw new RuntimeException('هویت فایل موقت تصویر شبکه اجتماعی معتبر نیست.');}
    $handle=@fopen($temp,'r+b');
    if(!$handle){
        $current=@lstat($temp);
        if(is_array($current)&&($current['dev']??null)===($created['dev']??null)&&($current['ino']??null)===($created['ino']??null))@unlink($temp);
        throw new RuntimeException('فایل موقت تصویر شبکه اجتماعی قابل ایمن‌سازی نیست.');
    }
    try{
        $opened=@fstat($handle);$openedPath=@lstat($temp);
        if(!is_array($opened)||!is_array($openedPath)||($opened['dev']??null)!==($created['dev']??null)||($opened['ino']??null)!==($created['ino']??null)||($openedPath['dev']??null)!==($created['dev']??null)||($openedPath['ino']??null)!==($created['ino']??null)||(PHP_OS_FAMILY!=='Windows'&&!@chmod($temp,0600)))throw new RuntimeException('هویت فایل موقت تصویر شبکه اجتماعی قابل تأیید نیست.');
        clearstatcache(true,$temp);$secured=@fstat($handle);$securedPath=@lstat($temp);
        if(!is_array($secured)||!is_array($securedPath)||($secured['dev']??null)!==($created['dev']??null)||($secured['ino']??null)!==($created['ino']??null)||($securedPath['dev']??null)!==($created['dev']??null)||($securedPath['ino']??null)!==($created['ino']??null)||(PHP_OS_FAMILY!=='Windows'&&((($secured['mode']??0)&0777)!==0600||(($securedPath['mode']??0)&0777)!==0600)))throw new RuntimeException('مجوز فایل موقت تصویر شبکه اجتماعی قابل تأیید نیست.');
        $written=0;$length=strlen($bytes);
        while($written<$length){$count=@fwrite($handle,substr($bytes,$written));if(!is_int($count)||$count<1)throw new RuntimeException('نوشتن تصویر موقت شبکه اجتماعی کامل نشد.');$written+=$count;}
        if(!@fflush($handle))throw new RuntimeException('ثبت تصویر موقت شبکه اجتماعی ناموفق بود.');
        $final=@fstat($handle);$finalPath=@lstat($temp);
        if(!is_array($final)||!is_array($finalPath)||($final['dev']??null)!==($created['dev']??null)||($final['ino']??null)!==($created['ino']??null)||($finalPath['dev']??null)!==($created['dev']??null)||($finalPath['ino']??null)!==($created['ino']??null)||($final['size']??null)!==$length||(PHP_OS_FAMILY!=='Windows'&&((($final['mode']??0)&0777)!==0600||(($finalPath['mode']??0)&0777)!==0600)))throw new RuntimeException('فایل موقت تصویر شبکه اجتماعی پس از نوشتن معتبر نیست.');
    }catch(Throwable $error){
        fclose($handle);$current=@lstat($temp);
        if(is_array($current)&&($current['dev']??null)===($created['dev']??null)&&($current['ino']??null)===($created['ino']??null))@unlink($temp);
        throw$error;
    }
    fclose($handle);
    return['path'=>$temp,'mime'=>$mime,'extension'=>$extensions[$mime],'identity'=>['dev'=>$created['dev']??null,'ino'=>$created['ino']??null]];
}
function cms_social_send_platform(string $platform,array $connection,string $imagePath,string $caption,string $altText='',string $idempotencyKey=''):array {
    cms_social_validate_idempotency_key($idempotencyKey);
    $secret=is_array($connection['secret']??null)?cms_social_decrypt($connection['secret']):'';
    $target=trim((string)($connection['target']??''));
    if(empty($connection['enabled'])||$secret===''||$target==='')throw new RuntimeException('اتصال این شبکه فعال یا کامل نیست.');
    if($platform==='instagram')return cms_social_send_instagram($secret,$target,$imagePath,$caption,$altText,$idempotencyKey);
    if(!in_array($platform,['telegram','bale','eitaa','rubika'],true))throw new InvalidArgumentException('شبکه اجتماعی پشتیبانی نمی‌شود.');
    $prepared=cms_social_prepare_upload_image($imagePath);$preparedPath=$prepared['path'];$preparedIdentity=$prepared['identity'];
    try{
        $file=new CURLFile($preparedPath,$prepared['mime'],'article.'.$prepared['extension']);
    if($platform==='telegram'||$platform==='bale'){
        $base=$platform==='telegram'?'https://api.telegram.org/bot':'https://tapi.bale.ai/bot';
        $response=cms_social_http($base.rawurlencode($secret).'/sendPhoto',[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>['chat_id'=>$target,'caption'=>$caption,'photo'=>$file]],60);
        $data=cms_social_decode($response);
        if(!cms_social_api_ok($data,$platform))throw new RuntimeException((string)($data['description']??$data['message']??'ارسال تصویر ناموفق بود.'));
        $messageId=$data['result']['message_id']??null;
        if((!is_string($messageId)&&!is_int($messageId))||trim((string)$messageId)===''||strlen((string)$messageId)>255||preg_match('/[\\x00-\\x20\\x7f]/',(string)$messageId)===1)throw new CmsSocialDeliveryUncertainException('شناسه پیام بازگشتی سرویس معتبر نیست؛ نتیجه ارسال باید دستی بررسی شود.');
        return['ok'=>true,'message'=>'تصویر و کپشن ارسال شد.','url'=>'','provider_id'=>(string)$messageId];
    }
    if($platform==='eitaa'){
        $response=cms_social_http('https://eitaayar.ir/api/'.rawurlencode($secret).'/sendFile',[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>['chat_id'=>$target,'caption'=>$caption,'file'=>$file]],60);
        $data=cms_social_decode($response);
        if(!cms_social_api_ok($data,$platform))throw new RuntimeException((string)($data['description']??$data['message']??$data['error']??'ارسال ایتا ناموفق بود.'));
        $messageId=$data['result']['message_id']??$data['result']['message']['message_id']??null;
        if((!is_string($messageId)&&!is_int($messageId))||trim((string)$messageId)===''||strlen((string)$messageId)>255||preg_match('/[\\x00-\\x20\\x7f]/',(string)$messageId)===1)throw new CmsSocialDeliveryUncertainException('شناسه پیام بازگشتی ایتا معتبر نیست؛ نتیجه ارسال باید دستی بررسی شود.');
        return['ok'=>true,'message'=>'تصویر و کپشن ارسال شد.','url'=>'','provider_id'=>(string)$messageId];
    }
    if($platform==='rubika'){
        $base='https://botapi.rubika.ir/v3/'.rawurlencode($secret).'/';
        $request=cms_social_api_json($base.'requestSendFile',['Accept: application/json'],['type'=>'Image']);
        $uploadUrl=$request['data']['upload_url']??$request['upload_url']??null;
        if(!is_string($uploadUrl)||trim($uploadUrl)===''||strlen($uploadUrl)>2048)throw new RuntimeException('روبیکا نشانی بارگذاری تصویر معتبر برنگرداند.');
        $upload=cms_social_http($uploadUrl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>['file'=>$file]],60);
        $uploadData=cms_social_decode($upload);$fileId=$uploadData['data']['file_id']??$uploadData['file_id']??null;
        if(!is_string($fileId)||trim($fileId)===''||strlen($fileId)>512||preg_match('/[\\x00-\\x20\\x7f]/',$fileId)===1)throw new RuntimeException('شناسه فایل بارگذاری‌شده در روبیکا معتبر نیست.');
        $send=cms_social_api_json($base.'sendFile',['Accept: application/json'],['chat_id'=>$target,'file_id'=>$fileId,'text'=>$caption]);
        if(!cms_social_api_ok($send,$platform))throw new RuntimeException((string)($send['status_det']??$send['message']??'ارسال روبیکا ناموفق بود.'));
        $messageId=$send['data']['message_id']??null;
        if(!is_string($messageId)||trim($messageId)===''||strlen($messageId)>255||preg_match('/[\\x00-\\x20\\x7f]/',$messageId)===1)throw new CmsSocialDeliveryUncertainException('شناسه پیام بازگشتی روبیکا موجود یا معتبر نیست؛ نتیجه ارسال باید بررسی شود.');
        return['ok'=>true,'message'=>'تصویر و کپشن ارسال شد.','url'=>'','provider_id'=>$messageId];
    }
    throw new InvalidArgumentException('شبکه اجتماعی پشتیبانی نمی‌شود.');
    }finally{
        $current=@lstat($preparedPath);
        if(is_array($current)&&($current['dev']??null)===($preparedIdentity['dev']??null)&&($current['ino']??null)===($preparedIdentity['ino']??null)&&(($current['mode']??0)&0170000)===0100000)@unlink($preparedPath);
    }
}

function cms_social_test_connection(string $platform):array {
    if(!in_array($platform,['telegram','eitaa','bale','rubika'],true))throw new InvalidArgumentException('تست این شبکه در این مسیر پشتیبانی نمی‌شود.');
    $stored=cms_social_connections_read();$row=$stored['platforms'][$platform]??[];
    $secret=is_array($row['secret']??null)?cms_social_decrypt($row['secret']):'';
    $target=trim((string)($row['target']??''));
    if($secret===''||$target==='')throw new RuntimeException('ابتدا توکن و شناسه مقصد این شبکه را ذخیره کنید.');
    $message='پیام آزمایشی اتصال استودیو محتوا؛ اگر این پیام را دریافت کرده‌اید، اتصال برقرار است.';
    if($platform==='telegram'||$platform==='bale'){
        $base=$platform==='telegram'?'https://api.telegram.org/bot':'https://tapi.bale.ai/bot';
        $data=cms_social_api_json($base.rawurlencode($secret).'/sendMessage',[],['chat_id'=>$target,'text'=>$message]);
    }elseif($platform==='eitaa'){
        $response=cms_social_http('https://eitaayar.ir/api/'.rawurlencode($secret).'/sendMessage',[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>['chat_id'=>$target,'text'=>$message]],30);
        $data=cms_social_decode($response);
    }else{
        $data=cms_social_api_json('https://botapi.rubika.ir/v3/'.rawurlencode($secret).'/sendMessage',[],['chat_id'=>$target,'text'=>$message]);
    }
    if(!cms_social_api_ok($data,$platform))throw new RuntimeException((string)($data['description']??$data['status_det']??$data['message']??'سرویس پیام آزمایشی را نپذیرفت.'));
    return['ok'=>true,'message'=>'پیام آزمایشی به کانال ارسال شد.'];
}
