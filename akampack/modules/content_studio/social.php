<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/social.php';

/* Backward-compatible function names for the producer module. Storage and
 * encryption are now owned by the destination CMS core. */
function content_studio_social_secret_key(): string { return cms_social_secret_key(); }
function content_studio_social_encrypt(string $plain): array { return cms_social_encrypt($plain); }
function content_studio_social_decrypt(array $box): string { return cms_social_decrypt($box); }
function content_studio_social_connections_path(): string { return cms_social_connections_path(); }
function content_studio_social_connections_read(): array { cms_social_storage_bootstrap(); return cms_social_connections_read(); }
function content_studio_social_platforms(): array { return cms_social_platforms(); }
function content_studio_social_connections_save(array $input): void { cms_social_storage_bootstrap(); cms_social_connections_save($input); }
function content_studio_social_connections_summary(): array { cms_social_storage_bootstrap(); return cms_social_connections_summary(); }
function content_studio_social_enabled_channels(): array { cms_social_storage_bootstrap(); return cms_social_enabled_channels(); }

function content_studio_social_chirpie_request(string $path,string $apiKey): array {
    if(!str_starts_with($path,'/')||str_contains($path,'..')||preg_match('/[\\\\x00-\\\\x20]/',$path)===1)throw new InvalidArgumentException('مسیر سرویس اینستاگرام معتبر نیست.');
    if(trim($apiKey)===''||strlen($apiKey)>4096)throw new InvalidArgumentException('کلید API سرویس اینستاگرام معتبر نیست.');
    if(!function_exists('content_studio_social_http')||!function_exists('content_studio_social_decode'))throw new RuntimeException('لایه امن ارتباط شبکه اجتماعی در دسترس نیست.');
    $response=content_studio_social_http('https://chirpie.ai/api/v1'.$path,[CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$apiKey,'Accept: application/json']],20,2097152);
    return content_studio_social_decode($response);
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
