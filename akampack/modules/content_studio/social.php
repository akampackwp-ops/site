<?php
declare(strict_types=1);

/**
 * Social connection secrets are encrypted with a key derived from the private
 * installation database credential. Only non-secret channel metadata is exposed
 * to the admin view. This file is intentionally self-contained in this module.
 */
function content_studio_social_secret_key(): string {
    $path=content_studio_storage_root().'/social-secret.key';
    if(is_link($path))throw new RuntimeException('فایل کلید رمزنگاری شبکه‌ها معتبر نیست.');
    if(!file_exists($path)){
        $handle=@fopen($path,'x+b');
        if($handle){
            $key=random_bytes(32);
            try{
                $opened=@fstat($handle);$current=@lstat($path);
                if(!is_array($opened)||(($opened['mode']??0)&0170000)!==0100000||!is_array($current)||(($current['mode']??0)&0170000)!==0100000||($opened['dev']??null)!==($current['dev']??null)||($opened['ino']??null)!==($current['ino']??null))throw new RuntimeException('هویت فایل کلید رمزنگاری قابل تأیید نیست.');
                if(PHP_OS_FAMILY!=='Windows'&&!@chmod($path,0600))throw new RuntimeException('مجوز فایل کلید خصوصی تنظیم نشد.');
                $written=0;$length=strlen($key);
                while($written<$length){$count=fwrite($handle,substr($key,$written));if(!is_int($count)||$count<1)throw new RuntimeException('ساخت کلید رمزنگاری کامل نشد.');$written+=$count;}
                if(!fflush($handle))throw new RuntimeException('ذخیره کلید رمزنگاری کامل نشد.');
                if(function_exists('fsync')&&!@fsync($handle))throw new RuntimeException('پایدارسازی کلید رمزنگاری روی دیسک ناموفق بود.');
                $openedAfter=@fstat($handle);$pathAfter=@lstat($path);
                if(!is_array($openedAfter)||!is_array($pathAfter)||($openedAfter['dev']??null)!==($opened['dev']??null)||($openedAfter['ino']??null)!==($opened['ino']??null)||($pathAfter['dev']??null)!==($opened['dev']??null)||($pathAfter['ino']??null)!==($opened['ino']??null)||(int)($openedAfter['size']??-1)!==32)throw new RuntimeException('فایل کلید هنگام ذخیره تغییر کرده است.');
                if(PHP_OS_FAMILY!=='Windows'){
                    if(!@chmod($path,0600))throw new RuntimeException('مجوز فایل کلید خصوصی تنظیم نشد.');
                    clearstatcache(true,$path);$mode=@fileperms($path);
                    if(!is_int($mode)||($mode&0777)!==0600)throw new RuntimeException('مجوز فایل کلید پس از ذخیره قابل تأیید نیست.');
                }
            }catch(Throwable $e){fclose($handle);@unlink($path);throw $e;}
            fclose($handle);return $key;
        }
        if(!is_file($path)||is_link($path))throw new RuntimeException('ساخت کلید امن شبکه‌ها ناموفق بود.');
    }
    $handle=@fopen($path,'rb');if(!$handle)throw new RuntimeException('خواندن کلید رمزنگاری شبکه‌ها ناموفق بود.');
    try{
        $before=@fstat($handle);$pathStat=@lstat($path);
        if(!is_array($before)||!is_array($pathStat)||is_link($path)||(($before['mode']&0170000)!==0100000)||(int)$before['size']!==32||(int)$before['dev']!==(int)$pathStat['dev']||(int)$before['ino']!==(int)$pathStat['ino'])throw new RuntimeException('فایل کلید رمزنگاری شبکه‌ها معتبر نیست.');
        $key=stream_get_contents($handle,33);$after=@fstat($handle);$pathAfter=@lstat($path);
        if(!is_string($key)||strlen($key)!==32||!is_array($after)||!is_array($pathAfter)||(int)$after['dev']!==(int)$before['dev']||(int)$after['ino']!==(int)$before['ino']||(int)$pathAfter['dev']!==(int)$before['dev']||(int)$pathAfter['ino']!==(int)$before['ino']||is_link($path))throw new RuntimeException('فایل کلید هنگام خواندن تغییر کرد.');
        if(PHP_OS_FAMILY!=='Windows'){
            if(!@chmod($path,0600))throw new RuntimeException('مجوز فایل کلید خصوصی معتبر نیست.');
            clearstatcache(true,$path);$mode=@fileperms($path);
            if(!is_int($mode)||($mode&0777)!==0600)throw new RuntimeException('مجوز فایل کلید خصوصی قابل تأیید نیست.');
        }
        return $key;
    }finally{fclose($handle);}
}
function content_studio_social_encrypt(string $plain): array {
    if($plain==='')return [];
    $iv=random_bytes(12);$tag='';
    $cipher=openssl_encrypt($plain,'aes-256-gcm',content_studio_social_secret_key(),OPENSSL_RAW_DATA,$iv,$tag,'content-studio-social-v1',16);
    if(!is_string($cipher)||strlen($tag)!==16)throw new RuntimeException('رمزنگاری اطلاعات اتصال ناموفق بود.');
    return ['algorithm'=>'aes-256-gcm','iv'=>base64_encode($iv),'tag'=>base64_encode($tag),'value'=>base64_encode($cipher)];
}
function content_studio_social_decrypt(array $box): string {
    if(($box['algorithm']??'')!=='aes-256-gcm')return '';
    $iv=base64_decode((string)($box['iv']??''),true);$tag=base64_decode((string)($box['tag']??''),true);$cipher=base64_decode((string)($box['value']??''),true);
    if(!is_string($iv)||strlen($iv)!==12||!is_string($tag)||strlen($tag)!==16||!is_string($cipher))return '';
    $plain=openssl_decrypt($cipher,'aes-256-gcm',content_studio_social_secret_key(),OPENSSL_RAW_DATA,$iv,$tag,'content-studio-social-v1');
    return is_string($plain)?$plain:'';
}
function content_studio_social_connections_path(): string {return content_studio_storage_root().'/social-connections.json';}
function content_studio_social_connections_read(): array {
    return content_studio_json_read(content_studio_social_connections_path(),['schema'=>1,'platforms'=>[]]);
}
function content_studio_social_platforms(): array {
    return [
        'instagram'=>['label'=>'اینستاگرام','secret'=>'api_key','target'=>'account_id'],
        'telegram'=>['label'=>'تلگرام','secret'=>'token','target'=>'channel_id'],
        'eitaa'=>['label'=>'ایتا','secret'=>'token','target'=>'channel_id'],
        'bale'=>['label'=>'بله','secret'=>'token','target'=>'channel_id'],
        'rubika'=>['label'=>'روبیکا','secret'=>'token','target'=>'channel_id'],
    ];
}
function content_studio_social_connections_save(array $input): void {
    $old=content_studio_social_connections_read();$saved=is_array($old['platforms']??null)?$old['platforms']:[];
    foreach(content_studio_social_platforms() as $platform=>$meta){
        $row=$input[$platform]??[];if(!is_array($row))throw new InvalidArgumentException('ساختار اتصال شبکه‌ها معتبر نیست.');
        $enabledRaw=$row['enabled']??'';
        $secretRaw=$row[$meta['secret']]??'';
        $targetRaw=$row[$meta['target']]??'';
        if(!in_array($enabledRaw,['','1'],true)||!is_string($secretRaw)||!is_string($targetRaw))throw new InvalidArgumentException('مقادیر اتصال '.$meta['label'].' معتبر نیست.');
        $enabled=$enabledRaw==='1';
        $secret=trim($secretRaw);
        $previous=is_array($saved[$platform]??null)?$saved[$platform]:[];
        $target=trim($targetRaw);if($target==='')$target=(string)($previous['target']??'');
        $encrypted=is_array($previous['secret']??null)?$previous['secret']:[];
        if($secret!==''){
            if(strlen($secret)>4096)throw new InvalidArgumentException('طول کلید اتصال '.$meta['label'].' بیش از حد مجاز است.');
            $encrypted=content_studio_social_encrypt($secret);
        }
        if(strlen($target)>512||preg_match('//u',$target)!==1)throw new InvalidArgumentException('شناسه مقصد '.$meta['label'].' معتبر نیست.');
        $hasSecret=!empty($encrypted['value']);
        if($enabled&&(!$hasSecret||$target===''))throw new InvalidArgumentException('برای فعال‌کردن '.$meta['label'].' باید کلید اتصال و شناسه مقصد را ثبت کنید.');
        if($platform==='instagram'&&$enabled){if(!preg_match('/\A[a-zA-Z0-9_-]{3,160}\z/D',$target))throw new InvalidArgumentException('شناسه حساب اینستاگرام معتبر نیست.');$accountIds=array_column(is_array($previous['accounts']??null)?$previous['accounts']:[],'id');if(!in_array($target,$accountIds,true))throw new InvalidArgumentException('ابتدا فهرست حساب‌های فعال Chirpie را دریافت و یک حساب معتبر انتخاب کنید.');}
        $saved[$platform]=['enabled'=>$enabled,'target'=>$target,'secret'=>$encrypted,'accounts'=>is_array($previous['accounts']??null)?$previous['accounts']:[],'updated_at'=>gmdate(DATE_ATOM)];
    }
    content_studio_json_write(content_studio_social_connections_path(),['schema'=>1,'platforms'=>$saved,'updated_at'=>gmdate(DATE_ATOM)]);
}
function content_studio_social_connections_summary(): array {
    $stored=content_studio_social_connections_read();$summary=[];
    foreach(content_studio_social_platforms() as $platform=>$meta){
        $row=is_array($stored['platforms'][$platform]??null)?$stored['platforms'][$platform]:[];
        $summary[$platform]=['label'=>$meta['label'],'enabled'=>!empty($row['enabled']),'configured'=>!empty($row['secret']['value'])&&trim((string)($row['target']??''))!=='','target'=>(string)($row['target']??''),'accounts'=>is_array($row['accounts']??null)?$row['accounts']:[]];
    }
    return $summary;
}
function content_studio_social_chirpie_request(string $path,string $apiKey): array {
    if(!function_exists('curl_init'))throw new RuntimeException('افزونه cURL در PHP فعال نیست.');
    if(!str_starts_with($path,'/')||str_contains($path,'..'))throw new InvalidArgumentException('مسیر سرویس اینستاگرام معتبر نیست.');
    $host='chirpie.ai';$records=@dns_get_record($host,DNS_A|DNS_AAAA);$resolve=[];
    foreach(is_array($records)?$records:[] as$record){
        $ip=(string)($record['ip']??$record['ipv6']??'');if($ip==='')continue;
        $flags=(str_contains($ip,':')?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE;
        if(!filter_var($ip,FILTER_VALIDATE_IP,$flags))throw new RuntimeException('نشانی سرویس اینستاگرام امن نیست.');
        $resolve[]=$host.':443:'.(str_contains($ip,':')?'['.$ip.']':$ip);
    }
    if($resolve===[])throw new RuntimeException('نشانی عمومی سرویس اینستاگرام قابل تأیید نیست.');
    $raw='';$ch=curl_init('https://'.$host.'/api/v1'.$path);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>false,CURLOPT_CUSTOMREQUEST=>'GET',CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$apiKey,'Accept: application/json'],CURLOPT_RESOLVE=>array_values(array_unique($resolve)),CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>20,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$raw){if(strlen($raw)+strlen($chunk)>2097152)return 0;$raw.=$chunk;return strlen($chunk);}]);
    $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$error=curl_error($ch);curl_close($ch);
    if($ok!==true||$status<200||$status>=300)throw new RuntimeException('دریافت حساب‌های اینستاگرام ناموفق بود (HTTP '.$status.'). '.substr($error,0,120));
    $data=json_decode($raw,true);if(!is_array($data))throw new RuntimeException('پاسخ Chirpie معتبر نیست.');
    return $data;
}
function content_studio_social_refresh_instagram_accounts(): array {
    $stored=content_studio_social_connections_read();$row=$stored['platforms']['instagram']??[];
    $key=is_array($row['secret']??null)?content_studio_social_decrypt($row['secret']):'';
    if($key==='')throw new RuntimeException('ابتدا کلید API سرویس Chirpie را ذخیره کنید.');
    $response=content_studio_social_chirpie_request('/accounts',$key);$list=$response['data']['data']??$response['data']??[];
    if(!is_array($list))throw new RuntimeException('ساختار فهرست حساب‌های اینستاگرام معتبر نیست.');
    $accounts=[];
    foreach($list as$item){
        if(!is_array($item)||strtolower((string)($item['platform']??''))!=='instagram'||empty($item['is_active'])||trim((string)($item['id']??''))==='')continue;
        $accounts[]=['id'=>(string)$item['id'],'username'=>(string)($item['username']??''),'display_name'=>(string)($item['display_name']??''),'is_active'=>!empty($item['is_active'])];
    }
    $accounts=array_slice($accounts,0,100);if($accounts===[])throw new RuntimeException('هیچ حساب فعال اینستاگرامی در Chirpie پیدا نشد.');
    $stored['platforms']['instagram']['accounts']=$accounts;
    $activeAccounts=array_values(array_filter($accounts,static fn(array $a):bool=>$a['is_active']));
    $currentTarget=(string)($stored['platforms']['instagram']['target']??'');
    $activeIds=array_column($activeAccounts,'id');
    if(!in_array($currentTarget,$activeIds,true))$stored['platforms']['instagram']['target']=count($activeAccounts)===1?(string)$activeAccounts[0]['id']:'';
    $stored['updated_at']=gmdate(DATE_ATOM);content_studio_json_write(content_studio_social_connections_path(),$stored);
    return $accounts;
}
function content_studio_social_enabled_channels(): array {
    $summary=content_studio_social_connections_summary();$enabled=[];
    foreach($summary as $key=>$row)if(!empty($row['enabled'])&&!empty($row['configured']))$enabled[]=$key;
    return $enabled;
}

function content_studio_social_schedule_path(): string {return content_studio_storage_root().'/social-schedule.json';}
function content_studio_social_schedule_read(): array {
    return content_studio_json_read(content_studio_social_schedule_path(),['schema'=>1,'enabled'=>false,'start_date'=>(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d'),'timezone'=>'Asia/Tehran','times'=>['09:00','13:00','18:00']]);
}
function content_studio_social_schedule_save(array $input): array {
    $enabledRaw=$input['enabled']??'';$startRaw=$input['start_date']??'';$zoneRaw=$input['timezone']??'Asia/Tehran';
    if(!in_array($enabledRaw,['','1'],true)||!is_string($startRaw)||!is_string($zoneRaw))throw new InvalidArgumentException('تنظیمات اصلی زمان‌بندی معتبر نیست.');
    $enabled=$enabledRaw==='1';$start=trim($startRaw);$zone=trim($zoneRaw);
    $tzList=DateTimeZone::listIdentifiers();if(!in_array($zone,$tzList,true)&&$zone!=='UTC')throw new InvalidArgumentException('منطقه زمانی انتخاب‌شده معتبر نیست.');
    $startDate=DateTimeImmutable::createFromFormat('!Y-m-d',$start,new DateTimeZone($zone));$errors=DateTimeImmutable::getLastErrors();
    if($startDate===false||($errors!==false&&($errors['warning_count']||$errors['error_count']))||$startDate->format('Y-m-d')!==$start)throw new InvalidArgumentException('تاریخ شروع زمان‌بندی معتبر نیست.');
    $raw=$input['times']??'';if(!is_string($raw))throw new InvalidArgumentException('ساعت‌های ارسال معتبر نیست.');
    $times=array_values(array_unique(array_filter(array_map('trim',preg_split('/[,;\s]+/u',$raw)?:[]),static fn(string $v):bool=>$v!=='')));
    foreach($times as $time)if(preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/D',$time)!==1)throw new InvalidArgumentException('ساعت‌ها را با قالب 09:30 وارد کنید.');
    sort($times,SORT_STRING);
    if($enabled&&($times===[]||count($times)>12))throw new InvalidArgumentException('برای زمان‌بندی خودکار، بین ۱ تا ۱۲ ساعت ارسال در روز تعیین کنید.');
    $settings=['schema'=>1,'enabled'=>$enabled,'start_date'=>$start,'timezone'=>$zone,'times'=>$times,'posts_per_day'=>count($times),'updated_at'=>gmdate(DATE_ATOM)];
    content_studio_json_write(content_studio_social_schedule_path(),$settings);return $settings;
}
function content_studio_social_schedule_next_slot(): string {
    $settings=content_studio_social_schedule_read();
    if(empty($settings['enabled']))throw new InvalidArgumentException('زمان‌بندی خودکار فعال نیست؛ ساعت انتشار را دستی وارد کنید یا تنظیمات زمان‌بندی را فعال کنید.');
    $times=is_array($settings['times']??null)?$settings['times']:[];if($times===[])throw new InvalidArgumentException('ساعت‌های ارسال روزانه تعیین نشده‌اند.');
    $zone=new DateTimeZone((string)($settings['timezone']??'Asia/Tehran'));$now=new DateTimeImmutable('now',$zone);
    $start=DateTimeImmutable::createFromFormat('!Y-m-d',(string)($settings['start_date']??$now->format('Y-m-d')),$zone);
    if(!$start)$start=$now->setTime(0,0);
    $first=$start>$now->setTime(0,0)?$start:$now->setTime(0,0);
    $occupied=[];
    foreach(content_studio_queue_items() as$item){
        if(($item['queue_type']??'')!=='social'||!in_array((string)($item['status']??'queued'),['queued','pending','processing'],true))continue;
        try{$at=new DateTimeImmutable((string)$item['schedule_at']);$occupied[$at->setTimezone($zone)->format('Y-m-d H:i')]=true;}catch(Throwable $e){}
    }
    for($day=0;$day<366;$day++){
        $date=$first->modify('+'.$day.' days');
        foreach($times as$time){
            $candidate=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$date->format('Y-m-d').' '.$time,$zone);
            if(!$candidate||$candidate<=$now||isset($occupied[$candidate->format('Y-m-d H:i')]))continue;
            return $candidate->format('Y-m-d\TH:i');
        }
    }
    throw new RuntimeException('در یک سال آینده زمان خالی برای صف شبکه‌های اجتماعی پیدا نشد.');
}
