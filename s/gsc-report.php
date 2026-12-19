<?php
declare(strict_types=1);
ob_start();
require_once __DIR__.'/app/bootstrap.php';
require_once __DIR__.'/app/auth.php';
require_once __DIR__.'/app/security.php';
require_once __DIR__.'/app/tenant_settings.php';
header('Content-Type: application/json; charset=utf-8');
function gsc_json(int $status,array $data): void { if(ob_get_level()>0)ob_clean();http_response_code($status);header('Content-Type: application/json; charset=utf-8');echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit; }
if(!$pdo instanceof PDO)gsc_json(503,['error'=>'ارتباط با پایگاه داده برقرار نیست.']);
auth_ensure_schema($pdo);$user=auth_current_user($pdo);
if(!$user)gsc_json(403,['error'=>'دسترسی مجاز نیست.']);
if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'||!csrf_is_valid($_POST['csrf_token']??null))gsc_json(419,['error'=>'درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید.']);
$isAdmin=($user['role']??'')==='admin';$uid=$isAdmin?filter_var($_POST['user_id']??null,FILTER_VALIDATE_INT):(int)$user['id'];
if(!$uid||$uid<1)gsc_json(422,['error'=>'شناسه کاربر معتبر نیست.']);
if($isAdmin){$target=$pdo->prepare("SELECT id FROM users WHERE id=:id AND role='user' LIMIT 1");$target->execute(['id'=>$uid]);if(!$target->fetchColumn())gsc_json(404,['error'=>'کاربر موردنظر پیدا نشد.']);}elseif((int)$uid!==(int)$user['id'])gsc_json(403,['error'=>'دسترسی مجاز نیست.']);
if(tenant_setting_get($pdo,$uid,'gsc_connected')!=='1')gsc_json(409,['error'=>'ابتدا گوگل کنسول را متصل کنید.']);
$config=require __DIR__.'/config/google-search-console.php';
$client=(string)($config['client_id']??'');$secret=(string)($config['client_secret']??'');
$refresh=tenant_setting_get($pdo,$uid,'gsc_refresh_token');
$access=tenant_setting_get($pdo,$uid,'gsc_access_token');
$expires=(int)tenant_setting_get($pdo,$uid,'gsc_token_expires_at','0');
if($refresh!==''&&($access===''||$expires<time()+90)){
 try{$tokenResolve=gsc_google_api_resolve('oauth2.googleapis.com');}catch(Throwable $e){gsc_json(502,['error'=>'بررسی امن اتصال گوگل ناموفق بود.']);}
  $ch=curl_init('https://oauth2.googleapis.com/token');
 $raw='';$maxTokenResponseBytes=1048576;
 curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query(['client_id'=>$client,'client_secret'=>$secret,'refresh_token'=>$refresh,'grant_type'=>'refresh_token']),CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RESOLVE=>$tokenResolve,CURLOPT_MAXFILESIZE=>$maxTokenResponseBytes,CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$raw,$maxTokenResponseBytes){$length=strlen($chunk);if(strlen($raw)+$length>$maxTokenResponseBytes)return 0;$raw.=$chunk;return $length;}]);
 $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);$data=$ok===true?json_decode($raw,true):null;
 if($status!==200||!is_array($data)||empty($data['access_token']))gsc_json(401,['error'=>'تمدید دسترسی گوگل ناموفق بود؛ اتصال را دوباره برقرار کنید.']);
 $access=(string)$data['access_token'];tenant_setting_set($pdo,$uid,'gsc_access_token',$access);tenant_setting_set($pdo,$uid,'gsc_token_expires_at',(string)(time()+(int)($data['expires_in']??3600)));
}
if($access==='')gsc_json(401,['error'=>'توکن دسترسی موجود نیست؛ اتصال گوگل را دوباره برقرار کنید.']);
$property=trim((string)tenant_setting_get($pdo,$uid,'gsc_property'));$type=tenant_setting_get($pdo,$uid,'gsc_property_type','url-prefix');
if($property==='')gsc_json(409,['error'=>'آدرس شناسه ذخیره‌شده خالی است؛ اتصال گوگل را دوباره انجام دهید.']);
// Re-check the live Google account permissions before any report request.
// Search Analytics reports require at least siteFullUser; restricted users are not accepted.
$sites=gsc_api('https://www.googleapis.com/webmasters/v3/sites',$access);
$siteEntries=is_array($sites['siteEntry']??null)?$sites['siteEntry']:[];
$usable=[];
foreach($siteEntries as $entry){
 if(!is_array($entry)||!in_array($entry['permissionLevel']??'',['siteOwner','siteFullUser'],true))continue;
 $url=(string)($entry['siteUrl']??'');if($url!=='')$usable[$url]=true;
}
$site='';
if($type==='domain'){
 $candidate=str_starts_with($property,'sc-domain:')?$property:'sc-domain:'.preg_replace('#^https?://#i','',rtrim($property,'/'));
 if(isset($usable[$candidate]))$site=$candidate;
}else{
 if(isset($usable[$property]))$site=$property;
}
if($site===''){
 $entered=(string)tenant_setting_get($pdo,$uid,'seo_site_url');$available=array_keys($usable);$sameHost=[];
 foreach($available as $candidate){$a=parse_url($entered);$b=parse_url($candidate);if(is_array($a)&&is_array($b)&&strtolower((string)($a['host']??''))===strtolower((string)($b['host']??'')))$sameHost[]=$candidate;}
 $detail=$sameHost?' شناسه دقیق کنسول: '.implode('، ',$sameHost):($available?' شناسه‌های قابل دسترس: '.implode('، ',array_slice($available,0,8)):'');
 gsc_json(403,['error'=>'آدرس واردشده: '.$entered.' — با شناسه کنسول دقیقاً یکسان نیست. آدرس را عیناً مطابق کنسول وارد کنید؛ http/https، www و / انتهایی باید یکسان باشد.'.$detail]);
}
if($type!=='domain'&&$site!==$property){tenant_setting_set($pdo,$uid,'gsc_property',$site);tenant_setting_set($pdo,$uid,'gsc_property_type','url-prefix');}
$property=$site;
function gsc_google_api_resolve(string $host): array {
 $host=strtolower($host);
 if(!in_array($host,['oauth2.googleapis.com','www.googleapis.com','searchconsole.googleapis.com'],true))throw new RuntimeException('میزبان Google API مجاز نیست.');
 $records=@dns_get_record($host,DNS_A|DNS_AAAA);$resolve=[];
 foreach(is_array($records)?$records:[] as $record){
  $ip=(string)($record['ip']??$record['ipv6']??'');if($ip==='')continue;$packed=@inet_pton($ip);
  if($packed===false||(strlen($packed)===16&&substr($packed,0,12)===str_repeat("\0",10)."\xff\xff"))throw new RuntimeException('نشانی IP سرویس گوگل معتبر نیست.');
  $flags=(strlen($packed)===16?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE;
  if(!filter_var($ip,FILTER_VALIDATE_IP,$flags))throw new RuntimeException('سرویس گوگل به IP خصوصی یا رزروشده متصل است.');
  $resolve[]=$host.':443:'.(strlen($packed)===16?'['.$ip.']':$ip);
 }
 $resolve=array_values(array_unique($resolve));if(!$resolve)throw new RuntimeException('IP عمومی سرویس گوگل قابل تأیید نیست.');
 return $resolve;
}
function gsc_api(string $url,string $access,?array $body=null): array {
 $apiParts=parse_url($url);$resolve=gsc_google_api_resolve((string)($apiParts['host']??''));$ch=curl_init($url);$raw='';$maxResponseBytes=5*1024*1024;$opts=[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>25,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RESOLVE=>$resolve,CURLOPT_MAXFILESIZE=>$maxResponseBytes,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$access,'Accept: application/json'],CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$raw,$maxResponseBytes){$length=strlen($chunk);if(strlen($raw)+$length>$maxResponseBytes)return 0;$raw.=$chunk;return $length;}];
 if($body!==null){$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=json_encode($body);$opts[CURLOPT_HTTPHEADER][]='Content-Type: application/json';}
 curl_setopt_array($ch,$opts);$ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$curlError=curl_error($ch);curl_close($ch);$data=$ok===true?json_decode($raw,true):null;
 if($status<200||$status>=300||!is_array($data)){
  $message=is_array($data)?(string)($data['error']['message']??''):'';
  if($message==='')$message=$curlError!==''?'Google API request failed: '.$curlError:'Google API HTTP '.$status;
  throw new RuntimeException($message.' (HTTP '.$status.')');
 }
 return $data;
}

function gsc_api_multi(array $requests,string $access): array {
 $multi=curl_multi_init();$handles=[];$buffers=[];$maxResponseBytes=5*1024*1024;
 foreach($requests as $index=>$request){$apiParts=parse_url((string)$request['url']);$resolve=gsc_google_api_resolve((string)($apiParts['host']??''));$ch=curl_init($request['url']);$buffers[$index]='';$opts=[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>25,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RESOLVE=>$resolve,CURLOPT_MAXFILESIZE=>$maxResponseBytes,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$access,'Accept: application/json'],CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($request['body']),CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$buffers,$index,$maxResponseBytes){$length=strlen($chunk);if(strlen($buffers[$index])+$length>$maxResponseBytes)return 0;$buffers[$index].=$chunk;return $length;}];$opts[CURLOPT_HTTPHEADER][]='Content-Type: application/json';curl_setopt_array($ch,$opts);curl_multi_add_handle($multi,$ch);$handles[$index]=$ch;}
 do{$status=curl_multi_exec($multi,$running);if($running)curl_multi_select($multi,0.5);}while($running&&$status===CURLM_OK);
 $results=[];foreach($handles as $index=>$ch){$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$data=json_decode($buffers[$index],true);if($http<200||$http>=300||!is_array($data)){$message=is_array($data)?(string)($data['error']['message']??'Google API HTTP '.$http):'Google API response invalid or exceeded size limit (HTTP '.$http.')';$results[$index]=['__error'=>$message];}else $results[$index]=$data;curl_multi_remove_handle($multi,$ch);curl_close($ch);}curl_multi_close($multi);return $results;
}
function gsc_normalize_host(string $host): string {
 $host=strtolower(rtrim(trim($host),'.'));
 if (strlen($host) > 2 && $host[0] === '[' && substr($host, -1) === ']') $host = substr($host, 1, -1);
 return preg_replace('/^www\\./i','',$host);
}

/**
 * Validate a site URL and pin its request to public IPv4/IPv6 addresses.
 * Redirects are deliberately not followed by callers.
 */
function gsc_safe_site_resolve(string $url, string $expectedHost): array {
 $parts=parse_url($url);
 if(!is_array($parts))throw new RuntimeException('آدرس سایت معتبر نیست.');
 $scheme=strtolower((string)($parts['scheme']??''));
 $rawHost=strtolower((string)($parts['host']??''));$rawExpectedHost=strtolower(trim($expectedHost));
 if($rawHost!==rtrim($rawHost,'.')||$rawExpectedHost!==rtrim($rawExpectedHost,'.'))throw new RuntimeException('نام دامنه دارای نقطه پایانی مجاز نیست.');
 $host=$rawHost;
 $port=(int)($parts['port']??($scheme==='https'?443:80));
 if(!in_array($scheme,['http','https'],true)||$host===''||$port!==($scheme==='https'?443:80)
  ||isset($parts['user'])||isset($parts['pass'])||gsc_normalize_host($host)!==gsc_normalize_host($expectedHost)
  ||$host==='localhost'||str_ends_with($host,'.localhost')||str_ends_with($host,'.local')) {
  throw new RuntimeException('مقصد درخواست با دامنه سایت مطابقت ندارد.');
 }
 if(filter_var($host,FILTER_VALIDATE_IP)){
  $packed=@inet_pton($host);
  if($packed===false||(strlen($packed)===16&&substr($packed,0,12)===str_repeat("\\0",10)."\\xff\\xff"))throw new RuntimeException('آدرس IP خصوصی یا رزروشده مجاز نیست.');
  $flags=(strlen($packed)===16?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE;
  if(!filter_var($host,FILTER_VALIDATE_IP,$flags))throw new RuntimeException('آدرس IP خصوصی یا رزروشده مجاز نیست.');
  return [];
 }
 if(preg_match('/[^a-z0-9.-]/',$host)||strpos($host,'.')===false)
  throw new RuntimeException('نام دامنه مقصد معتبر نیست.');
 $records=@dns_get_record($host,DNS_A|DNS_AAAA);$ips=[];
 foreach(is_array($records)?$records:[] as $record){
  $ip=(string)($record['ip']??$record['ipv6']??'');if($ip==='')continue;
  $packed=@inet_pton($ip);
  if($packed===false||(strlen($packed)===16&&substr($packed,0,12)===str_repeat("\\0",10)."\\xff\\xff"))throw new RuntimeException('دامنه سایت به IP خصوصی یا رزروشده متصل است.');
  $flags=(strlen($packed)===16?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE;
  if(!filter_var($ip,FILTER_VALIDATE_IP,$flags))throw new RuntimeException('دامنه سایت به IP خصوصی یا رزروشده متصل است.');
  $ips[]=$ip;
 }
 $ips=array_values(array_unique($ips));
 if(!$ips)throw new RuntimeException('IP عمومی دامنه سایت قابل تأیید نیست.');
 return array_map(static function($ip)use($host,$port){$address=strpos($ip,':')!==false?'['.$ip.']':$ip;return $host.':'.$port.':'.$address;},$ips);
}
function gsc_sitemap_urls(array $sitemaps,string $host): array {
 $host=gsc_normalize_host($host);$queue=[];$seenMaps=[];$seenUrls=[];$errors=[];$maxMaps=150;$maxUrls=2000;
 foreach($sitemaps as $item){$url=trim((string)($item['path']??''));if($url!=='')$queue[]=$url;}
 while($queue&&count($seenMaps)<$maxMaps&&count($seenUrls)<$maxUrls){
  $map=array_shift($queue);if(isset($seenMaps[$map]))continue;$seenMaps[$map]=true;
  $parts=parse_url($map);
  if(!$parts||gsc_normalize_host((string)($parts['host']??''))!==$host||!in_array(strtolower((string)($parts['scheme']??'')),['http','https'],true))continue;
  try{$resolve=gsc_safe_site_resolve($map,$host);}catch(Throwable $e){$errors[]=['sitemap'=>$map,'http'=>0,'error'=>$e->getMessage()];continue;}
  $ch=curl_init($map);$xml='';$maxSitemapBytes=10*1024*1024;
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_TIMEOUT=>15,CURLOPT_MAXFILESIZE=>$maxSitemapBytes,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_RESOLVE=>$resolve,CURLOPT_ENCODING=>'',CURLOPT_HTTPHEADER=>['Accept: application/xml,text/xml,*/*'],CURLOPT_USERAGENT=>'KavehAI-SearchConsole-Report/1.1',CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$xml,$maxSitemapBytes){$length=strlen($chunk);if(strlen($xml)+$length>$maxSitemapBytes)return 0;$xml.=$chunk;return $length;}]);
  $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$error=curl_error($ch);curl_close($ch);
  if($ok!==true||$status<200||$status>=300){$errors[]=['sitemap'=>$map,'http'=>$status,'error'=>$error!==''?$error:'HTTP '.$status];continue;}
  if(substr($xml,0,2)==="\x1f\x8b"){$decoded=@gzdecode($xml, 10485760);if(is_string($decoded)&&strlen($decoded)<=10485760)$xml=$decoded;else{$errors[]=['sitemap'=>$map,'http'=>$status,'error'=>'حجم sitemap فشرده یا بازشده بیش از حد مجاز است.'];continue;}}
  libxml_use_internal_errors(true);$doc=simplexml_load_string($xml,'SimpleXMLElement',LIBXML_NONET|LIBXML_NOCDATA);libxml_clear_errors();
  $locs=[];
  if($doc){$found=$doc->xpath('//*[local-name()="loc"]');if(is_array($found))$locs=$found;}
  if(!$locs&&preg_match_all('~<loc[^>]*>(.*?)</loc>~is',$xml,$matches))foreach($matches[1] as $value)$locs[]=html_entity_decode(strip_tags($value),ENT_QUOTES|ENT_XML1,'UTF-8');
  if(!$locs){$errors[]=['sitemap'=>$map,'http'=>$status,'error'=>'ساختار XML فاقد loc معتبر است.'];continue;}
  foreach($locs as $loc){
   $value=trim((string)$loc);if($value==='')continue;$child=parse_url($value);
   if(!$child||gsc_normalize_host((string)($child['host']??''))!==$host||!in_array(strtolower((string)($child['scheme']??'')),['http','https'],true))continue;
   if(preg_match('/\.xml(?:\.gz)?$/i',(string)($child['path']??''))){
    if(!isset($seenMaps[$value])&&!in_array($value,$queue,true)&&count($queue)+count($seenMaps)<$maxMaps)$queue[]=$value;
    continue;
   }
   $seenUrls[$value]=true;if(count($seenUrls)>=$maxUrls)break;
  }
 }
 return ['urls'=>array_keys($seenUrls),'errors'=>$errors,'sitemaps_read'=>count($seenMaps)];
}
function gsc_inspect_url(string $url,string $site,string $access): array {
 return gsc_api('https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',$access,['inspectionUrl'=>$url,'siteUrl'=>$site,'languageCode'=>'fa']);
}

function gsc_analytics_all(string $site,string $access,string $start,string $end,array $dimensions,int $maxRows=10): array {
 $limit=10;
 $page=gsc_api('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/searchAnalytics/query',$access,['startDate'=>$start,'endDate'=>$end,'dimensions'=>$dimensions,'rowLimit'=>$limit,'startRow'=>0]);
 $rows=is_array($page['rows']??null)?$page['rows']:[];
 $total=isset($page['rowCount'])?(int)$page['rowCount']:count($rows);
 return ['rows'=>$rows,'truncated'=>$total>count($rows),'rowCount'=>$total];
}
function gsc_inspect_many(array $urls,string $site,string $access,int $concurrency=10): array {
 $results=[];$errors=[];$pending=array_values($urls);$endpoint='https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';$maxResponseBytes=2*1024*1024;
 while($pending){
  $resolve=gsc_google_api_resolve('searchconsole.googleapis.com');$batch=array_splice($pending,0,$concurrency);$multi=curl_multi_init();$handles=[];$buffers=[];
  foreach($batch as $index=>$url){$ch=curl_init($endpoint);$buffers[$index]='';$payload=json_encode(['inspectionUrl'=>$url,'siteUrl'=>$site,'languageCode'=>'fa']);curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$payload,CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>25,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RESOLVE=>$resolve,CURLOPT_MAXFILESIZE=>$maxResponseBytes,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$access,'Accept: application/json','Content-Type: application/json'],CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$buffers,$index,$maxResponseBytes){$length=strlen($chunk);if(strlen($buffers[$index])+$length>$maxResponseBytes)return 0;$buffers[$index].=$chunk;return $length;}]);curl_multi_add_handle($multi,$ch);$handles[$index]=['handle'=>$ch,'url'=>$url];}
  do{$status=curl_multi_exec($multi,$running);if($running)curl_multi_select($multi,1.0);}while($running&&$status===CURLM_OK);
  foreach($handles as $index=>$item){$ch=$item['handle'];$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$data=json_decode($buffers[$index],true);if($http>=200&&$http<300&&is_array($data))$results[$item['url']]=$data;else{$message=is_array($data)?(string)($data['error']['message']??'Google API HTTP '.$http):'Google API response invalid or exceeded size limit (HTTP '.$http.')';$errors[]=['url'=>$item['url'],'error'=>mb_substr($message,0,300)];}curl_multi_remove_handle($multi,$ch);curl_close($ch);}
  curl_multi_close($multi);
 }
 return ['results'=>$results,'errors'=>$errors];
}

function gsc_page_titles(array $urls,string $expectedHost): array {
 $titles=[];$multi=curl_multi_init();$handles=[];$buffers=[];$maxResponseBytes=1048576;
 foreach(array_values(array_unique($urls)) as $url){
  try{$resolve=gsc_safe_site_resolve($url,$expectedHost);}catch(Throwable $e){continue;}
  $ch=curl_init($url);$buffers[$url]='';
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>8,CURLOPT_MAXFILESIZE=>$maxResponseBytes,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_RESOLVE=>$resolve,CURLOPT_ENCODING=>'',CURLOPT_RANGE=>'0-262143',CURLOPT_HTTPHEADER=>['Accept: text/html,application/xhtml+xml'],CURLOPT_USERAGENT=>'Mozilla/5.0 (compatible; KavehAI-PageTitle/1.0)',CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$buffers,$url,$maxResponseBytes){$length=strlen($chunk);if(strlen($buffers[$url])+$length>$maxResponseBytes)return 0;$buffers[$url].=$chunk;return $length;}]);
  curl_multi_add_handle($multi,$ch);$handles[(int)$ch]=['handle'=>$ch,'url'=>$url];
 }
 do{$status=curl_multi_exec($multi,$running);if($running)curl_multi_select($multi,0.5);}while($running&&$status===CURLM_OK);
 foreach($handles as $item){
  $ch=$item['handle'];$html=$buffers[$item['url']]??'';
  if(is_string($html)&&preg_match('~<title[^>]*>(.*?)</title>~is',$html,$match)){
   $title=trim(html_entity_decode(strip_tags($match[1]),ENT_QUOTES|ENT_HTML5,'UTF-8'));
   if($title!=='')$titles[$item['url']]=$title;
  }
  curl_multi_remove_handle($multi,$ch);curl_close($ch);
 }
 curl_multi_close($multi);
 return $titles;
}

try{
 $end=new DateTimeImmutable('yesterday');$start=$end->modify('-59 days');
 $queryUrl='https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/searchAnalytics/query';
 $dateStart=$start->format('Y-m-d');$dateEnd=$end->format('Y-m-d');
 $gscRequests=[
  ['url'=>$queryUrl,'body'=>['startDate'=>$dateStart,'endDate'=>$dateEnd,'dimensions'=>['date'],'rowLimit'=>60]],
  ['url'=>$queryUrl,'body'=>['startDate'=>$dateStart,'endDate'=>$dateEnd,'dimensions'=>['page'],'rowLimit'=>35,'startRow'=>0]],
  ['url'=>$queryUrl,'body'=>['startDate'=>$dateStart,'endDate'=>$dateEnd,'dimensions'=>['query'],'rowLimit'=>35,'startRow'=>0]],
  ['url'=>$queryUrl,'body'=>['startDate'=>$dateStart,'endDate'=>$dateEnd,'dimensions'=>['searchAppearance'],'rowLimit'=>35,'startRow'=>0]],
  ['url'=>$queryUrl,'body'=>['startDate'=>$dateStart,'endDate'=>$dateEnd,'dimensions'=>['page','query'],'rowLimit'=>35,'startRow'=>0]],
  ['url'=>$queryUrl,'body'=>['startDate'=>$dateStart,'endDate'=>$dateEnd,'rowLimit'=>1]]
 ];
 $gscResults=gsc_api_multi($gscRequests,$access);
 foreach($gscResults as $result)if(isset($result['__error']))throw new RuntimeException($result['__error']);
 [$analytics,$pages,$queries,$searchAppearances,$pageQueries,$totalsData]=$gscResults;
 $pageRows=is_array($pages['rows']??null)?$pages['rows']:[];
 $pageUrls=array_slice(array_values(array_filter(array_map(static fn($row)=>(string)($row['keys'][0]??''),$pageRows))),0,10);
 $pageHost=(string)(parse_url($site,PHP_URL_HOST)?:preg_replace('/^sc-domain:/i','',$site));
 $pageTitles=gsc_page_titles($pageUrls,$pageHost);
 foreach($pageRows as &$pageRow){$pageUrl=(string)($pageRow['keys'][0]??'');if(isset($pageTitles[$pageUrl]))$pageRow['pageTitle']=$pageTitles[$pageUrl];}
 unset($pageRow);
 $totalsRow=$totalsData['rows'][0]??[];
 $totals=['clicks'=>(float)($totalsRow['clicks']??0),'impressions'=>(float)($totalsRow['impressions']??0),'ctr'=>(float)($totalsRow['ctr']??0)*100,'position'=>(float)($totalsRow['position']??0)];

 $indexing=['inspections'=>[],'errors'=>[],'discovered_urls'=>0,'checked_urls'=>0];
 $cleanSitemaps=[];
 $report=['period'=>['start'=>$start->format('Y-m-d'),'end'=>$end->format('Y-m-d')],'totals'=>$totals,'daily'=>$analytics['rows']??[],'pages'=>$pages['rows']??[],'queries'=>$queries['rows']??[],'analytics_breakdowns'=>['search_appearances'=>$searchAppearances['rows']??[],'page_queries'=>$pageQueries['rows']??[]],'analytics_limits'=>['pages_truncated'=>$pages['truncated']??false,'pages_rows'=>$pages['rowCount']??0,'queries_truncated'=>$queries['truncated']??false,'queries_rows'=>$queries['rowCount']??0,'page_queries_truncated'=>$pageQueries['truncated']??false,'page_queries_rows'=>$pageQueries['rowCount']??0],'sitemaps'=>$cleanSitemaps,'indexing'=>$indexing];
 tenant_setting_set($pdo,$uid,'gsc_last_report',json_encode($report,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
 tenant_setting_set($pdo,$uid,'gsc_last_report_at',date(DATE_ATOM));
 gsc_json(200,$report);
}catch(Throwable $e){$errorId=bin2hex(random_bytes(8));error_log('[GSC reports]['.$errorId.'] '.$e->getMessage());gsc_json(502,['error'=>'دریافت گزارش گوگل کنسول ناموفق بود. شناسه پیگیری: '.$errorId]);}