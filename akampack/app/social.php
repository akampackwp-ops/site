<?php
declare(strict_types=1);

/**
 * Core-owned social integration. Credentials and connection state belong to
 * the destination CMS, never to the Content Studio producer module.
 */
function cms_social_storage_root(): string
{
    if (!defined('CMS_PRIVATE_PATH')) throw new RuntimeException('فضای خصوصی شبکه‌های اجتماعی در دسترس نیست.');
    return rtrim(CMS_PRIVATE_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'social';
}

function cms_social_storage_bootstrap(): void
{
    $private = (string)CMS_PRIVATE_PATH;
    if (is_link($private) || !is_dir($private) || realpath($private) === false) throw new RuntimeException('مسیر فضای خصوصی CMS معتبر نیست.');
    $root = cms_social_storage_root();
    if (is_link($root)) throw new RuntimeException('مسیر خصوصی شبکه‌های اجتماعی معتبر نیست.');
    if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) throw new RuntimeException('ساخت فضای خصوصی شبکه‌های اجتماعی ممکن نشد.');
    $real = realpath($root);
    $docRaw = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
    $doc = $docRaw !== '' ? realpath($docRaw) : false;
    if ($real === false || ($doc !== false && ($real === $doc || str_starts_with($real, $doc . DIRECTORY_SEPARATOR)))) throw new RuntimeException('فضای شبکه‌های اجتماعی باید خارج از DocumentRoot باشد.');
    if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($root, 0700) || ((@fileperms($root) & 0777) !== 0700))) throw new RuntimeException('مجوز فضای خصوصی شبکه‌های اجتماعی معتبر نیست.');
    cms_social_migrate_legacy_data();
}

/** One-time, copy-first migration. Legacy files are retained for rollback. */
function cms_social_migrate_legacy_data(): void
{
    $legacy = rtrim((string)CMS_PRIVATE_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'content_studio';
    if (is_link($legacy) || !is_dir($legacy)) return;
    foreach (['social-secret.key', 'social-connections.json', 'social-schedule.json'] as $name) {
        $source = $legacy . DIRECTORY_SEPARATOR . $name;
        $target = cms_social_storage_root() . DIRECTORY_SEPARATOR . $name;
        if (file_exists($target) || is_link($target) || is_link($source) || !is_file($source)) continue;
        $size = @filesize($source);
        $limit = $name === 'social-secret.key' ? 32 : 262144;
        if (!is_int($size) || $size < 1 || $size > $limit || ($name === 'social-secret.key' && $size !== 32)) throw new RuntimeException('فایل قدیمی اتصال شبکه‌های اجتماعی معتبر نیست.');
        $raw = @file_get_contents($source);
        if (!is_string($raw) || strlen($raw) !== $size) throw new RuntimeException('خواندن داده قدیمی شبکه‌های اجتماعی کامل نشد.');
        cms_social_write_raw($target, $raw);
        $copied = @file_get_contents($target);
        if (!is_string($copied) || !hash_equals(hash('sha256', $raw), hash('sha256', $copied))) throw new RuntimeException('تأیید مهاجرت داده شبکه‌های اجتماعی ناموفق بود.');
    }
}

function cms_social_write_raw(string $path, string $raw): void
{
    $dir = dirname($path);
    if (is_link($dir) || !is_dir($dir) || is_link($path)) throw new RuntimeException('مسیر فایل خصوصی شبکه‌های اجتماعی معتبر نیست.');
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(8));
    $handle = @fopen($tmp, 'x+b');
    if (!is_resource($handle)) throw new RuntimeException('فایل موقت شبکه‌های اجتماعی ساخته نشد.');
    try {
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($tmp, 0600)) throw new RuntimeException('مجوز فایل خصوصی شبکه‌های اجتماعی تنظیم نشد.');
        $offset = 0;
        while ($offset < strlen($raw)) {
            $written = fwrite($handle, substr($raw, $offset));
            if (!is_int($written) || $written < 1) throw new RuntimeException('ذخیره فایل خصوصی شبکه‌های اجتماعی کامل نشد.');
            $offset += $written;
        }
        if (!fflush($handle)) throw new RuntimeException('ذخیره فایل خصوصی شبکه‌های اجتماعی کامل نشد.');
        if (function_exists('fsync')) @fsync($handle);
    } catch (Throwable $e) {
        fclose($handle);
        if (!is_link($tmp) && is_file($tmp)) @unlink($tmp);
        throw $e;
    }
    fclose($handle);
    if (!@rename($tmp, $path)) {
        if (!is_link($tmp) && is_file($tmp)) @unlink($tmp);
        throw new RuntimeException('انتشار فایل خصوصی شبکه‌های اجتماعی ناموفق بود.');
    }
    if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($path, 0600) || ((@fileperms($path) & 0777) !== 0600))) throw new RuntimeException('مجوز فایل شبکه‌های اجتماعی قابل تأیید نیست.');
}

function cms_social_json_read(string $path, array $default = []): array
{
    if (is_link($path)) throw new RuntimeException('فایل JSON شبکه‌های اجتماعی معتبر نیست.');
    if (!file_exists($path)) return $default;
    $stat = @lstat($path);
    if (!is_array($stat) || (($stat['mode'] & 0170000) !== 0100000) || !is_int($stat['size'] ?? null) || $stat['size'] > 8388608) throw new RuntimeException('نوع یا اندازه فایل JSON شبکه‌های اجتماعی معتبر نیست.');
    $raw = @file_get_contents($path);
    if (!is_string($raw) || strlen($raw) !== (int)$stat['size']) throw new RuntimeException('خواندن فایل JSON شبکه‌های اجتماعی کامل نشد.');
    $after = @lstat($path);
    if (!is_array($after) || ($after['dev'] ?? null) !== ($stat['dev'] ?? null) || ($after['ino'] ?? null) !== ($stat['ino'] ?? null) || is_link($path)) throw new RuntimeException('فایل JSON شبکه‌های اجتماعی هنگام خواندن تغییر کرد.');
    $value = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($value) || array_is_list($value)) throw new RuntimeException('ساختار JSON شبکه‌های اجتماعی معتبر نیست.');
    return $value;
}

function cms_social_json_write(string $path, array $value): void
{
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    if (strlen($json) > 8388608) throw new RuntimeException('حجم اطلاعات شبکه‌های اجتماعی بیش از حد مجاز است.');
    cms_social_write_raw($path, $json);
}

function cms_social_secret_key(): string {
    cms_social_storage_bootstrap();
    $path=cms_social_storage_root().'/social-secret.key';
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
            }catch(Throwable $e){fclose($handle);throw $e;}
            fclose($handle);clearstatcache(true,$path);return $key;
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
function cms_social_encrypt(string $plain): array {
    if($plain==='')return [];
    $iv=random_bytes(12);$tag='';
    $cipher=openssl_encrypt($plain,'aes-256-gcm',cms_social_secret_key(),OPENSSL_RAW_DATA,$iv,$tag,'content-studio-social-v1',16);
    if(!is_string($cipher)||strlen($tag)!==16)throw new RuntimeException('رمزنگاری اطلاعات اتصال ناموفق بود.');
    return ['algorithm'=>'aes-256-gcm','iv'=>base64_encode($iv),'tag'=>base64_encode($tag),'value'=>base64_encode($cipher)];
}
function cms_social_decrypt(array $box): string {
    if(($box['algorithm']??'')!=='aes-256-gcm')return '';
    $iv=base64_decode((string)($box['iv']??''),true);$tag=base64_decode((string)($box['tag']??''),true);$cipher=base64_decode((string)($box['value']??''),true);
    if(!is_string($iv)||strlen($iv)!==12||!is_string($tag)||strlen($tag)!==16||!is_string($cipher))return '';
    $plain=openssl_decrypt($cipher,'aes-256-gcm',cms_social_secret_key(),OPENSSL_RAW_DATA,$iv,$tag,'content-studio-social-v1');
    return is_string($plain)?$plain:'';
}
function cms_social_connections_path(): string {return cms_social_storage_root().'/social-connections.json';}
function cms_social_connections_read(): array {
    cms_social_storage_bootstrap();
    return cms_social_json_read(cms_social_connections_path(),['schema'=>1,'platforms'=>[]]);
}
function cms_social_platforms(): array {
    return [
        'instagram'=>['label'=>'اینستاگرام','secret'=>'api_key','target'=>'account_id'],
        'telegram'=>['label'=>'تلگرام','secret'=>'token','target'=>'channel_id'],
        'eitaa'=>['label'=>'ایتا','secret'=>'token','target'=>'channel_id'],
        'bale'=>['label'=>'بله','secret'=>'token','target'=>'channel_id'],
        'rubika'=>['label'=>'روبیکا','secret'=>'token','target'=>'channel_id'],
    ];
}
function cms_social_connections_save(array $input): void {
    $old=cms_social_connections_read();$saved=is_array($old['platforms']??null)?$old['platforms']:[];
    foreach(cms_social_platforms() as $platform=>$meta){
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
            $encrypted=cms_social_encrypt($secret);
        }
        if(strlen($target)>512||preg_match('//u',$target)!==1)throw new InvalidArgumentException('شناسه مقصد '.$meta['label'].' معتبر نیست.');
        $hasSecret=!empty($encrypted['value']);
        if($enabled&&(!$hasSecret||$target===''))throw new InvalidArgumentException('برای فعال‌کردن '.$meta['label'].' باید کلید اتصال و شناسه مقصد را ثبت کنید.');
        if($platform==='instagram'&&$enabled){if(!preg_match('/\A[a-zA-Z0-9_-]{3,160}\z/D',$target))throw new InvalidArgumentException('شناسه حساب اینستاگرام معتبر نیست.');$accountIds=array_column(is_array($previous['accounts']??null)?$previous['accounts']:[],'id');if(!in_array($target,$accountIds,true))throw new InvalidArgumentException('ابتدا فهرست حساب‌های فعال Chirpie را دریافت و یک حساب معتبر انتخاب کنید.');}
        $saved[$platform]=['enabled'=>$enabled,'target'=>$target,'secret'=>$encrypted,'accounts'=>is_array($previous['accounts']??null)?$previous['accounts']:[],'updated_at'=>gmdate(DATE_ATOM)];
    }
    cms_social_json_write(cms_social_connections_path(),['schema'=>1,'platforms'=>$saved,'updated_at'=>gmdate(DATE_ATOM)]);
}
function cms_social_connection_disconnect(string $platform): void
{
    if (!isset(cms_social_platforms()[$platform])) throw new InvalidArgumentException('شبکه اجتماعی انتخاب‌شده معتبر نیست.');
    $stored = cms_social_connections_read();
    $platforms = is_array($stored['platforms'] ?? null) ? $stored['platforms'] : [];
    unset($platforms[$platform]);
    cms_social_json_write(cms_social_connections_path(), [
        'schema' => 1,
        'platforms' => $platforms,
        'updated_at' => gmdate(DATE_ATOM),
    ]);
}

function cms_social_connections_summary(): array {
    $stored=cms_social_connections_read();$summary=[];
    foreach(cms_social_platforms() as $platform=>$meta){
        $row=is_array($stored['platforms'][$platform]??null)?$stored['platforms'][$platform]:[];
        $summary[$platform]=['label'=>$meta['label'],'enabled'=>!empty($row['enabled']),'configured'=>!empty($row['secret']['value'])&&trim((string)($row['target']??''))!=='','target'=>(string)($row['target']??''),'accounts'=>is_array($row['accounts']??null)?$row['accounts']:[]];
    }
    return $summary;
}
function cms_social_chirpie_request(string $path,string $apiKey): array {
    if(!str_starts_with($path,'/')||str_contains($path,'..')||preg_match('/[\\\\x00-\\\\x20]/',$path)===1)throw new InvalidArgumentException('مسیر سرویس اینستاگرام معتبر نیست.');
    if(trim($apiKey)===''||strlen($apiKey)>4096)throw new InvalidArgumentException('کلید API سرویس اینستاگرام معتبر نیست.');
    if(!function_exists('cms_social_http')||!function_exists('cms_social_decode'))throw new RuntimeException('لایه امن ارتباط شبکه اجتماعی در دسترس نیست.');
    $response=cms_social_http('https://chirpie.ai/api/v1'.$path,[CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$apiKey,'Accept: application/json']],20,2097152);
    return cms_social_decode($response);
}
function cms_social_refresh_instagram_accounts(): array {
    $stored=cms_social_connections_read();$row=$stored['platforms']['instagram']??[];
    $key=is_array($row['secret']??null)?cms_social_decrypt($row['secret']):'';
    if($key==='')throw new RuntimeException('ابتدا کلید API سرویس Chirpie را ذخیره کنید.');
    $response=cms_social_chirpie_request('/accounts',$key);$list=$response['data']['data']??$response['data']??[];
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
    $stored['updated_at']=gmdate(DATE_ATOM);cms_social_json_write(cms_social_connections_path(),$stored);
    return $accounts;
}
function cms_social_enabled_channels(): array {
    $summary=cms_social_connections_summary();$enabled=[];
    foreach($summary as $key=>$row)if(!empty($row['enabled'])&&!empty($row['configured']))$enabled[]=$key;
    return $enabled;
}

function cms_social_schedule_path(): string {return cms_social_storage_root().'/social-schedule.json';}
function cms_social_schedule_read(): array {
    cms_social_storage_bootstrap();
    return cms_social_json_read(cms_social_schedule_path(),['schema'=>1,'enabled'=>false,'start_date'=>(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d'),'timezone'=>'Asia/Tehran','times'=>['09:00','13:00','18:00']]);
}
function cms_social_schedule_save(array $input): array {
    cms_social_storage_bootstrap();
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
    cms_social_json_write(cms_social_schedule_path(),$settings);return $settings;
}
function cms_social_schedule_next_slot(): string {
    $settings=cms_social_schedule_read();
    if(empty($settings['enabled']))throw new InvalidArgumentException('زمان‌بندی خودکار فعال نیست؛ ساعت انتشار را دستی وارد کنید یا تنظیمات زمان‌بندی را فعال کنید.');
    $times=is_array($settings['times']??null)?$settings['times']:[];if($times===[])throw new InvalidArgumentException('ساعت‌های ارسال روزانه تعیین نشده‌اند.');
    $zone=new DateTimeZone((string)($settings['timezone']??'Asia/Tehran'));$now=new DateTimeImmutable('now',$zone);
    $start=DateTimeImmutable::createFromFormat('!Y-m-d',(string)($settings['start_date']??$now->format('Y-m-d')),$zone);
    if(!$start)$start=$now->setTime(0,0);
    $first=$start>$now->setTime(0,0)?$start:$now->setTime(0,0);
    $occupied=[];
    foreach(cms_social_queue_items() as$item){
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

function cms_social_producer_token_path(): string
{
    return cms_social_storage_root() . DIRECTORY_SEPARATOR . 'producer-token.json';
}

function cms_social_producer_token_read(): array
{
    cms_social_storage_bootstrap();
    return cms_social_json_read(cms_social_producer_token_path(), [
        'schema' => 1, 'producer_id' => '', 'token_hash' => '', 'last_four' => '', 'owner_user_id' => 0, 'updated_at' => '',
    ]);
}

/** Rotate the one destination-ingest token; the raw value is returned only once. */
function cms_social_producer_token_rotate(int $actorId): string
{
    if ($actorId < 1) throw new InvalidArgumentException('شناسه مدیر برای ساخت کلید ارسال معتبر نیست.');
    if (function_exists('cms_user_has_permission') && !cms_user_has_permission($actorId, 'media.manage')) throw new InvalidArgumentException('برای دریافت تصویر از مرکز عملیات، حساب سازنده کلید باید مجوز مدیریت رسانه داشته باشد.');
    cms_social_storage_bootstrap();
    $current = cms_social_producer_token_read();
    $legacyProducerId = 'user-' . max(1, (int)($current['owner_user_id'] ?? $actorId));
    $producerId = is_string($current['producer_id'] ?? null)
        && preg_match('/\\A(?:[a-f0-9]{32}|user-[0-9]+)\\z/D', $current['producer_id']) === 1
        ? $current['producer_id'] : $legacyProducerId;
    $token = bin2hex(random_bytes(32));
    cms_social_json_write(cms_social_producer_token_path(), [
        'schema' => 1,
        'producer_id' => $producerId,
        'token_hash' => hash('sha256', $token),
        'last_four' => substr($token, -4),
        'owner_user_id' => $actorId,
        'updated_at' => gmdate(DATE_ATOM),
    ]);
    return $token;
}

/** Verify a destination-ingest bearer token and return its owner account. */
function cms_social_producer_token_verify(string $token): ?array
{
    if (preg_match('/\\A[a-f0-9]{64}\\z/D', $token) !== 1) return null;
    $stored = cms_social_producer_token_read();
    $hash = (string)($stored['token_hash'] ?? '');
    $ownerId = (int)($stored['owner_user_id'] ?? 0);
    if (preg_match('/\\A[a-f0-9]{64}\\z/D', $hash) !== 1 || $ownerId < 1
        || !hash_equals($hash, hash('sha256', $token))) return null;
    if (function_exists('cms_user_has_permission') && !cms_user_has_permission($ownerId, 'media.manage')) return null;
    return ['producer_id' => (is_string($stored['producer_id'] ?? null) && $stored['producer_id'] !== '' ? $stored['producer_id'] : 'user-' . $ownerId), 'owner_user_id' => $ownerId, 'last_four' => (string)($stored['last_four'] ?? '')];
}

