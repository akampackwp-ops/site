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
function content_studio_social_enabled_channels(): array { if (function_exists('content_studio_social_destination_enabled_channels')) return content_studio_social_destination_enabled_channels(); cms_social_storage_bootstrap(); return cms_social_enabled_channels(); }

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

function content_studio_social_schedule_path(): string { return cms_social_schedule_path(); }
function content_studio_social_schedule_read(): array { cms_social_storage_bootstrap(); return cms_social_schedule_read(); }
function content_studio_social_schedule_save(array $input): array { cms_social_storage_bootstrap(); return cms_social_schedule_save($input); }
function content_studio_social_schedule_next_slot(): string { cms_social_storage_bootstrap(); return cms_social_schedule_next_slot(); }
