<?php
declare(strict_types=1);
ob_start();
require_once __DIR__.'/app/bootstrap.php';
require_once __DIR__.'/app/auth.php';
require_once __DIR__.'/app/security.php';
require_once __DIR__.'/app/tenant_settings.php';
header('Content-Type: application/json; charset=utf-8');
function ga_json(int $status,array $data): void { if(ob_get_level()>0)ob_clean();http_response_code($status);header('Content-Type: application/json; charset=utf-8');echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit; }
if(!$pdo instanceof PDO)ga_json(503,['error'=>'ارتباط با پایگاه داده برقرار نیست.']);
auth_ensure_schema($pdo);$user=auth_current_user($pdo);
if(!$user)ga_json(403,['error'=>'دسترسی مجاز نیست.']);
if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'||!csrf_is_valid($_POST['csrf_token']??null))ga_json(419,['error'=>'درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید.']);
$isAdmin=($user['role']??'')==='admin';$uid=$isAdmin?filter_var($_POST['user_id']??null,FILTER_VALIDATE_INT):(int)$user['id'];if(!$uid||$uid<1)ga_json(422,['error'=>'شناسه کاربر معتبر نیست.']);if($isAdmin){$target=$pdo->prepare("SELECT id FROM users WHERE id=:id AND role='user' LIMIT 1");$target->execute(['id'=>$uid]);if(!$target->fetchColumn())ga_json(404,['error'=>'کاربر موردنظر پیدا نشد.']);}elseif((int)$uid!==(int)$user['id'])ga_json(403,['error'=>'دسترسی مجاز نیست.']);$siteUrl=trim((string)tenant_setting_get($pdo,$uid,'seo_site_url'));if($siteUrl==='')$siteUrl=trim((string)tenant_setting_get($pdo,$uid,'wp_site_url'));$config=require __DIR__.'/config/google-search-console.php';
$client=(string)($config['client_id']??'');$secret=(string)($config['client_secret']??'');
$refresh=tenant_setting_get($pdo,$uid,'gsc_refresh_token');$access=tenant_setting_get($pdo,$uid,'gsc_access_token');$expires=(int)tenant_setting_get($pdo,$uid,'gsc_token_expires_at','0');
if($refresh!==''&&($access===''||$expires<time()+90)){
 $response='';$maxResponseBytes=1048576;
 try{$tokenResolve=ga_google_api_resolve('oauth2.googleapis.com');}catch(Throwable $e){ga_json(502,['error'=>'بررسی امن اتصال گوگل ناموفق بود.']);}$ch=curl_init('https://oauth2.googleapis.com/token');curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query(['client_id'=>$client,'client_secret'=>$secret,'refresh_token'=>$refresh,'grant_type'=>'refresh_token']),CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RESOLVE=>$tokenResolve,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_MAXFILESIZE=>$maxResponseBytes,CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$response,$maxResponseBytes){if(strlen($response)+strlen($chunk)>$maxResponseBytes)return 0;$response.=$chunk;return strlen($chunk);}]);$ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);$token=$ok===true?json_decode($response,true):null;
 if($status!==200||!is_array($token)||empty($token['access_token']))ga_json(401,['error'=>'تمدید دسترسی گوگل ناموفق بود؛ اتصال گوگل را دوباره برقرار کنید.']);
 $access=(string)$token['access_token'];tenant_setting_set($pdo,$uid,'gsc_access_token',$access);tenant_setting_set($pdo,$uid,'gsc_token_expires_at',(string)(time()+(int)($token['expires_in']??3600)));
}
if($access==='')ga_json(401,['error'=>'ابتدا گوگل را متصل کنید.']);
function ga_google_api_resolve(string $host): array {
 $host=strtolower($host);
 if(!in_array($host,['oauth2.googleapis.com','analyticsadmin.googleapis.com','analyticsdata.googleapis.com'],true))throw new RuntimeException('میزبان Google API مجاز نیست.');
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
function ga_api(string $url,string $access,?array $body=null): array {
 $parts=parse_url($url);
 if(!is_array($parts)||strtolower((string)($parts['scheme']??''))!=='https'||(int)($parts['port']??443)!==443||isset($parts['user'])||isset($parts['pass'])||($parts['host']??'')!==rtrim((string)($parts['host']??''),'.'))throw new RuntimeException('Google API فقط از HTTPS معتبر قابل دسترسی است.');
 $resolve=ga_google_api_resolve((string)$parts['host']);
 $response='';$maxResponseBytes=5*1024*1024;
 $ch=curl_init($url);$opts=[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>35,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RESOLVE=>$resolve,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_MAXFILESIZE=>$maxResponseBytes,CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$response,$maxResponseBytes){if(strlen($response)+strlen($chunk)>$maxResponseBytes)return 0;$response.=$chunk;return strlen($chunk);},CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$access,'Accept: application/json']];
 if($body!==null){$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=json_encode($body);$opts[CURLOPT_HTTPHEADER][]='Content-Type: application/json';}
 curl_setopt_array($ch,$opts);$ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$curlError=curl_error($ch);curl_close($ch);$data=$ok===true?json_decode($response,true):null;
 if($ok!==true)throw new RuntimeException('اتصال Google API ناموفق بود: '.($curlError!==''?$curlError:'پاسخ نامعتبر یا بیش از حد مجاز.'));
 if($status<200||$status>=300||!is_array($data)){$message=is_array($data)?(string)($data['error']['message']??'Google API HTTP '.$status):'Google API HTTP '.$status;throw new RuntimeException($message);}
 return $data;
}
function ga_api_multi(array $requests,string $access): array {
 $multi=curl_multi_init();$handles=[];$buffers=[];$maxResponseBytes=5*1024*1024;
 foreach($requests as $index=>$request){
  if(!str_starts_with((string)$request['url'],'https://')){$handles[$index]=['error'=>'Google API فقط از HTTPS قابل دسترسی است.'];continue;}
  $parts=parse_url((string)$request['url']);$resolve=ga_google_api_resolve((string)($parts['host']??''));$buffers[$index]='';$ch=curl_init($request['url']);$opts=[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>35,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RESOLVE=>$resolve,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_MAXFILESIZE=>$maxResponseBytes,CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$buffers,$index,$maxResponseBytes){if(strlen($buffers[$index])+strlen($chunk)>$maxResponseBytes)return 0;$buffers[$index].=$chunk;return strlen($chunk);},CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$access,'Accept: application/json']];
  if(isset($request['body'])){$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=json_encode($request['body']);$opts[CURLOPT_HTTPHEADER][]='Content-Type: application/json';}
  curl_setopt_array($ch,$opts);curl_multi_add_handle($multi,$ch);$handles[$index]=$ch;
 }
 do{$status=curl_multi_exec($multi,$running);if($running)curl_multi_select($multi,0.5);}while($running&&$status===CURLM_OK);
 $results=[];
 foreach($handles as $index=>$ch){
  if(is_array($ch)&&isset($ch['error'])){$results[$index]=['__error'=>$ch['error']];continue;}
  $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$ok=curl_errno($ch)===0;$data=$ok?json_decode($buffers[$index],true):null;
  if($http<200||$http>=300||!is_array($data)){$message=is_array($data)?(string)($data['error']['message']??'Google API HTTP '.$http):'Google API HTTP '.$http;$results[$index]=['__error'=>$message];}
  else $results[$index]=$data;
  curl_multi_remove_handle($multi,$ch);curl_close($ch);
 }
 curl_multi_close($multi);return $results;
}

function ga_normalize_host(string $host): string {
 $host=strtolower(rtrim(trim($host),'.'));
 if(strlen($host)>2&&$host[0]==='['&&substr($host,-1)===']')$host=substr($host,1,-1);
 return $host;
}
function ga_safe_page_resolve(string $url, string $expectedHost, string $expectedScheme, int $expectedPort): array {
 $parts=parse_url($url);
 if(!is_array($parts))throw new RuntimeException('آدرس صفحه معتبر نیست.');
 $scheme=strtolower((string)($parts['scheme']??''));$rawHost=(string)($parts['host']??'');$rawExpectedHost=trim($expectedHost);if($rawHost!==rtrim($rawHost,'.')||$rawExpectedHost!==rtrim($rawExpectedHost,'.'))throw new RuntimeException('نام دامنه دارای نقطه پایانی مجاز نیست.');$host=ga_normalize_host($rawHost);$expectedHost=ga_normalize_host($rawExpectedHost);
 $port=(int)($parts['port']??($scheme==='https'?443:80));
 if(!in_array($scheme,['http','https'],true)||$host===''||$host!==$expectedHost||$scheme!==$expectedScheme||$port!==$expectedPort||isset($parts['user'])||isset($parts['pass'])||$host==='localhost'||str_ends_with($host,'.localhost')||str_ends_with($host,'.local'))throw new RuntimeException('مقصد درخواست با مبدأ سایت یکسان نیست.');
 if(filter_var($host,FILTER_VALIDATE_IP)){
  if(!filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))throw new RuntimeException('IP خصوصی یا رزروشده مجاز نیست.');
  return [];
 }
 if(preg_match('/[^a-z0-9.-]/',$host)||strpos($host,'.')===false)throw new RuntimeException('نام دامنه سایت معتبر نیست.');
 $records=@dns_get_record($host,DNS_A|DNS_AAAA);$ips=[];
 foreach(is_array($records)?$records:[] as $record){$ip=(string)($record['ip']??$record['ipv6']??'');if($ip==='')continue;$packed=@inet_pton($ip);if($packed===false||(strlen($packed)===16&&substr($packed,0,12)===str_repeat("\0",10)."\xff\xff"))throw new RuntimeException('نشانی IP سایت معتبر نیست.');$ipFlags=(strlen($packed)===16?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE;if(!filter_var($ip,FILTER_VALIDATE_IP,$ipFlags))throw new RuntimeException('دامنه سایت به IP خصوصی یا رزروشده متصل است.');$ips[]=$ip;}
 $ips=array_values(array_unique($ips));if(!$ips)throw new RuntimeException('IP عمومی دامنه سایت قابل تأیید نیست.');
 return array_map(static function($ip)use($host,$port){$address=strpos($ip,':')!==false?'['.$ip.']':$ip;return $host.':'.$port.':'.$address;},$ips);
}
function ga_page_headings(array $paths,string $siteUrl): array {
 $base=parse_url($siteUrl);if(!is_array($base)||empty($base['host']))return [];
 $rawBaseHost=(string)$base['host'];if($rawBaseHost!==rtrim($rawBaseHost,'.'))return [];$host=ga_normalize_host($rawBaseHost);$scheme=strtolower((string)($base['scheme']??'https'));$port=(int)($base['port']??($scheme==='https'?443:80));if(!in_array($scheme,['http','https'],true)||$host===''||($scheme==='https'&&$port!==443)||($scheme==='http'&&$port!==80))return [];$urls=[];
 foreach(array_slice(array_unique($paths),0,20) as $path){
  $path=trim((string)$path);if($path==='')continue;
  if(preg_match('#^https?://#i',$path)){$url=$path;}
  else {$url=rtrim($siteUrl,'/').'/'.ltrim($path,'/');}
  try{ga_safe_page_resolve($url,$host,$scheme,$port);}catch(Throwable $e){continue;}
  $urls[$path]=$url;
 }
 if(!$urls)return [];
 $multi=curl_multi_init();$handles=[];$buffers=[];$maxResponseBytes=2*1024*1024;
 foreach($urls as $path=>$url){try{$resolve=ga_safe_page_resolve($url,$host,$scheme,$port);}catch(Throwable $e){continue;}$ch=curl_init($url);$buffers[$path]='';$opts=[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXFILESIZE=>$maxResponseBytes,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>7,CURLOPT_ENCODING=>'',CURLOPT_USERAGENT=>'KavehAI-GA4-PageTitle/1.0',CURLOPT_HTTPHEADER=>['Accept: text/html'],CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$buffers,$path,$maxResponseBytes){$length=strlen($chunk);if(strlen($buffers[$path])+$length>$maxResponseBytes)return 0;$buffers[$path].=$chunk;return $length;}];if($resolve)$opts[CURLOPT_RESOLVE]=$resolve;curl_setopt_array($ch,$opts);curl_multi_add_handle($multi,$ch);$handles[(int)$ch]=['handle'=>$ch,'path'=>$path];}
 do{$status=curl_multi_exec($multi,$running);if($running)curl_multi_select($multi,0.5);}while($running&&$status===CURLM_OK);
 $titles=[];
 foreach($handles as $item){$ch=$item['handle'];$html=$buffers[$item['path']]??'';$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);if($http>=200&&$http<300&&is_string($html)&&$html!==''){
  if(preg_match('~<h1\\\\b[^>]*>(.*?)</h1>~is',$html,$m)){$heading=html_entity_decode(strip_tags($m[1]),ENT_QUOTES|ENT_HTML5,'UTF-8');$heading=trim(preg_replace('/\\\\s+/u',' ',$heading));if($heading!=='')$titles[$item['path']]=$heading;}
 }curl_multi_remove_handle($multi,$ch);curl_close($ch);}
 curl_multi_close($multi);return $titles;
}
function ga_absolute_page_url(string $path,string $siteUrl): string {
 $base=parse_url($siteUrl);if(!is_array($base)||empty($base['host']))return '';
 if(preg_match('#^https?://#i',$path)){$p=parse_url($path);if(!is_array($p)||strtolower((string)($p['host']??''))!==strtolower((string)$base['host']))return '';return $path;}
 return rtrim($siteUrl,'/').'/'.ltrim($path,'/');
}
try{
 $action=(string)($_POST['action']??'properties');
 if($action==='properties_cached'){
  $raw=(string)tenant_setting_get($pdo,$uid,'ga4_properties','[]');$properties=json_decode($raw,true);if(!is_array($properties))$properties=[];$selected=(string)tenant_setting_get($pdo,$uid,'ga4_selected_property','');
  ga_json(200,['properties'=>$properties,'selected_property'=>$selected,'cached'=>true]);
 }
 if($action==='save_selection'){
  $propertyId=(string)($_POST['property_id']??'');$raw=(string)tenant_setting_get($pdo,$uid,'ga4_properties','[]');$properties=json_decode($raw,true);if(!is_array($properties))$properties=[];$allowed=false;foreach($properties as $p){if((string)($p['id']??'')===$propertyId){$allowed=true;break;}}
  if(!$allowed)ga_json(422,['error'=>'شناسه انتخاب‌شده معتبر نیست؛ فهرست را به‌روزرسانی کنید.']);tenant_setting_set($pdo,$uid,'ga4_selected_property',$propertyId);ga_json(200,['saved'=>true]);
 }
 if($action==='properties'){
  $properties=[];$pageToken='';do{$url='https://analyticsadmin.googleapis.com/v1beta/accountSummaries?pageSize=200'.($pageToken!==''?'&pageToken='.rawurlencode($pageToken):'');$data=ga_api($url,$access);foreach(($data['accountSummaries']??[]) as $account){foreach(($account['propertySummaries']??[]) as $p){$id=(string)($p['property']??'');if(preg_match('/properties\\/(\\d+)$/',$id,$m))$properties[]=['id'=>$m[1],'displayName'=>(string)($p['displayName']??''),'account'=>(string)($account['displayName']??''),'parent'=>(string)($account['name']??'')];}}$pageToken=(string)($data['nextPageToken']??'');}while($pageToken!==''&&count($properties)<2000);
  tenant_setting_set($pdo,$uid,'ga4_properties',json_encode($properties,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));$selected=(string)tenant_setting_get($pdo,$uid,'ga4_selected_property','');$selectedValid=false;foreach($properties as $p){if((string)$p['id']===$selected){$selectedValid=true;break;}}if(!$selectedValid&&count($properties)===1){$selected=(string)$properties[0]['id'];tenant_setting_set($pdo,$uid,'ga4_selected_property',$selected);}
  ga_json(200,['properties'=>$properties,'selected_property'=>$selected]);
 }
 if($action!=='report')ga_json(400,['error'=>'درخواست نامعتبر است.']);
 $propertyId=(string)($_POST['property_id']??tenant_setting_get($pdo,$uid,'ga4_selected_property',''));if(!preg_match('/^\\d{5,20}$/',$propertyId))ga_json(422,['error'=>'شناسه آنالیتیکس معتبر نیست.']);tenant_setting_set($pdo,$uid,'ga4_selected_property',$propertyId);
 $end=new DateTimeImmutable('yesterday');$start=$end->modify('-59 days');$period=['start'=>$start->format('Y-m-d'),'end'=>$end->format('Y-m-d')];
 $metrics=['totalUsers','activeUsers','newUsers','sessions','engagedSessions','engagementRate','bounceRate','screenPageViews','eventCount','keyEvents','averageSessionDuration','totalRevenue'];
 $runUrl='https://analyticsdata.googleapis.com/v1beta/properties/'.$propertyId.':runReport';
 $summaryChunks=array_chunk($metrics,10);$summaryRequests=[];
 foreach($summaryChunks as $metricChunk)$summaryRequests[]=['url'=>$runUrl,'body'=>['dateRanges'=>[['startDate'=>'59daysAgo','endDate'=>'yesterday']],'metrics'=>array_map(fn($name)=>['name'=>$name],$metricChunk),'limit'=>1]];
 $summaryParts=ga_api_multi($summaryRequests,$access);$summaryValues=[];
 foreach($summaryParts as $summaryPart){if(isset($summaryPart['__error']))throw new RuntimeException($summaryPart['__error']);$partHeaders=$summaryPart['metricHeaders']??[];$partValues=$summaryPart['rows'][0]['metricValues']??[];foreach($partHeaders as $i=>$header){$v=$partValues[$i]['value']??'0';$summaryValues[$header['name']]=is_numeric($v)?(float)$v:$v;}}
 $definitions=[
  'daily'=>[['date'],['totalUsers','sessions','screenPageViews','engagedSessions','eventCount']],
  'landing_pages'=>[['landingPage','pageTitle'],['sessions','totalUsers','engagedSessions','bounceRate','keyEvents','totalRevenue']],
  'channels'=>[['sessionDefaultChannelGroup'],['sessions','totalUsers','keyEvents','totalRevenue']],
  'sources'=>[['sessionSourceMedium'],['sessions','totalUsers','keyEvents','totalRevenue']],
  'cities'=>[['city'],['totalUsers','sessions','engagedSessions']],
  'browsers'=>[['browser'],['totalUsers','sessions']],
  'operating_systems'=>[['operatingSystem'],['totalUsers','sessions']],
  'events'=>[['eventName'],['eventCount','totalUsers','keyEvents','totalRevenue']]
 ];
 $reportRequests=[];$reportKeys=[];
 foreach($definitions as $key=>[$dimensions,$selectedMetrics]){
  $limit=$key==='daily'?60:35;$reportKeys[]=$key;
  $reportRequests[]=['url'=>$runUrl,'body'=>['dateRanges'=>[['startDate'=>'59daysAgo','endDate'=>'yesterday']],'dimensions'=>array_map(fn($name)=>['name'=>$name],$dimensions),'metrics'=>array_map(fn($name)=>['name'=>$name],$selectedMetrics),'limit'=>$limit,'offset'=>'0','orderBys'=>$key==='daily'?[['dimension'=>['dimensionName'=>'date'],'desc'=>false]]:[['metric'=>['metricName'=>$selectedMetrics[0]],'desc'=>true]]]];
 }
 $reportResults=ga_api_multi($reportRequests,$access);$reports=[];
 foreach($reportKeys as $index=>$key){
  $data=$reportResults[$index]??['__error'=>'پاسخی از گوگل دریافت نشد.'];$limit=$key==='daily'?60:35;
  if(isset($data['__error'])){$reports[$key]=['rows'=>[],'error'=>mb_substr($data['__error'],0,300)];continue;}
  $headers=array_map(fn($x)=>$x['name']??'', $data['dimensionHeaders']??[]);$metricHeaders=array_map(fn($x)=>$x['name']??'', $data['metricHeaders']??[]);$batch=is_array($data['rows']??null)?$data['rows']:[];$rows=[];
  foreach($batch as $row){$item=[];foreach($headers as $i=>$name)$item[$name]=$row['dimensionValues'][$i]['value']??'';foreach($metricHeaders as $i=>$name){$value=$row['metricValues'][$i]['value']??'0';$item[$name]=is_numeric($value)?(float)$value:$value;}$rows[]=$item;}
  $rowCount=(int)($data['rowCount']??count($rows));$reports[$key]=['rows'=>$rows,'rowCount'=>$rowCount,'truncated'=>$rowCount>count($rows),'limit'=>$limit];
 }
 if(!empty($reports['landing_pages']['rows'])){
  $landingRows=$reports['landing_pages']['rows'];
  $headingMap=ga_page_headings(array_map(fn($row)=>(string)($row['landingPage']??''),$landingRows),$siteUrl);
  foreach($reports['landing_pages']['rows'] as &$landingRow){
   $landingPath=(string)($landingRow['landingPage']??'');
   $landingRow['pageHeading']=$headingMap[$landingPath]??'';
  }
  unset($landingRow);
 }
 $report=['property_id'=>$propertyId,'site_url'=>$siteUrl,'period'=>$period,'summary'=>$summaryValues,'reports'=>$reports];
 tenant_setting_set($pdo,$uid,'ga4_last_report',json_encode($report,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));tenant_setting_set($pdo,$uid,'ga4_last_report_at',date(DATE_ATOM));
 $responseReport=$report;
 ga_json(200,$responseReport);
}catch(Throwable $e){error_log('[GA4 report] '.$e->getMessage());ga_json(502,['error'=>$e->getMessage()]);}
