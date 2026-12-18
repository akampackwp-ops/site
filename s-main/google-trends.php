<?php
declare(strict_types=1);
ob_start();
ini_set('display_errors','0');
error_reporting(E_ALL);
register_shutdown_function(static function(): void {
 $error=error_get_last();
 if(!$error||!in_array($error['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR],true))return;
 while(ob_get_level()>0)@ob_end_clean();
 error_log('[Google Trends PHP fatal] '.($error['message']??'unknown').' in '.($error['file']??'').' on line '.($error['line']??0));
 if(!headers_sent()){
  http_response_code(500);
  header('Content-Type: application/json; charset=utf-8');
 }
 echo json_encode(['success'=>false,'error'=>'خطای داخلی PHP در دریافت گوگل ترند رخ داد. جزئیات خطا در لاگ سرور ثبت شد.'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
});
require_once __DIR__.'/app/bootstrap.php';
require_once __DIR__.'/app/auth.php';
require_once __DIR__.'/app/security.php';
require_once __DIR__.'/app/tenant_settings.php';

header('Content-Type: application/json; charset=utf-8');
function trends_json(int $status,array $data): void {
 if(ob_get_level()>0)ob_clean();
 http_response_code($status);
 header('Content-Type: application/json; charset=utf-8');
 echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
 exit;
}
function trends_normalize(string $value): string {
 $value=html_entity_decode(strip_tags($value),ENT_QUOTES|ENT_HTML5,'UTF-8');
 $value=strtr($value,['ي'=>'ی','ك'=>'ک','ۀ'=>'ه','ة'=>'ه','‌'=>' ','ـ'=>'']);
 $value=mb_strtolower($value,'UTF-8');
 $value=preg_replace('/[^\p{L}\p{N}\s-]+/u',' ',$value)??$value;
 return trim(preg_replace('/\s+/u',' ',$value)??$value);
}
function trends_build_terms(array $profile): array {
 $terms=[];
 $keywords=trim((string)($profile['keywords']??''));
 if($keywords==='')return [];
 $decoded=json_decode($keywords,true);
 if(is_array($decoded)){
  $values=[];
  array_walk_recursive($decoded,function($value)use(&$values){if(is_scalar($value))$values[]=(string)$value;});
 }else{
  $values=preg_split('/[,،;؛|\n\r]+/u',$keywords)?:[];
 }
 foreach($values as $value){
  $term=trends_normalize((string)$value);
  $words=preg_split('/\s+/u',$term,-1,PREG_SPLIT_NO_EMPTY)?:[];
  if($term===''||mb_strlen($term,'UTF-8')<4||mb_strlen($term,'UTF-8')>100||count($words)<2||preg_match('/^\d+$/u',$term))continue;
  $terms[$term]??=['term'=>$term,'source'=>'کلیدواژه‌های ثبت‌شده'];
 }
 return array_slice(array_values($terms),0,100);
}
function trends_google_get(string $url): array {
 static $cookieFile=null;
 if($cookieFile===null){
  $cookieFile=tempnam(sys_get_temp_dir(),'gtrends_');
  if($cookieFile===false)$cookieFile='';
  elseif(!@chmod($cookieFile,0600)){$cookieFile='';}
  if($cookieFile!=='')register_shutdown_function(static function()use(&$cookieFile){if(is_string($cookieFile)&&$cookieFile!==''&&is_file($cookieFile))@unlink($cookieFile);});
 }
 $parts=parse_url($url);
 if(!is_array($parts)||strtolower((string)($parts['scheme']??''))!=='https'||strtolower((string)($parts['host']??''))!=='trends.google.com'||(int)($parts['port']??443)!==443||isset($parts['user'])||isset($parts['pass']))return [null,0,'آدرس سرویس Google Trends معتبر نیست.'];
 $resolve=[];
 $records=@dns_get_record('trends.google.com',DNS_A|DNS_AAAA);
 foreach(is_array($records)?$records:[] as $record){
  $ip=(string)($record['ip']??$record['ipv6']??'');
  if($ip==='')continue;
  $packed=@inet_pton($ip);if($packed===false||(strlen($packed)===16&&substr($packed,0,12)===str_repeat("\\0",10)."\\xff\\xff"))return [null,0,'نشانی شبکه Google Trends قابل تأیید نیست.'];$ipFlags=(strlen($packed)===16?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE;if(!filter_var($ip,FILTER_VALIDATE_IP,$ipFlags))return [null,0,'نشانی شبکه Google Trends قابل تأیید نیست.'];
  $resolve[]='trends.google.com:443:'.(str_contains($ip,':')?'['.$ip.']':$ip);
 }
 $resolve=array_values(array_unique($resolve));
 if(!$resolve)return [null,0,'IP عمومی Google Trends قابل تأیید نیست.'];
 $maxResponseBytes=5*1024*1024;
 $body='';
 $ch=curl_init($url);
 $options=[CURLOPT_RETURNTRANSFER=>false,CURLOPT_RESOLVE=>$resolve,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXFILESIZE=>$maxResponseBytes,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>20,CURLOPT_ENCODING=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$body,$maxResponseBytes){$length=strlen($chunk);if(strlen($body)+$length>$maxResponseBytes)return 0;$body.=$chunk;return $length;},CURLOPT_HTTPHEADER=>['Accept: application/json, text/plain, */*','Referer: https://trends.google.com/trends/','Accept-Language: en-US,en;q=0.9,fa;q=0.8'],CURLOPT_USERAGENT=>'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/130.0.0.0 Safari/537.36'];
 if($cookieFile!==''){$options[CURLOPT_COOKIEFILE]=$cookieFile;$options[CURLOPT_COOKIEJAR]=$cookieFile;}
 curl_setopt_array($ch,$options);
 $ok=curl_exec($ch);
 $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
 $contentType=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
 $finalUrl=(string)curl_getinfo($ch,CURLINFO_EFFECTIVE_URL);
 $error=curl_error($ch);
 curl_close($ch);
 if($ok!==true||$status<200||$status>=300)return [null,$status,$error?:('HTTP '.$status)];
 $body=preg_replace('/^\xEF\xBB\xBF/','',(string)$body)??(string)$body;
 $body=ltrim($body);
 if(substr($body,0,5)===")]}',")$body=ltrim(substr($body,5));
 $json=json_decode($body,true);
 if(is_array($json))return [$json,$status,''];
 $preview=trim(preg_replace('/\s+/u',' ',strip_tags(substr($body,0,500)))??substr($body,0,500));
 $preview=mb_substr($preview,0,220,'UTF-8');
 $host=(string)(parse_url($finalUrl,PHP_URL_HOST)?:'Google Trends');
 $type=$contentType!==''?$contentType:'نامشخص';
 return [null,$status,'پاسخ غیر JSON از '.$host.'؛ HTTP '.$status.'؛ نوع محتوا: '.$type.'؛ نمونه: '.($preview!==''?$preview:'پاسخ خالی')];
}
if(!$pdo instanceof PDO)trends_json(503,['success'=>false,'error'=>'ارتباط با پایگاه داده برقرار نیست.']);
auth_ensure_schema($pdo);
$user=auth_current_user($pdo);
if(!$user||($user['role']??'')==='admin')trends_json(403,['success'=>false,'error'=>'دسترسی مجاز نیست.']);
if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'||!csrf_is_valid($_POST['csrf_token']??null))trends_json(419,['success'=>false,'error'=>'درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید.']);

try{
 $userId=(int)$user['id'];
 $siteUrl=trim(tenant_setting_get($pdo,$userId,'wp_site_url'));
 if($siteUrl==='')$siteUrl=trim(tenant_setting_get($pdo,$userId,'seo_site_url'));
 $siteKey=tenant_site_key($pdo,$userId,$siteUrl);
 $table=$pdo->query("SHOW TABLES LIKE 'wp_publishing_settings'")->fetchColumn();
 if(!$table)trends_json(422,['success'=>false,'error'=>'اطلاعات موضوع سایت در پروفایل وردپرس ثبت نشده است.']);
 $stmt=$pdo->prepare('SELECT site_topic,site_description,keywords,profile_details FROM wp_publishing_settings WHERE user_id=:uid AND site_key=:site LIMIT 1');
 $stmt->execute(['uid'=>$userId,'site'=>$siteKey]);
 $saved=$stmt->fetch(PDO::FETCH_ASSOC);
 if(!is_array($saved))trends_json(422,['success'=>false,'error'=>'پروفایل موضوع سایت پیدا نشد. ابتدا اطلاعات سایت را ذخیره کنید.']);
 $terms=trends_build_terms($saved);
 if(!$terms)trends_json(422,['success'=>false,'error'=>'در بخش کلیدواژه‌های پروفایل، عبارت معتبر با حداقل ۴ حرف پیدا نشد.']);
 $host=(string)(parse_url($siteUrl,PHP_URL_HOST)?:'');
}catch(Throwable $e){
 error_log('[گوگل ترند profile analysis] '.$e->getMessage());
 trends_json(500,['success'=>false,'error'=>'خواندن اطلاعات پروفایل سایت با خطا مواجه شد.']);
}
$geo=strtoupper(trim((string)($_POST['geo']??'IR')));
if(!preg_match('/^[A-Z]{2}$/',$geo))$geo='IR';
$offset=max(0,(int)($_POST['offset']??0));
$batchSize=max(1,min(10,(int)($_POST['batch_size']??10)));
$batch=array_slice($terms,$offset,$batchSize);
$results=[];$searched=[];$failed=[];$rateLimited=false;
// ایجاد نشست و دریافت کوکی اولیه برای درخواست‌های گوگل ترند.
trends_google_get('https://trends.google.com/trends/');
foreach($batch as $entry){
 $term=$entry['term'];
 $searchedEntry=$entry;
 $periods=['today 3-m'=>'۳ ماه اخیر','today 6-m'=>'۶ ماه اخیر','today 12-m'=>'۱۲ ماه اخیر'];
 $found=false;
 foreach($periods as $timeRange=>$periodLabel){
  $request=['comparisonItem'=>[['keyword'=>$term,'geo'=>$geo,'time'=>$timeRange]],'category'=>0,'property'=>''];
  $exploreUrl='https://trends.google.com/trends/api/explore?hl=fa&tz=210&req='.rawurlencode(json_encode($request,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
  [$explore,$http,$err]=trends_google_get($exploreUrl);
  $widget=null;
  foreach(($explore['widgets']??[]) as $candidate){
   if(strpos((string)($candidate['id']??''),'RELATED_QUERIES')===0){$widget=$candidate;break;}
  }
  if(!$widget||empty($widget['token'])||empty($widget['request'])){
   $failed[]=['term'=>$term,'period'=>$periodLabel,'reason'=>$err?:'دریافت شناسه جستجوی مرتبط ناموفق بود.'];
    if($http===429)$rateLimited=true;
   break;
  }
  $requestJson=rawurlencode(json_encode($widget['request'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
  $token=rawurlencode((string)$widget['token']);
  $related=null;$relatedStatus=0;$relatedError='';
  foreach(['relatedsearches','relatedqueries'] as $endpoint){
   $relatedUrl='https://trends.google.com/trends/api/widgetdata/'.$endpoint.'?hl=en-US&tz=0&req='.$requestJson.'&token='.$token;
   [$candidateData,$candidateStatus,$candidateError]=trends_google_get($relatedUrl);
   if(is_array($candidateData)&&!empty($candidateData['default']['rankedList'])){
    $related=$candidateData;$relatedStatus=$candidateStatus;break;
   }
   $relatedStatus=$candidateStatus;$relatedError=$candidateError;
    if($candidateStatus===429){$rateLimited=true;break;}
  }
  if(!$related){
   $failed[]=['term'=>$term,'period'=>$periodLabel,'reason'=>$relatedError?:('HTTP '.$relatedStatus.'؛ فهرست جستجوهای مرتبط خالی است.')];
    if($relatedStatus===429)$rateLimited=true;
   break;
  }
  $lists=$related['default']['rankedList']??[];
  $periodItems=[];
  foreach([0=>'related',1=>'rising'] as $listIndex=>$kind){
   foreach(($lists[$listIndex]['rankedKeyword']??[]) as $row){
    $query=trim((string)($row['query']??''));if($query==='')continue;
    $value=$row['value']??'';
    $periodItems[]=['searched_term'=>$term,'profile_source'=>$entry['source'],'query'=>$query,'type'=>$kind,'growth'=>is_scalar($value)?(string)$value:'','formatted_value'=>(string)($row['formattedValue']??''),'period'=>$periodLabel];
   }
  }
  if($periodItems){
   $results=array_merge($results,$periodItems);
   $searchedEntry['period']=$periodLabel;
   $searchedEntry['period_code']=$timeRange;
   $found=true;
   break;
  }
 }
 if(!$found&&!array_filter($failed,fn($failure)=>$failure['term']===$term)){
  $searchedEntry['period']='بدون نتیجه تا ۱۲ ماه اخیر';
 }
 $searched[]=$searchedEntry;
  if($rateLimited)break;
}
$unique=[];
foreach($results as $row){
 $key=trends_normalize($row['query']).'|'.$row['type'];
 if(!isset($unique[$key]))$unique[$key]=$row;
 else{
  $unique[$key]['matched_count']=($unique[$key]['matched_count']??1)+1;
  $unique[$key]['matched_terms'][]=$row['searched_term'];
 }
}
$results=array_values($unique);
usort($results,function($a,$b){
 if($a['type']!==$b['type'])return $a['type']==='rising'?-1:1;
 $av=strtolower((string)$a['growth'])==='breakout'?100000:(float)$a['growth'];
 $bv=strtolower((string)$b['growth'])==='breakout'?100000:(float)$b['growth'];
 return $bv<=>$av;
});
trends_json(200,['success'=>true,'geo'=>$geo,'site'=>$host,'period'=>'اولویت ۳ ماه اخیر؛ در نبود نتیجه ۶ و سپس ۱۲ ماه اخیر','offset'=>$offset,'batch_size'=>$batchSize,'total_terms'=>count($terms),'searched_count'=>count($searched),'rate_limited'=>$rateLimited,'retry_after_minutes'=>$rateLimited?15:0,'has_more'=>!$rateLimited&&$offset+count($searched)<count($terms),'next_offset'=>$offset+count($searched),'searched_terms'=>$searched,'items'=>$results,'failed'=>$failed,'source'=>'گوگل ترند Related queries','message'=>$rateLimited?'گوگل محدودیت تعداد درخواست اعمال کرده است. پس از مدتی دوباره تلاش کنید.':($results?'':'برای عبارت‌های این مرحله نتیجه مرتبطی برنگشت.')]);
