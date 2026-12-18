<?php
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
require_once __DIR__.'/app/auth.php';
require_once __DIR__.'/app/security.php';
require_once __DIR__.'/app/tenant_settings.php';
function gsc_oauth_public_resolve(string $host): array {
 if(!in_array($host,['oauth2.googleapis.com','www.googleapis.com'],true))return [];
 $records=@dns_get_record($host,DNS_A|DNS_AAAA);$resolve=[];
 foreach(is_array($records)?$records:[] as $record){
  $ip=(string)($record['ip']??$record['ipv6']??'');if($ip==='')continue;
  $flags=(strpos($ip,':')!==false?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE;
  if(!filter_var($ip,FILTER_VALIDATE_IP,$flags))return [];
  $resolve[]=$host.':443:'.(strpos($ip,':')!==false?'['.$ip.']':$ip);
 }
 return array_values(array_unique($resolve));
}
function gsc_done(string $m): never { $_SESSION['gsc_oauth_notice']=$m; header('Location: index.php?module=seo-check'); exit; }
if(!$pdo instanceof PDO){http_response_code(503);exit;}
auth_ensure_schema($pdo); $u=auth_current_user($pdo);
if(!$u || ($u['role']??'')==='admin'){http_response_code(403);exit;}
$c=require __DIR__.'/config/google-search-console.php';
$id=(string)($c['client_id']??''); $secret=(string)($c['client_secret']??''); $redirect=(string)($c['redirect_uri']??'');
if($id===''||$secret===''||$redirect===''){http_response_code(503);exit('OAuth configuration missing');}
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST' && ($_POST['action']??'')==='start'){
 if(!csrf_is_valid(isset($_POST['csrf_token'])&&is_string($_POST['csrf_token'])?$_POST['csrf_token']:null)){http_response_code(403);exit('درخواست اتصال گوگل معتبر نیست.');}
 $state=bin2hex(random_bytes(32)); $_SESSION['gsc_oauth_state']=$state; $_SESSION['gsc_oauth_user']=(int)$u['id'];
 $q=http_build_query(['client_id'=>$id,'redirect_uri'=>$redirect,'response_type'=>'code','scope'=>'https://www.googleapis.com/auth/webmasters.readonly https://www.googleapis.com/auth/analytics.readonly https://www.googleapis.com/auth/userinfo.email','access_type'=>'offline','prompt'=>'consent','state'=>$state],'','&',PHP_QUERY_RFC3986);
 header('Location: https://accounts.google.com/o/oauth2/v2/auth?'.$q); exit;
}
$stateInput=$_GET['state']??null; $expected=$_SESSION['gsc_oauth_state']??null; $owner=filter_var($_SESSION['gsc_oauth_user']??null,FILTER_VALIDATE_INT); unset($_SESSION['gsc_oauth_state'],$_SESSION['gsc_oauth_user']);
if(!is_string($stateInput)||!preg_match('/^[a-f0-9]{64}$/D',$stateInput)||!is_string($expected)||!preg_match('/^[a-f0-9]{64}$/D',$expected)||$owner!==(int)$u['id']||!hash_equals($expected,$stateInput))gsc_done('اعتبارسنجی امنیتی اتصال گوگل ناموفق بود.');
if(isset($_GET['error']))gsc_done('اتصال گوگل لغو شد.'); $codeInput=$_GET['code']??null; if(!is_string($codeInput)||$codeInput===''||strlen($codeInput)>4096||!function_exists('curl_init'))gsc_done('کد تأیید معتبر دریافت نشد یا cURL فعال نیست.'); $code=$codeInput;
$tokenResolve=gsc_oauth_public_resolve('oauth2.googleapis.com'); if(!$tokenResolve)gsc_done('اعتبارسنجی DNS سرویس گوگل ناموفق بود.');
$raw=''; $maxTokenResponse=1024*1024;
$ch=curl_init('https://oauth2.googleapis.com/token'); curl_setopt_array($ch,[
 CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query(['code'=>$code,'client_id'=>$id,'client_secret'=>$secret,'redirect_uri'=>$redirect,'grant_type'=>'authorization_code']),
 CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>25,CURLOPT_FOLLOWLOCATION=>false,
 CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RESOLVE=>$tokenResolve,CURLOPT_MAXFILESIZE=>$maxTokenResponse,
 CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$raw,$maxTokenResponse):int{if(strlen($raw)+strlen($chunk)>$maxTokenResponse)return 0;$raw.=$chunk;return strlen($chunk);}
]);
$ok=curl_exec($ch); $curlError=curl_error($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch); $tok=$ok===true?json_decode($raw,true):null;
if($http!==200||!is_array($tok)||!isset($tok['access_token'])||!is_string($tok['access_token'])||$tok['access_token']===''||strlen($tok['access_token'])>16384){
 $googleError=is_array($tok)&&is_string($tok['error']??null)?substr($tok['error'],0,80):'unknown';
 error_log('[GSC OAuth token exchange] HTTP '.$http.'; provider error: '.$googleError.'; cURL: '.substr($curlError,0,300));
 if($curlError!=='')gsc_done('ارتباط سرور با گوگل ناموفق بود.');
 gsc_done('دریافت مجوز گوگل ناموفق بود (کد HTTP '.$http.'). گزارش خطا در لاگ سرور ثبت شد.');
}
$access=$tok['access_token'];
$uid=(int)$u['id'];
try{
 tenant_setting_set($pdo,$uid,'gsc_access_token',$access);
 if(isset($tok['refresh_token'])&&is_string($tok['refresh_token'])&&$tok['refresh_token']!==''&&strlen($tok['refresh_token'])<=16384)tenant_setting_set($pdo,$uid,'gsc_refresh_token',$tok['refresh_token']);
 $expiresInput=$tok['expires_in']??3600; $expires=is_int($expiresInput)||is_string($expiresInput)&&ctype_digit($expiresInput)?(int)$expiresInput:3600; $expires=max(60,min($expires,86400));
 tenant_setting_set($pdo,$uid,'gsc_token_expires_at',(string)(time()+$expires));
}catch(Throwable $e){error_log('[Google OAuth token save] '.$e->getMessage());gsc_done('ذخیره دسترسی گوگل ناموفق بود.');}
$sitesResolve=gsc_oauth_public_resolve('www.googleapis.com'); if(!$sitesResolve)gsc_done('اعتبارسنجی DNS سرویس گوگل ناموفق بود.');
$raw=''; $maxSitesResponse=2*1024*1024;
$ch=curl_init('https://www.googleapis.com/webmasters/v3/sites'); curl_setopt_array($ch,[
 CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>20,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$access],
 CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RESOLVE=>$sitesResolve,CURLOPT_MAXFILESIZE=>$maxSitesResponse,
 CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$raw,$maxSitesResponse):int{if(strlen($raw)+strlen($chunk)>$maxSitesResponse)return 0;$raw.=$chunk;return strlen($chunk);}
]);
$ok=curl_exec($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch); $list=$ok===true?json_decode($raw,true):null;
if($http!==200||!is_array($list))gsc_done('خواندن شناسه‌های حساب گوگل ناموفق بود.');
$uid=(int)$u['id'];
$prop=trim((string)tenant_setting_get($pdo,$uid,'gsc_property'));
$type=tenant_setting_get($pdo,$uid,'gsc_property_type','url-prefix');
$entries=is_array($list['siteEntry']??null)?$list['siteEntry']:[];
$allowed=['siteOwner','siteFullUser'];
$matched='';
$normalizeشناسه=function(string $url): string {
 $p=parse_url(trim($url));if(!is_array($p)||empty($p['host']))return '';
 $host=strtolower((string)$p['host']);$host=preg_replace('/^www\\./i','',$host);
 $path=(string)($p['path']??'/');$path='/'.trim($path,'/');
 if($path==='/')$path='/';
 return $host.$path;
};
if($type==='domain'){
 $target='sc-domain:'.preg_replace('#^https?://#i','',rtrim($prop,'/'));
 foreach($entries as $entry)if(is_array($entry)&&($entry['siteUrl']??'')===$target&&in_array($entry['permissionLevel']??'',$allowed,true)){$matched=$target;break;}
}else{
 foreach($entries as $entry){if(!is_array($entry)||!in_array($entry['permissionLevel']??'',$allowed,true))continue;$entryUrl=(string)($entry['siteUrl']??'');if($entryUrl===$prop){$matched=$entryUrl;break;}}
}
if($matched===''){
 $entered=(string)tenant_setting_get($pdo,$uid,'seo_site_url');$available=[];$sameHost=[];
 foreach($entries as $entry){if(!is_array($entry)||!in_array($entry['permissionLevel']??'',$allowed,true))continue;$candidate=(string)($entry['siteUrl']??'');if($candidate==='')continue;$available[]=$candidate;$a=parse_url($entered);$b=parse_url($candidate);if(is_array($a)&&is_array($b)&&strtolower((string)($a['host']??''))===strtolower((string)($b['host']??'')))$sameHost[]=$candidate;}
 $detail=$sameHost?' شناسه دقیق کنسول: '.implode('، ',$sameHost):($available?' شناسه‌های قابل دسترس: '.implode('، ',array_slice($available,0,8)):'');
 gsc_done('آدرس واردشده: '.$entered.' — با شناسه کنسول دقیقاً یکسان نیست. آدرس را عیناً مطابق کنسول وارد کنید؛ http/https، www و / انتهایی باید یکسان باشد.'.$detail);
}
if($type!=='domain'&&$matched!==$prop){
 tenant_setting_set($pdo,$uid,'gsc_property',$matched);
 tenant_setting_set($pdo,$uid,'gsc_property_type','url-prefix');
}
try{tenant_setting_set($pdo,$uid,'gsc_connected','1'); tenant_setting_set($pdo,$uid,'gsc_connected_at',date(DATE_ATOM));}catch(Throwable $e){error_log('[GSC OAuth] '.$e->getMessage());gsc_done('ذخیره وضعیت اتصال گوگل کنسول ناموفق بود.');}
gsc_done('اتصال گوگل کنسول با موفقیت برقرار شد.');
