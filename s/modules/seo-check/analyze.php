<?php
declare(strict_types=1);

// Prevent PHP warnings/notices from corrupting the JSON response.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
require_once dirname(__DIR__,2).'/app/bootstrap.php';
require_once APP_ROOT.'/app/auth.php';
require_once APP_ROOT.'/app/security.php';
require_once APP_ROOT.'/app/tenant_settings.php';
require_once APP_ROOT.'/modules/dashboard/services/AIProviderFactory.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function seo_ai_reply(int $status,array $data): void{http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
function seo_google_public_resolve(string $host): array{
 $host=strtolower($host);
 if(!in_array($host,['www.googleapis.com','oauth2.googleapis.com'],true))throw new RuntimeException('Google API hostname is not allowed');
 $records=@dns_get_record($host,DNS_A|DNS_AAAA);$resolve=[];
 foreach(is_array($records)?$records:[] as $record){
  $ip=(string)($record['ip']??$record['ipv6']??'');if($ip==='')continue;
  $flags=(str_contains($ip,':')?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE;
  if(!filter_var($ip,FILTER_VALIDATE_IP,$flags))throw new RuntimeException('Google API hostname resolved to a non-public IP');
  $resolve[]=$host.':443:'.(str_contains($ip,':')?'['.$ip.']':$ip);
 }
 $resolve=array_values(array_unique($resolve));
 if(!$resolve)throw new RuntimeException('Google API public IP could not be verified');
 return $resolve;
}
function seo_gsc_api(string $url,string $access,?array $body=null):array{
 $parts=parse_url($url);if(!is_array($parts)||strtolower((string)($parts['scheme']??''))!=='https'||strtolower((string)($parts['host']??''))!=='www.googleapis.com'||(int)($parts['port']??443)!==443||isset($parts['user'])||isset($parts['pass']))throw new RuntimeException('Google Search Console API destination is invalid');
 $resolve=seo_google_public_resolve((string)$parts['host']);
  $ch=curl_init($url);$raw='';$maxResponseBytes=5*1024*1024;$responseTooLarge=false;
 $opts=[CURLOPT_RETURNTRANSFER=>false,CURLOPT_TIMEOUT=>25,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$access,'Accept: application/json'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RESOLVE=>$resolve,CURLOPT_MAXFILESIZE=>$maxResponseBytes,CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$raw,&$responseTooLarge,$maxResponseBytes){$length=strlen($chunk);if(strlen($raw)+$length>$maxResponseBytes){$responseTooLarge=true;return 0;}$raw.=$chunk;return $length;}];
 if($body!==null){$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);$opts[CURLOPT_HTTPHEADER][]='Content-Type: application/json';}
 curl_setopt_array($ch,$opts);$ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$curlError=curl_error($ch);curl_close($ch);
 if($responseTooLarge||stripos($curlError,'file size')!==false)throw new RuntimeException('Search Console API response exceeded the 5 MB limit.');
 $data=$ok===true?json_decode($raw,true):null;
 if($ok!==true||$status<200||$status>=300||!is_array($data))throw new RuntimeException('Search Console API request failed: '.$status.($curlError!==''?' '.$curlError:''));
 return $data;
}
if(!$pdo instanceof PDO)seo_ai_reply(503,['error'=>'ارتباط با پایگاه داده برقرار نیست.']);
auth_ensure_schema($pdo);$user=auth_current_user($pdo);
if(!$user)seo_ai_reply(403,['error'=>'دسترسی مجاز نیست.']);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')seo_ai_reply(405,['error'=>'روش درخواست معتبر نیست.']);
$rawInput=file_get_contents('php://input',false,null,0,2097153);
if(!is_string($rawInput)||strlen($rawInput)>2097152)seo_ai_reply(413,['error'=>'حجم درخواست بیش از حد مجاز است.']);
$input=json_decode($rawInput,true);
if(!is_array($input)||!csrf_is_valid(is_string($input['csrf_token']??null)?$input['csrf_token']:null))seo_ai_reply(419,['error'=>'درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید.']);
$isAdmin=($user['role']??'')==='admin';$userId=$isAdmin?filter_var($input['user_id']??null,FILTER_VALIDATE_INT):(int)$user['id'];
if(!$userId||$userId<1)seo_ai_reply(422,['error'=>'شناسه کاربر معتبر نیست.']);
if($isAdmin){$target=$pdo->prepare("SELECT id FROM users WHERE id=:id AND role='user' LIMIT 1");$target->execute(['id'=>$userId]);if(!$target->fetchColumn())seo_ai_reply(404,['error'=>'کاربر موردنظر پیدا نشد.']);}elseif((int)$userId!==(int)$user['id'])seo_ai_reply(403,['error'=>'دسترسی مجاز نیست.']);
$analyticsSnapshot=is_array($input['analytics_snapshot']??null)?$input['analytics_snapshot']:[];
if(!isset($analyticsSnapshot['summary'])||!isset($analyticsSnapshot['reports']))seo_ai_reply(422,['error'=>'گزارش کامل گوگل آنالیتیکس دریافت نشده است؛ گزارش‌ها را دوباره دریافت کنید.']);
$analyticsJson=json_encode($analyticsSnapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
if(!is_string($analyticsJson)||strlen($analyticsJson)>600000)seo_ai_reply(413,['error'=>'حجم گزارش آنالیتیکس بیش از حد مجاز است.']);
if(tenant_setting_get($pdo,$userId,'gsc_connected')!=='1')seo_ai_reply(409,['error'=>'ابتدا اتصال Google Search Console را برقرار کنید.']);
if(!isset($_SESSION)||!is_array($_SESSION))seo_ai_reply(500,['error'=>'نشست کاربری در دسترس نیست.']);
$rateKey='seo_ai_last_request_'.(int)$userId;
$last=(int)($_SESSION[$rateKey]??0);
if($last>time()-30)seo_ai_reply(429,['error'=>'برای جلوگیری از هزینه ناخواسته، بین هر تحلیل حداقل ۳۰ ثانیه فاصله بگذارید.']);
$_SESSION[$rateKey]=time();
try{
 $config=require APP_ROOT.'/config/google-search-console.php';
 $client=(string)($config['client_id']??'');$secret=(string)($config['client_secret']??'');
 $refresh=tenant_setting_get($pdo,$userId,'gsc_refresh_token');
 $access=tenant_setting_get($pdo,$userId,'gsc_access_token');
 $expires=(int)tenant_setting_get($pdo,$userId,'gsc_token_expires_at','0');
 if($refresh!==''&&($access===''||$expires<time()+90)){
  $tokenResolve=seo_google_public_resolve('oauth2.googleapis.com');$ch=curl_init('https://oauth2.googleapis.com/token');$raw='';$maxTokenResponseBytes=1048576;$responseTooLarge=false;
  curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query(['client_id'=>$client,'client_secret'=>$secret,'refresh_token'=>$refresh,'grant_type'=>'refresh_token']),CURLOPT_RETURNTRANSFER=>false,CURLOPT_TIMEOUT=>20,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RESOLVE=>$tokenResolve,CURLOPT_MAXFILESIZE=>$maxTokenResponseBytes,CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$raw,&$responseTooLarge,$maxTokenResponseBytes){$length=strlen($chunk);if(strlen($raw)+$length>$maxTokenResponseBytes){$responseTooLarge=true;return 0;}$raw.=$chunk;return $length;}]);
  $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$curlError=curl_error($ch);curl_close($ch);if($responseTooLarge||stripos($curlError,'file size')!==false)throw new RuntimeException('Google token response exceeded the 1 MB limit.');$token=$ok===true?json_decode($raw,true):null;
  if($status!==200||!is_array($token)||empty($token['access_token']))throw new RuntimeException('Google token refresh failed');
  $access=(string)$token['access_token'];
  tenant_setting_set($pdo,$userId,'gsc_access_token',$access);
  tenant_setting_set($pdo,$userId,'gsc_token_expires_at',(string)(time()+(int)($token['expires_in']??3600)));
 }
 if($access==='')throw new RuntimeException('Missing Google access token');
 $property=tenant_setting_get($pdo,$userId,'gsc_property');$type=tenant_setting_get($pdo,$userId,'gsc_property_type','url-prefix');
 $site=$type==='domain'?'sc-domain:'.preg_replace('#^https?://#i','',rtrim($property,'/')):$property;
 $end=new DateTimeImmutable('yesterday');$start=$end->modify('-59 days');
 $range=['startDate'=>$start->format('Y-m-d'),'endDate'=>$end->format('Y-m-d')];
 $analytics=seo_gsc_api('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/searchAnalytics/query',$access,$range+['dimensions'=>['date'],'rowLimit'=>60]);
 $pages=seo_gsc_api('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/searchAnalytics/query',$access,$range+['dimensions'=>['page'],'rowLimit'=>30,'orderBy'=>[['field'=>'impressions','sortOrder'=>'DESCENDING']]]);
 // Collect more search terms and prioritize visibility, so the strategy can find opportunities beyond queries that already receive clicks.
 $queries=seo_gsc_api('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/searchAnalytics/query',$access,$range+['dimensions'=>['query'],'rowLimit'=>50,'orderBy'=>[['field'=>'impressions','sortOrder'=>'DESCENDING']]]);
 // Fetch query-to-page pairs so recommendations target the page that actually appeared for each search.
 $queryPageReport=seo_gsc_api('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/searchAnalytics/query',$access,$range+['dimensions'=>['page','query'],'rowLimit'=>1000,'orderBy'=>[['field'=>'impressions','sortOrder'=>'DESCENDING']]]);
 $sitemaps=seo_gsc_api('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/sitemaps',$access);
 $totals=['clicks'=>0,'impressions'=>0,'ctr'=>0,'position'=>0];$weighted=0;
 foreach(($analytics['rows']??[]) as $row){$impressions=(int)($row['impressions']??0);$totals['clicks']+=(int)($row['clicks']??0);$totals['impressions']+=$impressions;$totals['ctr']+=(float)($row['ctr']??0)*$impressions;$totals['position']+=(float)($row['position']??0)*$impressions;$weighted+=$impressions;}
 $totals['ctr']=$weighted?round($totals['ctr']/$weighted*100,2):0;$totals['position']=$weighted?round($totals['position']/$weighted,2):0;
 $cleanRows=function($rows){$out=[];foreach(array_slice(is_array($rows)?$rows:[],0,50) as $row){if(!is_array($row))continue;$out[]=['key'=>mb_substr((string)($row['keys'][0]??''),0,500),'clicks'=>(int)($row['clicks']??0),'impressions'=>(int)($row['impressions']??0),'ctr'=>round((float)($row['ctr']??0)*100,2),'position'=>round((float)($row['position']??0),2)];}return $out;};
 // Stage 1: reject malformed search terms before they can become SEO recommendations.
 // Keep brand searches that are meaningful, but discard domain-fragment artifacts such as "ir kave".
 $siteHost=strtolower((string)(parse_url($property,PHP_URL_HOST)?:preg_replace('#^https?://#i','',rtrim($property,'/'))));
 $siteStem=preg_replace('/\\.(ir|com|net|org|co|io|info|biz|me|uk|de|fr|es|it|tr|ae)$/i','',$siteHost);
 $siteStem=preg_replace('/^www\\./i','',$siteStem);
 $domainTokens=preg_split('/[^a-z0-9]+/i',$siteStem,-1,PREG_SPLIT_NO_EMPTY)?:[];
 $domainStem=implode('',$domainTokens);
 $domainSuffixes=['ir','com','net','org','co','io','info','biz','www'];
 $rawDataQueries=$cleanRows($queries['rows']??[]);
 $dataQueries=array_values(array_filter($rawDataQueries,function($row)use($domainStem,$domainSuffixes){
  $term=trim((string)$row['key']);
  if($term===''||mb_strlen($term,'UTF-8')<2)return false;
  if(preg_match('/^[\\p{P}\\p{S}\\s\\d]+$/u',$term))return false;
  $tokens=preg_split('/[^\\p{L}\\p{N}]+/u',mb_strtolower($term),-1,PREG_SPLIT_NO_EMPTY)?:[];
  if(!$tokens)return false;
  $hasDomainSuffix=false;$remaining=[];
  foreach($tokens as $token){if(in_array($token,$domainSuffixes,true)){$hasDomainSuffix=true;continue;}$remaining[]=$token;}
  if($hasDomainSuffix&&count($remaining)<=2&&$domainStem!==''){
   foreach($remaining as $token){
    if(mb_strlen($token,'UTF-8')>=3&&(strpos($domainStem,$token)!==false||strpos($token,$domainStem)!==false))return false;
   }
  }
  return true;
 }));

 // Build a reliable query-to-page index from observed page/query pairs only.
 $queryPageMap=[];
 foreach(($queryPageReport['rows']??[]) as $pair){
  if(!is_array($pair)||!isset($pair['keys'][0],$pair['keys'][1]))continue;
  $pageUrl=trim((string)$pair['keys'][0]);$queryText=trim((string)$pair['keys'][1]);
  if($pageUrl===''||$queryText==='')continue;
  $normalizedQuery=mb_strtolower(trim(preg_replace('/\\s+/u',' ',$queryText)));
  if($normalizedQuery==='')continue;
  $pairImpressions=(int)($pair['impressions']??0);
  if(!isset($queryPageMap[$normalizedQuery])||$pairImpressions>(int)$queryPageMap[$normalizedQuery]['impressions']){
   $queryPageMap[$normalizedQuery]=['url'=>$pageUrl,'impressions'=>$pairImpressions,'clicks'=>(int)($pair['clicks']??0),'ctr'=>round((float)($pair['ctr']??0)*100,2),'position'=>round((float)($pair['position']??0),2)];
  }
 }
 $attachQueryPage=function(array $row)use($queryPageMap):array{
  $normalized=mb_strtolower(trim(preg_replace('/\\s+/u',' ',(string)($row['key']??''))));
  $row['page_match']=$queryPageMap[$normalized]??null;
  return $row;
 };
 $dataQueries=array_map($attachQueryPage,$dataQueries);
 // Build transparent, rule-based opportunities from actual Search Console rows; AI must not invent these metrics.
 $opportunities=['queries_low_ctr'=>[],'queries_high_visibility'=>[],'pages_to_improve'=>[],'pages_winning'=>[]];
 foreach($dataQueries as $row){
  if($row['impressions']>=10&&$row['clicks']===0&&$row['position']<=20){$opportunities['queries_low_ctr'][]=$row;}
  elseif($row['impressions']>=20&&$row['position']<=15&&$row['ctr']<2){$opportunities['queries_high_visibility'][]=$row;}
 }
 foreach($dataPages=$cleanRows($pages['rows']??[]) as $row){
  if($row['impressions']>=20&&$row['position']<=20&&($row['clicks']===0||$row['ctr']<1)){$opportunities['pages_to_improve'][]=$row;}
  elseif($row['clicks']>0&&$row['position']<=10){$opportunities['pages_winning'][]=$row;}
 }
 foreach($opportunities as &$items){$items=array_slice($items,0,10);}unset($items);
 // Rank query opportunities by practical impact and attach an explicit next action.
 $opportunityActions=[];
 foreach($opportunities['queries_low_ctr'] as $row){$opportunityActions[]=['type'=>'query_no_click','keyword'=>$row['key'],'impressions'=>$row['impressions'],'clicks'=>$row['clicks'],'ctr'=>$row['ctr'],'position'=>$row['position'],'priority'=>'high','action'=>'هماهنگ‌کردن عنوان و توضیحات صفحه با چیزی که کاربر دنبالش است'];}
 foreach($opportunities['queries_high_visibility'] as $row){$opportunityActions[]=['type'=>'query_low_ctr','keyword'=>$row['key'],'impressions'=>$row['impressions'],'clicks'=>$row['clicks'],'ctr'=>$row['ctr'],'position'=>$row['position'],'priority'=>'medium','action'=>'روشن‌تر و جذاب‌تر کردن عنوان و توضیحات صفحه در گوگل'];}
 foreach($opportunities['pages_to_improve'] as $row){$opportunityActions[]=['type'=>'page_to_improve','url'=>$row['key'],'impressions'=>$row['impressions'],'clicks'=>$row['clicks'],'ctr'=>$row['ctr'],'position'=>$row['position'],'priority'=>'high','action'=>'بررسی عنوان صفحه، کامل‌بودن پاسخ و ارتباط آن با موضوعی که کاربر جست‌وجو کرده است'];}
 usort($opportunityActions,function($a,$b){return ($b['impressions']??0)<=>($a['impressions']??0);});
 $opportunityActions=array_slice($opportunityActions,0,20);

// Build a small list of concise, distinct actions from actual search-query evidence.
$executionRecommendations=[];
$addRecommendation=function(string $type,string $keyword,string $action,array $evidence)use(&$executionRecommendations){
 $keyword=trim($keyword);
 $action=trim($action);
 $action=str_replace(['«','»','“','”','\"','**'], '', $action);
 $action=str_replace(["'",'`'], '', $action);
 if($keyword!==''){
  $first=mb_strpos($action,$keyword,0,'UTF-8');
  if($first!==false){$before=mb_substr($action,0,$first+mb_strlen($keyword,'UTF-8'),'UTF-8');$after=mb_substr($action,$first+mb_strlen($keyword,'UTF-8'),null,'UTF-8');$after=str_replace($keyword,'',$after);$action=$before.$after;}
 }
 if(mb_strlen($action,'UTF-8')>122){$action=rtrim(mb_substr($action,0,121,'UTF-8')).'…';}
 if($keyword===''||count($executionRecommendations)>=6)return;
 $normalized=mb_strtolower(trim(preg_replace('/\\s+/u',' ',$keyword)));
 foreach($executionRecommendations as $existing){
  if(mb_strtolower(trim((string)($existing['evidence']['keyword']??'')))===$normalized)return;
 }
 $executionRecommendations[]=['type'=>$type,'action'=>$action,'evidence'=>array_merge($evidence,['keyword'=>$keyword])];
};
// Only create query-based actions when the query is tied to an observed page.
// Brand/domain and purely navigational searches are not content opportunities.
$isNavigationalQuery=function(string $term)use($domainTokens,$domainStem):bool{
 $normalized=mb_strtolower(trim(preg_replace('/\\s+/u',' ',$term)));
 if($normalized==='')return true;
 $tokens=preg_split('/[^\\p{L}\\p{N}]+/u',$normalized,-1,PREG_SPLIT_NO_EMPTY)?:[];
 if(!$tokens)return true;
 $navigationTerms=['ورود','ورود به','تماس','تماس با ما','آدرس','آدرس سایت','صفحه اصلی','خانه','درباره ما','درباره','پشتیبانی','login','log in','sign in','contact','address','homepage','home page','about us','official website'];
 foreach($navigationTerms as $nav){if($normalized===$nav||mb_strpos($normalized,$nav)!==false)return true;}
 foreach($domainTokens as $domainToken){
  if(mb_strlen($domainToken,'UTF-8')>=4&&in_array($domainToken,$tokens,true))return true;
 }
 $latin= strtolower(preg_replace('/[^a-z0-9]/i','',$normalized));
 if($domainStem!==''&&strlen($domainStem)>=5&&strpos($latin,$domainStem)!==false)return true;
 return false;
};
$mappedQueries=array_values(array_filter($dataQueries,function($r)use($isNavigationalQuery){
 return trim((string)$r['key'])!==''&&is_array($r['page_match']??null)&&trim((string)($r['page_match']['url']??''))!==''&&!$isNavigationalQuery((string)$r['key']);
}));
// A low-CTR query with a reasonable position: improve the title of its matched page.
$ctrCandidates=array_values(array_filter($mappedQueries,function($r){return $r['impressions']>=20&&$r['position']<=15&&$r['ctr']<2;}));
usort($ctrCandidates,function($a,$b){return ($b['impressions']<=>$a['impressions'])?:($a['ctr']<=>$b['ctr']);});
if($ctrCandidates){$r=$ctrCandidates[0];$k=trim((string)$r['key']);$addRecommendation('query_ctr',$k,'عنوان صفحه مرتبط با '.$k.' را دقیق‌تر و جذاب‌تر کنید.',['impressions'=>$r['impressions'],'clicks'=>$r['clicks'],'ctr'=>$r['ctr'],'position'=>$r['position'],'page_url'=>$r['page_match']['url']]);}
// A query already bringing visitors but ranking below the first results: improve its matched page.
$rankingCandidates=array_values(array_filter($mappedQueries,function($r){return $r['impressions']>=15&&$r['clicks']>0&&$r['position']>8&&$r['position']<=20;}));
usort($rankingCandidates,function($a,$b){return ($b['impressions']<=>$a['impressions'])?:($a['position']<=>$b['position']);});
if($rankingCandidates){$r=$rankingCandidates[0];$k=trim((string)$r['key']);$addRecommendation('query_ranking',$k,'محتوای صفحه مرتبط با '.$k.' را با پاسخ روشن و مثال کاربردی کامل‌تر کنید.',['impressions'=>$r['impressions'],'clicks'=>$r['clicks'],'ctr'=>$r['ctr'],'position'=>$r['position'],'page_url'=>$r['page_match']['url']]);}
// A content gap is considered only when no page match was observed and the query has meaningful demand.
$used=[];foreach($executionRecommendations as $item){$used[mb_strtolower(trim((string)($item['evidence']['keyword']??'')))]=true;}
$contentCandidates=array_values(array_filter($dataQueries,function($r)use($used,$isNavigationalQuery){
 $k=mb_strtolower(trim((string)$r['key']));
 return $k!==''&&$r['impressions']>=15&&$r['position']>20&&!is_array($r['page_match']??null)&&!isset($used[$k])&&!$isNavigationalQuery((string)$r['key']);
}));
usort($contentCandidates,function($a,$b){return $b['impressions']<=>$a['impressions'];});
if($contentCandidates){$r=$contentCandidates[0];$k=trim((string)$r['key']);$addRecommendation('content_gap',$k,'برای موضوع '.$k.' یک مقاله کاربردی و پاسخ‌محور تهیه کنید.',['impressions'=>$r['impressions'],'clicks'=>$r['clicks'],'position'=>$r['position'],'page_url'=>null]);}
// A strong query can justify expanding its already-visible matched page.
$strongCandidates=array_values(array_filter($mappedQueries,function($r){return $r['impressions']>=10&&$r['clicks']>0&&$r['position']<=8;}));
usort($strongCandidates,function($a,$b){return ($b['impressions']<=>$a['impressions'])?:($b['clicks']<=>$a['clicks']);});
if($strongCandidates){$r=$strongCandidates[0];$k=trim((string)$r['key']);$addRecommendation('query_strengthen',$k,'صفحه مرتبط با '.$k.' را با پاسخ به پرسش‌های تکمیلی تقویت کنید.',['impressions'=>$r['impressions'],'clicks'=>$r['clicks'],'ctr'=>$r['ctr'],'position'=>$r['position'],'page_url'=>$r['page_match']['url']]);}

// Add distinct recommendations only when separate real search-query evidence supports them.
$extraCandidates=array_values(array_filter($mappedQueries,function($r)use($executionRecommendations,$isNavigationalQuery){$k=mb_strtolower(trim((string)$r['key']));if($k===''||$r['impressions']<8||$isNavigationalQuery((string)$r['key']))return false;foreach($executionRecommendations as $item){if(mb_strtolower(trim((string)($item['evidence']['keyword']??'')))===$k)return false;}return true;}));
usort($extraCandidates,function($a,$b){return ($b['impressions']<=>$a['impressions'])?:($a['position']<=>$b['position']);});
foreach($extraCandidates as $r){
 if(count($executionRecommendations)>=6)break;
 $k=trim((string)$r['key']);
 if($r['clicks']>0&&$r['position']>8&&$r['position']<=25){$addRecommendation('query_expand',$k,'مطلب مرتبط با '.$k.' را با پاسخ به پرسش‌های تکمیلی و مثال‌های کاربردی کامل‌تر کنید تا نیاز مخاطب بهتر پوشش داده شود.',['impressions'=>$r['impressions'],'clicks'=>$r['clicks'],'ctr'=>$r['ctr'],'position'=>$r['position'],'page_url'=>$r['page_match']['url']??null]);}
 elseif($r['impressions']>=15&&$r['ctr']<1.5){$addRecommendation('query_title',$k,'عنوان صفحه '.$k.' را روشن‌تر کنید تا موضوع آن برای مخاطب سریع‌تر مشخص شود.',['impressions'=>$r['impressions'],'clicks'=>$r['clicks'],'ctr'=>$r['ctr'],'position'=>$r['position'],'page_url'=>$r['page_match']['url']??null]);}
}
// Do not manufacture generic recommendations merely to reach a fixed count.


// Create page-level recommendations with the exact Search Console URL and its related query evidence.
 // Derive article title ideas only from observed Search Console queries; remove duplicates.
 $articleIdeas=[];$seenIdeaKeys=[];
 foreach($dataQueries as $queryRow){
  $term=trim((string)$queryRow['key']);
  if($term===''||mb_strlen($term)<4||$queryRow['impressions']<5)continue;
  $normalized=mb_strtolower(preg_replace('/\\s+/u',' ',$term));
  if(isset($seenIdeaKeys[$normalized]))continue;
  $seenIdeaKeys[$normalized]=true;
  $articleIdeas[]=['title'=>'راهنمای جامع '.$term,'primary_keyword'=>$term,'evidence'=>['impressions'=>$queryRow['impressions'],'clicks'=>$queryRow['clicks'],'position'=>$queryRow['position']],'reason'=>'این موضوع از عبارت واقعی ثبت‌شده در Search Console استخراج شده است. پیش از تولید، وجود مقاله مشابه در سایت بررسی شود.'];
  if(count($articleIdeas)>=15)break;
 }
 // Group real search terms into primary, supporting and question-style keyword targets.
 $keywordPlan=['primary'=>[],'supporting'=>[],'questions'=>[]];
 $seenKeywordTerms=[];
 foreach($dataQueries as $queryRow){
  $term=trim((string)$queryRow['key']);
  if($term===''||mb_strlen($term)<2)continue;
  $normalized=mb_strtolower(preg_replace('/\\s+/u',' ',$term));
  if(isset($seenKeywordTerms[$normalized]))continue;
  $seenKeywordTerms[$normalized]=true;
  $entry=['keyword'=>$term,'impressions'=>$queryRow['impressions'],'clicks'=>$queryRow['clicks'],'ctr'=>$queryRow['ctr'],'position'=>$queryRow['position']];
  if(preg_match('/^(چگونه|چطور|آیا|چیست|کدام|چرا|where|what|how|why|which)\\b/iu',$term)){$keywordPlan['questions'][]=$entry;}
  elseif($queryRow['impressions']>=20&&$queryRow['position']<=15&&count($keywordPlan['primary'])<8){$keywordPlan['primary'][]=$entry;}
  elseif(count($keywordPlan['supporting'])<15){$keywordPlan['supporting'][]=$entry;}
 }
 // Recommend internal link opportunities only between URLs actually returned by Search Console.
 $internalLinkPlan=[];
 $pageUrls=array_values(array_filter(array_map(function($r){return trim((string)$r['key']);},$dataPages)));
 foreach($pageUrls as $targetUrl){
  foreach($pageUrls as $sourceUrl){
   if($sourceUrl===$targetUrl)continue;
   $internalLinkPlan[]=['source_url'=>$sourceUrl,'target_url'=>$targetUrl,'anchor_guidance'=>'از عبارت توصیفی و طبیعی مرتبط با موضوع صفحه مقصد استفاده شود؛ از انکرتکست تکراری و عمومی پرهیز شود.'];
   if(count($internalLinkPlan)>=20)break 2;
  }
 }
 // External references are guidance only; never fabricate source URLs.
 $externalLinkGuidance=['recommendation'=>'برای ادعاهای تخصصی، آماری یا فنی از منابع اولیه و معتبر همان حوزه استفاده کنید.','source_types'=>['وب‌سایت رسمی تولیدکننده یا سازمان مرتبط','مستندات رسمی و استانداردهای تخصصی','مقاله پژوهشی یا مرجع دانشگاهی معتبر'],'url_policy'=>'تا زمانی که منبع دقیق بررسی نشده، URL خارجی ساخته یا پیشنهاد نشود.'];
 // Turn actual search terms into social content briefs linked to relevant existing pages.
 $socialContentPlan=[];
 foreach($dataQueries as $queryRow){
  $term=trim((string)$queryRow['key']);
  if($term===''||$queryRow['impressions']<5)continue;
  $targetPage='';
  foreach($dataPages as $pageRow){
   if($pageRow['impressions']>0){$targetPage=$pageRow['key'];break;}
  }
  $socialContentPlan[]=['topic'=>$term,'format'=>'پست آموزشی کوتاه یا اسلاید چندبخشی','angle'=>'پاسخ کاربردی به یک سؤال یا نیاز مشخص مخاطب درباره '.$term,'call_to_action'=>'برای مطالعه توضیحات کامل به صفحه مرتبط سایت مراجعه کنید.','target_page'=>$targetPage,'channels'=>['Instagram','Telegram','Bale','Eitaa','Rubika']];
  if(count($socialContentPlan)>=10)break;
 }
 $pageRecommendations=[];
 foreach($dataPages as $pageRow){
  if($pageRow['impressions']<20||$pageRow['position']>20||($pageRow['clicks']>0&&$pageRow['ctr']>=1))continue;
  $relatedQueries=[];
  foreach($dataQueries as $queryRow){
   if(count($relatedQueries)>=5)break;
   if($queryRow['impressions']>=5&&$queryRow['position']<=20)$relatedQueries[]=['query'=>$queryRow['key'],'impressions'=>$queryRow['impressions'],'clicks'=>$queryRow['clicks'],'position'=>$queryRow['position']];
  }
  $pageRecommendations[]=['url'=>$pageRow['key'],'reason'=>'نمایش قابل توجه همراه با کلیک یا نرخ کلیک پایین','metrics'=>['impressions'=>$pageRow['impressions'],'clicks'=>$pageRow['clicks'],'ctr'=>$pageRow['ctr'],'position'=>$pageRow['position']],'suggested_actions'=>['بازنویسی عنوان و توضیحات متناسب با موضوع صفحه','بررسی کامل بودن پاسخ صفحه به قصد جست‌وجو','افزودن لینک داخلی از مطالب مرتبط'],'related_queries'=>$relatedQueries];
  if(count($pageRecommendations)>=10)break;
 }
 $cleanSitemaps=[];foreach(array_slice(is_array($sitemaps['sitemap']??null)?$sitemaps['sitemap']:[],0,10) as $sitemap){if(!is_array($sitemap))continue;$submitted=0;foreach(array_slice(is_array($sitemap['contents']??null)?$sitemap['contents']:[],0,10) as $item){$submitted+=(int)($item['submitted']??0);}$cleanSitemaps[]=['path'=>mb_substr((string)($sitemap['path']??''),0,500),'isPending'=>(bool)($sitemap['isPending']??false),'errors'=>(int)($sitemap['errors']??0),'submitted_pages'=>$submitted];}
 $data=['period'=>['start'=>$range['startDate'],'end'=>$range['endDate']],'totals'=>$totals,'pages'=>$dataPages,'queries'=>$dataQueries,'sitemaps'=>$cleanSitemaps,'opportunities'=>$opportunities,'opportunity_actions'=>$opportunityActions,'page_recommendations'=>$pageRecommendations,'article_ideas'=>$articleIdeas,'keyword_plan'=>$keywordPlan,'internal_link_plan'=>$internalLinkPlan,'social_content_plan'=>$socialContentPlan,'external_link_guidance'=>$externalLinkGuidance,'google_analytics'=>$analyticsSnapshot];
 $system='گزارش مدیریتی سایت را برای مدیر و صاحب‌کسب‌وکار به شکل یک گزارش جذاب و خوش‌خوان بنویس؛ طوری که خواننده از دنبال‌کردن متن لذت ببرد و بدون دانش تخصصی، موضوع و اهمیت هر نتیجه را بفهمد. لحن گرم، حرفه‌ای و زنده باشد؛ مثل مشاور باتجربه‌ای که با مثال و بیان روشن، نکته مهم را برای مدیر توضیح می‌دهد. از جمله‌های خشک، کلیشه‌ای، ماشینی و اصطلاحات تخصصی دوری کن. جمله‌ها کوتاه و روان باشند و شروع هر پاراگراف توجه خواننده را جلب کند، بدون اغراق یا داستان‌سرایی.

ساختار سه بخش تحلیلی اجباری است و حذف یا ادغام هیچ‌کدام مجاز نیست. پاسخ را حتماً با همین قالب آغاز کن و هر سه تیتر را جداگانه در یک خط بنویس:
## نگاه کلی
[یک یا دو پاراگراف کوتاه درباره وضعیت کلی و مهم‌ترین نتیجه]

## [تیتر جذاب و مشخص درباره مهم‌ترین آمار و رفتار بازدیدکنندگان]
[یک یا دو پاراگراف کوتاه]

## [تیتر جذاب و مشخص درباره مهم‌ترین نقطه قوت، ضعف یا فرصت سایت]
[یک یا دو پاراگراف کوتاه]

هرگز فقط «نگاه کلی» را ننویس. حتماً هر سه تیتر را همراه با متن زیرشان تولید کن. تیتر دوم و سوم نباید عیناً از نمونه ثابت کپی شوند؛ آن‌ها را بر اساس داده‌های همین سایت انتخاب کن. هیچ بخش «راهکارهای اجرایی» یا پیشنهاد اجرایی در این متن تولید نکن؛ راهکارها جداگانه و در بخش مستقل پنل نمایش داده می‌شوند.

## نگاه کلی
وضعیت فعلی سایت و ظرفیت رشد را فقط بر اساس شواهد واقعی، در یک یا دو پاراگراف کوتاه بیان کن.

## [عنوان کوتاه و متناسب با آمار]
مهم‌ترین آمار و رفتار بازدیدکنندگان را فقط توصیف و تفسیر کن.

## [عنوان کوتاه و متناسب با یافته‌ها]
مهم‌ترین نقاط قوت، ضعف یا فرصت‌های واقعی را فقط به‌عنوان یافته گزارش کن.

قواعد الزامی:
- در هر سه بخش فقط گزارش و تحلیل انجام بده؛ هیچ توصیه، پیشنهاد، دستور یا اقدام اجرایی ننویس.
- از عبارت‌های دستوری یا توصیه‌ای مانند «بهتر است»، «سعی کنید»، «پیشنهاد می‌شود»، «بازنویسی کنید»، «تولید کنید» و «تمرکز کنید» در متن تحلیل استفاده نکن.
- بخش سوم هم فقط یافته‌ها و فرصت‌ها را توصیف کند؛ تبدیل فرصت به اقدام و راهکار ممنوع است.
- راهکارها را حتی به شکل ضمنی یا در جمله پایانی پاراگراف‌ها مطرح نکن؛ تمام اقدام‌ها فقط در فهرست مستقل پیشنهادهای اجرایی نمایش داده می‌شوند.
- دقیقاً سه تیتر تحلیلی داشته باش؛ تیتر اول «نگاه کلی» باشد و دو تیتر بعدی کوتاه، طبیعی و متناسب با داده‌های همان سایت انتخاب شوند. طول هر یک از تیترهای دوم و سوم حداکثر ۲۲ کاراکتر با احتساب فاصله‌ها باشد؛ از تیترهای توضیحی و جمله‌وار استفاده نکن. نمونه طول و اندازه مطلوب: «عناوین شناخته‌شده سایت».
- بخش مستقل «پیشنهادهای اجرایی» باید حداقل ۴ و حداکثر ۶ پیشنهاد کوتاه و کاربردی داشته باشد. هر پیشنهاد باید یک اقدام مشخص و مبتنی بر شواهد واقعی همین سایت باشد؛ پیشنهاد تکراری یا ساختگی برای تکمیل تعداد ننویس. اگر داده معتبر برای چهار مورد وجود ندارد، فقط پیشنهادهای مستند را ارائه کن.
- زیر هر تیتر یک یا دو پاراگراف کوتاه بنویس؛ هر پاراگراف حداکثر دو جمله.
- در متن تحلیل از بولت، شماره‌گذاری، ایموجی و بولدکردن کلیدواژه‌ها استفاده نکن.
- استفاده از گیومه فارسی، هر نوع علامت نقل‌قول و قالب بولد Markdown با ** در تمام خروجی ممنوع است. متن را فقط به‌صورت ساده و بدون برجسته‌سازی یا نشانه‌گذاری تزئینی بنویس.
- هیچ عدد، رتبه، روند، علت، علاقه مخاطب یا نتیجه‌ای را نساز؛ همه برداشت‌ها باید به داده‌های واقعی همین سایت متکی باشند.
- اگر داده کافی نیست، محدودیت را صریح و کوتاه بیان کن.
- نام ابزارها و اصطلاحات فنی را در متن نهایی نیاور.
- از واژه‌هایی مثل نرخ کلیک، جایگاه میانگین، نمایش، تعامل، نرخ خروج، کلمه کلیدی و قصد جست‌وجو فقط در صورتی استفاده کن که نتوان مفهوم را ساده‌تر گفت؛ در حالت عادی معنای آن‌ها را با عبارت‌های روزمره توضیح بده.
- به‌جای عبارت‌های تخصصی، از توضیح روشن استفاده کن؛ مثلاً بگو «افراد زیادی صفحه را در گوگل دیده‌اند اما کمتر روی آن کلیک کرده‌اند» نه اینکه فقط یک اصطلاح آماری را نام ببری.
- اگر عددی را می‌آوری، بلافاصله معنای ساده و کاربردی آن را توضیح بده؛ فقط عددها را پشت سر هم ردیف نکن.
- متن را طوری بنویس که صاحب کسب‌وکار بدون آشنایی با سئو یا ابزارهای آماری، منظور و نتیجه را به‌راحتی بفهمد.
- متن را کوتاه، خوانا و بدون تکرار نگه دار.';
 $router=AIProviderFactory::createRouter();
 $result=$router->generate([['role'=>'system','content'=>$system],['role'=>'user','content'=>"اطلاعات عملکرد و بازدید ۶۰ روز اخیر این سایت برای تحلیل مدیریتی:\\n".json_encode($data,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)]],['max_completion_tokens'=>3000,'reasoning_effort'=>'low']);
 $analysis=trim((string)($result['content']??''));if($analysis==='')throw new RuntimeException('Empty AI response');
// Final quality gate: enforce plain Persian text and concise, data-led section headings.
$analysis=str_replace(["**",'__','«','»','“','”','„','‟','"',"'"],'',$analysis);
$analysis=preg_replace('/[\\x{1F000}-\\x{1FAFF}\\x{2600}-\\x{27BF}\\x{FE0F}]/u','',$analysis);
$analysis=preg_replace('/[ \\t]+/u',' ',$analysis);
$analysis=preg_replace('/\\n{3,}/u',"\\n\\n",$analysis);
$analysis=trim($analysis);
$headingLines=[];
if(preg_match_all('/^\\s*#{1,6}\\s*(.+?)\\s*#*\\s*$/mu',$analysis,$headingMatches)){
 $headingLines=$headingMatches[1];
}
if($headingLines){
 $normalizedHeadings=[];
 foreach($headingLines as $index=>$heading){
  $heading=trim(preg_replace('/\\s+/u',' ',$heading));
  if($index===0){$heading='نگاه کلی';}
  elseif(mb_strlen($heading,'UTF-8')>22){$heading=$index===1?'رفتار بازدیدکنندگان':'فرصت‌های مهم سایت';}
  $normalizedHeadings[]=$heading;
 }
 $headingIndex=0;
 $analysis=preg_replace_callback('/^\\s*#{1,6}\\s*(.+?)\\s*#*\\s*$/mu',function($match)use(&$headingIndex,$normalizedHeadings){
  $heading=$normalizedHeadings[$headingIndex]??trim($match[1]);$headingIndex++;
  return '## '.$heading;
 },$analysis);
}

 // Keep execution recommendations in one place only: the structured plan.actions list.
 $analysis=preg_replace('/(?:^|\\n)\\s*#{0,6}\\s*(?:پیشنهادهای اجرایی|راهکارهای اجرایی)\\s*[:：]?[^\\n]*(?:\\n|$)[\\s\\S]*$/u','',$analysis);
 $analysis=trim($analysis);
 tenant_setting_set($pdo,$userId,'gsc_last_analysis',$analysis);
 tenant_setting_set($pdo,$userId,'gsc_last_analysis_at',date(DATE_ATOM));
 $pdo->exec("CREATE TABLE IF NOT EXISTS user_seo_analysis_history (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  site_url VARCHAR(500) NOT NULL DEFAULT '',
  period_start DATE NULL,
  period_end DATE NULL,
  report_data LONGTEXT NOT NULL,
  analysis_text LONGTEXT NOT NULL,
  model VARCHAR(100) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_user_seo_history (user_id, created_at),
  CONSTRAINT fk_user_seo_history_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 // Store the exact Search Console payload used for this analysis, never a stale cached report.
 $savedReport=is_array($input['report_snapshot']??null)?$input['report_snapshot']:$data;
 // Keep the exact report shown in the browser; attach the analysis generated from the same request.
 $savedReport['analysis']=$analysis;
 $savedReport['plan']=['opportunities'=>$opportunities,'actions'=>$executionRecommendations,'pages'=>$pageRecommendations,'articles'=>$articleIdeas,'keywords'=>$keywordPlan,'internal_links'=>$internalLinkPlan,'external_guidance'=>$externalLinkGuidance,'social'=>$socialContentPlan];
 $periodStart=(string)($data['period']['start']??'');
 $periodEnd=(string)($data['period']['end']??'');
 $history=$pdo->prepare('INSERT INTO user_seo_analysis_history (user_id,site_url,period_start,period_end,report_data,analysis_text,model) VALUES (:uid,:site,:start,:end,:report,:analysis,:model)');
 $history->execute([
  'uid'=>$userId,
  'site'=>mb_substr($property,0,500,'UTF-8'),
  'start'=>preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$periodStart)?$periodStart:null,
  'end'=>preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$periodEnd)?$periodEnd:null,
  'report'=>json_encode($savedReport,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
  'analysis'=>$analysis,
  'model'=>(string)($result['model']??'')
 ]);
 // Permanently retain only the five newest SEO reports for this user.
 $cleanup=$pdo->prepare('DELETE FROM user_seo_analysis_history WHERE user_id=:uid AND id NOT IN (SELECT id FROM (SELECT id FROM user_seo_analysis_history WHERE user_id=:keep_uid ORDER BY created_at DESC,id DESC LIMIT 5) AS retained_reports)');
 $cleanup->execute(['uid'=>$userId,'keep_uid'=>$userId]);
 seo_ai_reply(200,['analysis'=>$analysis,'period'=>$data['period'],'plan'=>['opportunities'=>$opportunities,'actions'=>$executionRecommendations,'pages'=>$pageRecommendations,'articles'=>$articleIdeas,'keywords'=>$keywordPlan,'internal_links'=>$internalLinkPlan,'external_guidance'=>$externalLinkGuidance,'social'=>$socialContentPlan],'model'=>$result['model']??'','usage'=>$result['usage']??[]]);
}catch(Throwable $e){$errorId=bin2hex(random_bytes(8));error_log('[SEO AI analysis]['.$errorId.'] '.$e->getMessage());seo_ai_reply(502,['error'=>'تحلیل هوشمند ناموفق بود. شناسه پیگیری: '.$errorId]);}
