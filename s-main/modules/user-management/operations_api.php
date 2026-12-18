<?php
declare(strict_types=1);
ini_set('display_errors','0');
ini_set('display_startup_errors','0');
ini_set('log_errors','1');
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/helpers.php';
require_once dirname(__DIR__, 2) . '/app/security.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/tenant_settings.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function ops_json(int $code, array $data): void { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function ops_public_ip_is_safe(string $ip): bool {
 $packed=@inet_pton($ip);
 if($packed===false||(strlen($packed)===16&&substr($packed,0,12)===str_repeat("\0",10)."\xff\xff"))return false;
 $flags=(strlen($packed)===16?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE;
 return filter_var($ip,FILTER_VALIDATE_IP,$flags)!==false;
}
function ops_openai_public_resolve(): array {
 $host='api.openai.com';$records=@dns_get_record($host,DNS_A|DNS_AAAA);$resolve=[];
 foreach(is_array($records)?$records:[] as $record){
  $ip=(string)($record['ip']??$record['ipv6']??'');if($ip==='')continue;
  if(!ops_public_ip_is_safe($ip))throw new RuntimeException('نشانی شبکه سرویس هوش مصنوعی عمومی نیست.');
  $resolve[]=$host.':443:'.(str_contains($ip,':')?'['.$ip.']':$ip);
 }
 $resolve=array_values(array_unique($resolve));
 if(!$resolve)throw new RuntimeException('نشانی عمومی سرویس هوش مصنوعی قابل تأیید نیست.');
 return $resolve;
}
function ops_openai_base_url(string $baseUrl): string {
 $parts=parse_url(trim($baseUrl));
 if(!is_array($parts)||strtolower((string)($parts['scheme']??''))!=='https'||strtolower((string)($parts['host']??''))!=='api.openai.com'||(int)($parts['port']??443)!==443||rtrim((string)($parts['path']??''),'/')!=='/v1'||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment']))throw new RuntimeException('نشانی سرویس هوش مصنوعی معتبر نیست.');
 return 'https://api.openai.com/v1';
}
function ops_openai_add_multi_request($multi,string $key,array $payload,string $baseUrl,string $apiKey,array &$handles,array &$buffers,array &$tooLarge,int $timeout=90): void {
 $payloadJson=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
 if(strlen($payloadJson)>20*1024*1024)throw new RuntimeException('حجم درخواست مدل هوش مصنوعی بیش از حد مجاز است.');
 $maxResponseBytes=2*1024*1024;$buffers[$key]='';$tooLarge[$key]=false;
 $ch=curl_init($baseUrl.'/chat/completions');
 curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>$timeout,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RESOLVE=>ops_openai_public_resolve(),CURLOPT_MAXFILESIZE=>$maxResponseBytes,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$apiKey],CURLOPT_POSTFIELDS=>$payloadJson,CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$buffers,&$tooLarge,$key,$maxResponseBytes){$length=strlen($chunk);if(strlen($buffers[$key])+$length>$maxResponseBytes){$tooLarge[$key]=true;return 0;}$buffers[$key].=$chunk;return $length;}]);
 curl_multi_add_handle($multi,$ch);$handles[$key]=$ch;
}
function ops_wordpress_target(string $siteUrl): array {
 $parts=parse_url(trim($siteUrl));
 if(!is_array($parts))throw new RuntimeException('آدرس اتصال وردپرس معتبر نیست.');
 $scheme=strtolower((string)($parts['scheme']??''));$rawHost=strtolower(trim((string)($parts['host']??''),'[]'));if($rawHost!==rtrim($rawHost,'.'))throw new RuntimeException('نام دامنه وردپرس با نقطه پایانی مجاز نیست.');$host=$rawHost;$port=(int)($parts['port']??($scheme==='https'?443:80));
 if(!in_array($scheme,['http','https'],true)||$host===''||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||preg_match('/[\x00-\x20\x7f]/',$siteUrl))throw new RuntimeException('آدرس اتصال وردپرس معتبر نیست.');
 if($scheme!=='https'||$port!==443)throw new RuntimeException('اتصال عملیاتی وردپرس باید HTTPS روی پورت ۴۴۳ باشد.');
 if(in_array($host,['localhost','127.0.0.1','::1'],true)||str_ends_with($host,'.localhost')||str_ends_with($host,'.local'))throw new RuntimeException('میزبان محلی برای بررسی اتصال وردپرس مجاز نیست.');
 if(filter_var($host,FILTER_VALIDATE_IP)){
  if(!ops_public_ip_is_safe($host))throw new RuntimeException('IP خصوصی یا رزروشده برای اتصال وردپرس مجاز نیست.');
  return ['local'=>false,'resolve'=>[],'scheme'=>$scheme];
 }
 if(preg_match('/[^a-z0-9.-]/',$host)||strpos($host,'.')===false)throw new RuntimeException('نام دامنه وردپرس معتبر نیست.');
 $entries=[];
 foreach([DNS_A,DNS_AAAA] as $type){
  $records=@dns_get_record($host,$type);
  foreach(is_array($records)?$records:[] as $record){
   $ip=$type===DNS_A?(string)($record['ip']??''):(string)($record['ipv6']??'');
   if($ip==='')continue;
   if(!ops_public_ip_is_safe($ip))throw new RuntimeException('دامنه وردپرس به IP خصوصی یا رزروشده متصل است.');
   $entries[]=$type===DNS_A?$host.':443:'.$ip:$host.':443:['.$ip.']';
  }
 }
 $entries=array_values(array_unique($entries));
 if(!$entries)throw new RuntimeException('IP عمومی دامنه وردپرس قابل تأیید نیست.');
 return ['local'=>false,'resolve'=>$entries,'scheme'=>$scheme];
}
function ops_description_feedback_schema(PDO $pdo): void {
 $pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_description_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,topic_id BIGINT UNSIGNED NOT NULL,model_name VARCHAR(120) NOT NULL,feedback_type VARCHAR(16) NOT NULL,score SMALLINT NOT NULL DEFAULT 0,original_text TEXT NULL,edited_text TEXT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),KEY idx_description_model_score(model_name,created_at),KEY idx_description_examples(feedback_type,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function ops_generate_social_description(PDO $pdo,int $uid,int $operationId,int $topicId,string $excludeModel=''): array {
 ops_description_feedback_schema($pdo);$allowed=['gpt-6-luna','gpt-4o-mini','gpt-5.6-luna'];
 $routingStmt=$pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key='ai_task_routing' LIMIT 1");$routingStmt->execute();$routing=json_decode((string)$routingStmt->fetchColumn(),true);
 $configured=is_array($routing)&&isset($routing['description_models'])&&is_array($routing['description_models'])?$routing['description_models']:$allowed;$models=array_values(array_unique(array_filter($configured,static fn($m)=>is_string($m)&&in_array($m,$allowed,true))));if(!$models)throw new RuntimeException('هیچ مدلی برای تولید توضیح کوتاه فعال نیست.');
 $scores=array_fill_keys($models,50);$scoreStmt=$pdo->query("SELECT model_name,SUM(score) AS total_score FROM content_operation_description_feedback GROUP BY model_name");foreach($scoreStmt->fetchAll(PDO::FETCH_ASSOC) as $row){$name=(string)$row['model_name'];if(isset($scores[$name]))$scores[$name]=max(0,50+(int)$row['total_score']);}
 $candidates=array_values(array_filter($models,static fn($m)=>($scores[$m]??0)>0));if($excludeModel!==''&&count($candidates)>1){$other=array_values(array_filter($candidates,static fn($m)=>$m!==$excludeModel));if($other)$candidates=$other;}if(!$candidates)throw new RuntimeException('امتیاز همه مدل‌های توضیح کوتاه صفر شده است.');
 $total=array_sum(array_map(static fn($m)=>(int)$scores[$m],$candidates));$pick=random_int(1,$total);$model=$candidates[0];foreach($candidates as $candidate){$pick-=(int)$scores[$candidate];if($pick<=0){$model=$candidate;break;}}
 $topicStmt=$pdo->prepare("SELECT title,social_title,social_description FROM content_operation_topics WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status='final' LIMIT 1");$topicStmt->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);$topic=$topicStmt->fetch(PDO::FETCH_ASSOC);if(!$topic)throw new RuntimeException('موضوع در صف نهایی پیدا نشد.');
 $examplesStmt=$pdo->prepare("SELECT original_text,edited_text FROM content_operation_description_feedback WHERE user_id=:uid AND feedback_type='edit' AND edited_text IS NOT NULL AND TRIM(edited_text)<>'' ORDER BY id DESC LIMIT 4");$examplesStmt->execute(['uid'=>$uid]);$examples=[];foreach($examplesStmt->fetchAll(PDO::FETCH_ASSOC) as $example)$examples[]='متن اولیه: '.(string)$example['original_text']."\nنسخه اصلاح‌شده مطلوب: ".(string)$example['edited_text'];
 $prompt='توضیح فعلی را برای دقیقاً همان موضوع بازنویسی و بهتر کن؛ موضوع یا محصول تازه‌ای پیشنهاد نده. یک توضیح کوتاه فارسی برای کپشن شبکه اجتماعی، حدود ۱۴۰ تا ۱۶۰ نویسه، طبیعی و جذاب بنویس که مخاطب را به خواندن مقاله ترغیب کند و تیتر را عیناً تکرار نکند. نام محصول، برند، مدل و عبارت‌های مشخص موجود در تیتر یا متن فعلی را حفظ کن و حذف یا جایگزین نکن. فقط بر پایه اطلاعات داده‌شده بنویس و هیچ ویژگی، آمار یا ادعای تأییدنشده‌ای نساز. بدون هشتگ، ایموجی، لینک و عبارت «مشاهده در وب‌سایت». فقط متن نهایی را برگردان.'."\nتیتر مقاله: ".(string)$topic['title']."\nتیتر سوشال: ".(string)$topic['social_title']."\nتوضیح فعلی برای اصلاح: ".(string)($topic['social_description']??'');if($examples)$prompt.="\n\nنمونه‌هایی از اصلاحات قبلی کاربر؛ از سبک نسخه اصلاح‌شده الگو بگیر و متن را عیناً کپی نکن:\n".implode("\n---\n",$examples);
 require_once dirname(__DIR__,2).'/modules/dashboard/services/AIProviderFactory.php';$router=AIProviderFactory::createRouter(['timeout'=>60,'max_retries'=>1]);$result=$router->generate([['role'=>'user','content'=>$prompt]],['model'=>$model,'single_attempt'=>true,'max_completion_tokens'=>180]);
 $description=trim((string)($result['content']??''));$description=preg_replace('/^\s*```(?:text)?\s*|\s*```\s*$/u','',$description)??$description;$description=trim($description);if($description===''||mb_strlen($description,'UTF-8')>220)throw new RuntimeException('توضیح کوتاه معتبر تولید نشد.');
 $save=$pdo->prepare("UPDATE content_operation_topics SET social_description=:description,social_description_model=:model,social_description_status='ready' WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status='final'");$save->execute(['description'=>$description,'model'=>$model,'id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);return ['description'=>$description,'model'=>$model];
}
function ops_output_feedback_schema(PDO $pdo): void {
 $pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_output_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,topic_id BIGINT UNSIGNED NOT NULL,slot VARCHAR(24) NOT NULL,model_name VARCHAR(120) NOT NULL,feedback_type VARCHAR(16) NOT NULL,score SMALLINT NOT NULL DEFAULT 0,output_hash CHAR(64) NOT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_output_feedback(user_id,topic_id,slot,model_name,feedback_type,output_hash),KEY idx_output_model_score(model_name,slot,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function ops_output_model(PDO $pdo,array $models,string $slot,string $exclude=''): string {
 ops_output_feedback_schema($pdo);$models=array_values(array_unique(array_filter($models,static fn($m)=>is_string($m)&&preg_match('/^[a-zA-Z0-9._-]{2,120}$/',$m))));$scores=array_fill_keys($models,50);
 if($models){$marks=implode(',',array_fill(0,count($models),'?'));$stmt=$pdo->prepare("SELECT model_name,SUM(score) AS total_score FROM content_operation_output_feedback WHERE slot=? AND model_name IN ($marks) GROUP BY model_name");$stmt->execute(array_merge([$slot],$models));foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $row){$name=(string)$row['model_name'];if(isset($scores[$name]))$scores[$name]=max(0,50+(int)$row['total_score']);}if(in_array($slot,['article','social'],true)){try{$legacy=$pdo->prepare("SELECT model_name,SUM(score) AS total_score FROM content_operation_model_feedback WHERE slot=? AND model_name IN (".$marks.") GROUP BY model_name");$legacy->execute(array_merge([$slot],$models));foreach($legacy->fetchAll(PDO::FETCH_ASSOC) as $row){$name=(string)$row['model_name'];if(isset($scores[$name]))$scores[$name]=max(0,$scores[$name]+(int)$row['total_score']);}}catch(Throwable $legacyError){error_log('[Legacy title feedback scores] '.$legacyError->getMessage());}}}
 $eligible=array_values(array_filter($models,static fn($m)=>($scores[$m]??0)>0));if($exclude!==''&&count($eligible)>1){$other=array_values(array_filter($eligible,static fn($m)=>$m!==$exclude));if($other)$eligible=$other;}if(!$eligible)throw new RuntimeException('هیچ مدل فعالی برای این خروجی باقی نمانده است.');
 $total=array_sum(array_map(static fn($m)=>(int)$scores[$m],$eligible));$pick=random_int(1,$total);foreach($eligible as $model){$pick-=$scores[$model];if($pick<=0)return $model;}return $eligible[0];
}
function ops_next_task_model(PDO $pdo,array $routing,string $modelsKey,array $allowed,string $counterKey,string $avoidModel=''): string {
 $configured=$routing[$modelsKey]??$allowed;
 if(!is_array($configured))$configured=$allowed;
 $models=array_values(array_unique(array_filter($configured,static fn($model):bool=>is_string($model)&&in_array($model,$allowed,true))));
 if(!$models)$models=$allowed;
 if($avoidModel!==''&&count($models)>1){$different=array_values(array_filter($models,static fn($candidate)=>$candidate!==$avoidModel));if($different)$models=$different;}
 $pdo->exec("INSERT INTO app_settings(setting_key,setting_value,updated_at) VALUES(".$pdo->quote($counterKey).",'0',NOW()) ON DUPLICATE KEY UPDATE setting_key=VALUES(setting_key)");
 $pdo->exec("UPDATE app_settings SET setting_value=CAST(LAST_INSERT_ID(CAST(setting_value AS UNSIGNED)+1) AS CHAR),updated_at=NOW() WHERE setting_key=".$pdo->quote($counterKey));
 $index=(int)$pdo->query("SELECT LAST_INSERT_ID()")->fetchColumn();
 return $models[($index-1)%count($models)];
}
function ops_record_output_feedback(PDO $pdo,int $uid,int $oid,int $topicId,string $slot,string $model,string $text,string $type,int $score): void {
 if($model===''||trim($text)==='')return;ops_output_feedback_schema($pdo);$hash=hash('sha256',trim($text));$stmt=$pdo->prepare("INSERT IGNORE INTO content_operation_output_feedback(user_id,operation_id,topic_id,slot,model_name,feedback_type,score,output_hash) VALUES(:uid,:oid,:topic,:slot,:model,:type,:score,:hash)");$stmt->execute(['uid'=>$uid,'oid'=>$oid,'topic'=>$topicId,'slot'=>$slot,'model'=>$model,'type'=>$type,'score'=>$score,'hash'=>$hash]);
}
function ops_image_style_library_enabled(): bool {
 $legacy=dirname(__DIR__,2).'/storage/private/image-style-library/settings.json';$path=app_global_json_path('image-style-library/settings.json');if(is_file($legacy))$path=app_json_path_from_legacy($legacy);
 if(!is_file($path))return true;
 try{$settings=ops_read_json_array($path,'تنظیمات کتابخانه سبک');}
 catch(Throwable $e){error_log('[Image style library settings] '.$e->getMessage());return true;}
 return ($settings['use_in_operations']??true)!==false;
}
function ops_read_site_owner_key(string $path): string {
 if(is_link($path)||!is_file($path))return '';
 $handle=@fopen($path,'rb');if(!$handle)return '';
 try{
  $pathStat=@lstat($path);$handleStat=@fstat($handle);
  if(is_link($path)||!is_array($pathStat)||!is_array($handleStat)||(($pathStat['mode']&0170000)!==0100000)
   ||(int)$pathStat['dev']!==(int)$handleStat['dev']||(int)$pathStat['ino']!==(int)$handleStat['ino']||(int)$handleStat['size']>80)return '';
  $value=stream_get_contents($handle,81);$afterStat=@fstat($handle);$pathAfter=@lstat($path);
  if(!is_string($value)||strlen($value)>80||!is_array($afterStat)||(int)$afterStat['size']!==(int)$handleStat['size']
   ||is_link($path)||!is_array($pathAfter)||(int)$pathAfter['dev']!==(int)$handleStat['dev']||(int)$pathAfter['ino']!==(int)$handleStat['ino'])return '';
  $value=trim($value);
  return preg_match('/^[a-f0-9]{64}$/',$value)===1?$value:'';
 }finally{fclose($handle);}
}
function ops_read_image_bytes(string $path, int $maxBytes): ?array {
 if($maxBytes<1||is_link($path)||!is_file($path))return null;
 $handle=@fopen($path,'rb');if(!$handle)return null;
 try{
  $pathStat=@lstat($path);$handleStat=@fstat($handle);
  if(is_link($path)||!is_array($pathStat)||!is_array($handleStat)||(($pathStat['mode']&0170000)!==0100000)
   ||(int)$pathStat['dev']!==(int)$handleStat['dev']||(int)$pathStat['ino']!==(int)$handleStat['ino']
   ||(int)$handleStat['size']<1||(int)$handleStat['size']>$maxBytes)return null;
  $bytes=stream_get_contents($handle,$maxBytes+1);$afterStat=@fstat($handle);$pathAfter=@lstat($path);
  if(!is_string($bytes)||strlen($bytes)!==(int)$handleStat['size']||strlen($bytes)>$maxBytes
   ||!is_array($afterStat)||(int)$afterStat['size']!==(int)$handleStat['size']
   ||is_link($path)||!is_array($pathAfter)||(int)$pathAfter['dev']!==(int)$handleStat['dev']||(int)$pathAfter['ino']!==(int)$handleStat['ino'])return null;
  $info=@getimagesizefromstring($bytes);$mime=(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
  if(!is_array($info)||!in_array($mime,['image/webp','image/jpeg','image/png'],true)||($info['mime']??'')!==$mime
   ||(int)($info[0]??0)<1||(int)($info[1]??0)<1||(int)$info[0]>6000||(int)$info[1]>6000||((int)$info[0]*(int)$info[1])>25000000)return null;
  return ['bytes'=>$bytes,'mime'=>$mime];
 }finally{fclose($handle);}
}
function ops_send_private_image(string $path, string $downloadName): void {
 if(is_link($path)||!is_file($path)){http_response_code(404);exit;}
 $handle=@fopen($path,'rb');
 if(!$handle){http_response_code(404);exit;}
 try{
  $pathStat=@lstat($path);$handleStat=@fstat($handle);$maxBytes=25*1024*1024;
  if(is_link($path)||!is_array($pathStat)||!is_array($handleStat)||(($pathStat['mode']&0170000)!==0100000)
   ||(int)$pathStat['dev']!==(int)$handleStat['dev']||(int)$pathStat['ino']!==(int)$handleStat['ino']
   ||(int)$handleStat['size']<1||(int)$handleStat['size']>$maxBytes){http_response_code(404);exit;}
  $bytes=stream_get_contents($handle,$maxBytes+1);$afterStat=@fstat($handle);$pathAfter=@lstat($path);
  if(!is_string($bytes)||strlen($bytes)!==(int)$handleStat['size']||strlen($bytes)>$maxBytes
   ||!is_array($afterStat)||(int)$afterStat['size']!==(int)$handleStat['size']
   ||is_link($path)||!is_array($pathAfter)||(int)$pathAfter['dev']!==(int)$handleStat['dev']||(int)$pathAfter['ino']!==(int)$handleStat['ino']){http_response_code(404);exit;}
  $info=@getimagesizefromstring($bytes);$mime=(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
  if(!is_array($info)||!in_array($mime,['image/jpeg','image/png','image/webp'],true)||($info['mime']??'')!==$mime
   ||(int)($info[0]??0)<1||(int)($info[1]??0)<1||(int)$info[0]>6000||(int)$info[1]>6000||((int)$info[0]*(int)$info[1])>25000000){http_response_code(415);exit;}
  header('Content-Type: '.$mime);header('Content-Length: '.(string)strlen($bytes));header('X-Content-Type-Options: nosniff');
  header('Cache-Control: private, no-store');header('Content-Disposition: inline; filename="'.$downloadName.'"');
  echo $bytes;exit;
 }finally{fclose($handle);}
}
function ops_safe_image_path(string $directory, string $filename, ?string $expectedRoot = null): ?string {
 if($filename===''||basename($filename)!==$filename||is_link($directory)||is_link($directory.DIRECTORY_SEPARATOR.$filename)||($expectedRoot!==null&&is_link($expectedRoot)))return null;
 $rootLimit=realpath($expectedRoot??$directory);$root=realpath($directory);$real=realpath($directory.DIRECTORY_SEPARATOR.$filename);
 if(!$rootLimit||!$root||!$real||($root!==$rootLimit&&strpos($root,$rootLimit.DIRECTORY_SEPARATOR)!==0)||strpos($real,$root.DIRECTORY_SEPARATOR)!==0||!is_file($real))return null;
 return $real;
}
function ops_operation_image_directory(string $base, int $userId, int $operationId, bool $create = false): ?array {
 if($userId<1||$operationId<1)return null;
 $uploadRoot=$base.'/user_uploads';$userRoot=$uploadRoot.'/user_'.$userId;$operationsRoot=$userRoot.'/operations';$directory=$operationsRoot.'/'.$operationId;
 foreach([$uploadRoot,$userRoot,$operationsRoot,$directory] as $candidate)if(is_link($candidate))return null;
 if(!is_dir($uploadRoot))return null;
 if($create){
  foreach([$userRoot,$operationsRoot,$directory] as $candidate){
   if(!is_dir($candidate)&&!@mkdir($candidate,0775)&&!is_dir($candidate))return null;
   if(is_link($candidate))return null;
  }
 }
 if(!is_dir($directory))return null;
 $realUploadRoot=realpath($uploadRoot);$realUserRoot=realpath($userRoot);$realOperationsRoot=realpath($operationsRoot);$realDirectory=realpath($directory);
 if(!$realUploadRoot||!$realUserRoot||!$realOperationsRoot||!$realDirectory
  ||$realUserRoot!==$realUploadRoot.DIRECTORY_SEPARATOR.'user_'.$userId
  ||$realOperationsRoot!==$realUserRoot.DIRECTORY_SEPARATOR.'operations'
  ||$realDirectory!==$realOperationsRoot.DIRECTORY_SEPARATOR.$operationId)return null;
 return ['user_root'=>$realUserRoot,'directory'=>$realDirectory];
}
function ops_protect_private_image_directory(string $directory): bool {
 $accessFile=$directory.DIRECTORY_SEPARATOR.'.htaccess';
 if(is_link($accessFile))return false;
 if(!is_file($accessFile)){
  $handle=@fopen($accessFile,'x');
  if($handle){
   $rules="Options -Indexes\nRequire all denied\nDeny from all\n";$offset=0;$length=strlen($rules);$ok=true;
   while($offset<$length){$written=fwrite($handle,substr($rules,$offset));if($written===false||$written===0){$ok=false;break;}$offset+=$written;}
   if($ok)$ok=fflush($handle);
   fclose($handle);
   if(!$ok){if(!is_link($accessFile)&&is_file($accessFile))@unlink($accessFile);return false;}
   if(!is_link($accessFile))@chmod($accessFile,0644);
  }
 }
 if(is_link($accessFile)||!is_file($accessFile))return false;
 $accessHandle=@fopen($accessFile,'rb');
 if(!$accessHandle)return false;
 try{
  $pathStat=@lstat($accessFile);$handleStat=@fstat($accessHandle);
  if(is_link($accessFile)||!is_array($pathStat)||!is_array($handleStat)||(($pathStat['mode']&0170000)!==0100000)||(int)$pathStat['dev']!==(int)$handleStat['dev']||(int)$pathStat['ino']!==(int)$handleStat['ino']||(int)$handleStat['size']>4096)return false;
  $content=stream_get_contents($accessHandle,4097);
  return is_string($content)&&strlen($content)<=4096&&strpos($content,'Require all denied')!==false&&strpos($content,'Deny from all')!==false;
 }finally{fclose($accessHandle);}
}
function ops_read_json_array(string $path, string $label): array {
 if(is_link($path))throw new RuntimeException($label.' نمی‌تواند symlink باشد.');
 if(!file_exists($path))return [];
 if(!is_file($path))throw new RuntimeException($label.' مسیر فایل عادی نیست.');
 $maxBytes=5*1024*1024;$size=@filesize($path);
 if(!is_int($size)||$size<0||$size>$maxBytes)throw new RuntimeException($label.' از سقف ۵ مگابایت بیشتر است.');
 $handle=@fopen($path,'rb');
 if(!$handle)throw new RuntimeException('خواندن '.$label.' ناموفق بود؛ اطلاعات قبلی حفظ شد.');
 try {
  $pathStat=@lstat($path);$handleStat=@fstat($handle);
  if(is_link($path)||!is_array($pathStat)||!is_array($handleStat)||(($pathStat['mode']&0170000)!==0100000)||(int)$pathStat['dev']!==(int)$handleStat['dev']||(int)$pathStat['ino']!==(int)$handleStat['ino'])throw new RuntimeException($label.' هنگام بازکردن تغییر کرده یا فایل عادی نیست.');
  if(!flock($handle,LOCK_SH))throw new RuntimeException('قفل خواندن '.$label.' ناموفق بود.');
  $raw=stream_get_contents($handle,$maxBytes+1);
  if(!is_string($raw)||strlen($raw)>$maxBytes)throw new RuntimeException($label.' از سقف ۵ مگابایت بیشتر است.');
  $data=json_decode($raw,true);
  if(!is_array($data))throw new RuntimeException($label.' خراب است؛ برای جلوگیری از نادیده‌گرفتن اطلاعات، تولید متوقف شد.');
  flock($handle,LOCK_UN);fclose($handle);return $data;
 } catch(Throwable $e) {
  if(is_resource($handle)){flock($handle,LOCK_UN);fclose($handle);}
  throw $e;
 }
}
function ops_open_lock(string $path, int $operation, string $label) {
 if(is_link($path)||is_link(dirname($path)))throw new RuntimeException($label.' نمی‌تواند symlink باشد.');
 $handle=@fopen($path,'c');
 if(!$handle)throw new RuntimeException($label.' در دسترس نیست.');
 $pathStat=@lstat($path);$handleStat=@fstat($handle);
 if(is_link($path)||!is_array($pathStat)||!is_array($handleStat)||(($pathStat['mode']&0170000)!==0100000)||(int)$pathStat['dev']!==(int)$handleStat['dev']||(int)$pathStat['ino']!==(int)$handleStat['ino']){
  fclose($handle);throw new RuntimeException($label.' معتبر نیست.');
 }
 if(!flock($handle,$operation)){fclose($handle);throw new RuntimeException('قفل '.$label.' ناموفق بود.');}
 $pathStat=@lstat($path);$handleStat=@fstat($handle);
 if(is_link($path)||!is_array($pathStat)||!is_array($handleStat)||(int)$pathStat['dev']!==(int)$handleStat['dev']||(int)$pathStat['ino']!==(int)$handleStat['ino']){
  flock($handle,LOCK_UN);fclose($handle);throw new RuntimeException($label.' هنگام قفل‌گذاری تغییر کرده است.');
 }
 return $handle;
}
function ops_merge_upload_text_cache(string $manifestPath, array $updates): void {
 if(!$updates)return;
 $directory=dirname($manifestPath);
 $lockPath=$directory.'/.uploads-index.lock';
 $lock=ops_open_lock($lockPath,LOCK_EX,'فایل قفل فهرست فایل‌های مرجع');
 $temporary='';
 try{
  $current=ops_read_json_array($manifestPath,'فهرست فایل‌های مرجع');
  foreach($current as &$doc){
   if(!is_array($doc))continue;
   $filename=(string)($doc['filename']??'');
   if($filename!==''&&array_key_exists($filename,$updates)&&trim((string)($doc['extracted_text']??''))===''){
    $doc['extracted_text']=$updates[$filename];
    $doc['text_cached_at']=date(DATE_ATOM);
   }
  }
  unset($doc);
  $json=json_encode(array_values($current),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  if(!is_string($json))throw new RuntimeException('رمزگذاری فهرست فایل‌های مرجع ناموفق بود.');
  $temporary=@tempnam($directory,'.uploads-index-');
  if(!is_string($temporary)||$temporary==='')throw new RuntimeException('ساخت فایل موقت فهرست فایل‌های مرجع ناموفق بود.');
  $out=@fopen($temporary,'wb');
  if(!$out)throw new RuntimeException('نوشتن فایل موقت فهرست فایل‌های مرجع ناموفق بود.');
  try{
   $offset=0;$length=strlen($json);
   while($offset<$length){$written=fwrite($out,substr($json,$offset));if($written===false||$written===0)throw new RuntimeException('نوشتن کامل فهرست فایل‌های مرجع ناموفق بود.');$offset+=$written;}
   if(!fflush($out))throw new RuntimeException('تکمیل نوشتن فهرست فایل‌های مرجع ناموفق بود.');
  }finally{fclose($out);}
  @chmod($temporary,0600);
  if(!@rename($temporary,$manifestPath))throw new RuntimeException('جایگزینی امن فهرست فایل‌های مرجع ناموفق بود.');
  $temporary='';
 }finally{
  if($temporary!==''&&is_file($temporary))@unlink($temporary);
  flock($lock,LOCK_UN);fclose($lock);
 }
}
function ops_schema(PDO $pdo): void {
 $pdo->exec("CREATE TABLE IF NOT EXISTS content_operations (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,status VARCHAR(24) NOT NULL DEFAULT 'active',topic_count SMALLINT UNSIGNED NOT NULL DEFAULT 5,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_content_operations_user(user_id),KEY idx_content_operations_status(status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_topics (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,operation_id BIGINT UNSIGNED NOT NULL,user_id BIGINT UNSIGNED NOT NULL,position_no SMALLINT UNSIGNED NOT NULL,title VARCHAR(500) NOT NULL,social_title VARCHAR(500) NOT NULL DEFAULT '',image_prompt TEXT NOT NULL,style_reference_id VARCHAR(100) NOT NULL DEFAULT '',product_reference_ids TEXT NULL,article_image_path VARCHAR(1000) NOT NULL DEFAULT '',social_image_path VARCHAR(1000) NOT NULL DEFAULT '',created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_operation_position(operation_id,position_no),KEY idx_topics_user(user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_topic_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,topic_id BIGINT UNSIGNED NOT NULL,topic_title VARCHAR(500) NOT NULL DEFAULT '',position_no SMALLINT UNSIGNED NOT NULL DEFAULT 0,reasons LONGTEXT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),KEY idx_topic_feedback_user(user_id),KEY idx_topic_feedback_topic(topic_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_title_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,topic_id BIGINT UNSIGNED NOT NULL,slot VARCHAR(16) NOT NULL,feedback_type VARCHAR(16) NOT NULL,feedback_value TINYINT(1) NOT NULL DEFAULT 0,original_text TEXT NULL,edited_text TEXT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_title_feedback(user_id,topic_id,slot,feedback_type),KEY idx_title_feedback_user(user_id,created_at),KEY idx_title_feedback_slot(user_id,slot,feedback_type)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_topic_history (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,site_key CHAR(64) NOT NULL,title VARCHAR(500) NOT NULL,title_hash CHAR(64) NOT NULL,source VARCHAR(32) NOT NULL DEFAULT 'published',source_id BIGINT UNSIGNED NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_topic_history(user_id,site_key,title_hash),KEY idx_topic_history_user(user_id,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS ai_usage_logs (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,provider VARCHAR(60) NOT NULL DEFAULT '',model VARCHAR(120) NOT NULL DEFAULT '',request_id VARCHAR(120) NULL,input_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,output_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,total_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,cached_input_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),KEY idx_ai_usage_user_date(user_id,created_at),KEY idx_ai_usage_operation(operation_id),KEY idx_ai_usage_request(request_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $styleColumn=$pdo->query("SHOW COLUMNS FROM content_operation_topics LIKE 'style_reference_id'")->fetch(PDO::FETCH_ASSOC);
 if(!$styleColumn)$pdo->exec("ALTER TABLE content_operation_topics ADD COLUMN style_reference_id VARCHAR(100) NOT NULL DEFAULT '' AFTER image_prompt");
 $productColumn=$pdo->query("SHOW COLUMNS FROM content_operation_topics LIKE 'product_reference_ids'")->fetch(PDO::FETCH_ASSOC);
 if(!$productColumn)$pdo->exec("ALTER TABLE content_operation_topics ADD COLUMN product_reference_ids LONGTEXT NULL AFTER style_reference_id");
 $socialTitleColumn=$pdo->query("SHOW COLUMNS FROM content_operation_topics LIKE 'social_title'")->fetch(PDO::FETCH_ASSOC);if(!$socialTitleColumn)$pdo->exec("ALTER TABLE content_operation_topics ADD COLUMN social_title VARCHAR(500) NOT NULL DEFAULT '' AFTER title");
 $ratingColumn=$pdo->query("SHOW COLUMNS FROM content_operation_topics LIKE 'rating'")->fetch(PDO::FETCH_ASSOC);if(!$ratingColumn)$pdo->exec("ALTER TABLE content_operation_topics ADD COLUMN rating TINYINT UNSIGNED NOT NULL DEFAULT 0");
 foreach(['social_prompt'=>'LONGTEXT NULL','article_prompt'=>'LONGTEXT NULL','social_reference_ids'=>'LONGTEXT NULL','article_reference_ids'=>'LONGTEXT NULL','queue_status'=>"VARCHAR(24) NOT NULL DEFAULT 'action'",'social_description'=>'TEXT NULL','social_description_status'=>"VARCHAR(20) NOT NULL DEFAULT 'pending'",'article_title_model'=>"VARCHAR(120) NOT NULL DEFAULT ''",'social_title_model'=>"VARCHAR(120) NOT NULL DEFAULT ''",'article_prompt_model'=>"VARCHAR(120) NOT NULL DEFAULT ''",'social_prompt_model'=>"VARCHAR(120) NOT NULL DEFAULT ''"] as $column=>$definition){$exists=$pdo->query("SHOW COLUMNS FROM content_operation_topics LIKE ".$pdo->quote($column))->fetch(PDO::FETCH_ASSOC);if(!$exists)$pdo->exec("ALTER TABLE content_operation_topics ADD COLUMN `$column` $definition");}
$pdo->exec("UPDATE content_operation_topics SET queue_status='final' WHERE queue_status='action' AND article_image_path<>'' AND social_image_path<>''");
}
$opsActionInput=$_POST['action']??'request';
$opsAction=is_string($opsActionInput)?$opsActionInput:'';
try {
 if (!$pdo instanceof PDO) ops_json(500,['success'=>false,'message'=>'دیتابیس در دسترس نیست.']);
 auth_ensure_schema($pdo); $me=auth_current_user($pdo);
 if (!$me) ops_json(401,['success'=>false,'message'=>'لطفاً دوباره وارد شوید.']);
 ops_schema($pdo);
 if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['view_logo'])) {
  if (($me['role'] ?? '') !== 'admin') { http_response_code(403); exit; }
  $uid=filter_var($_GET['view_logo'],FILTER_VALIDATE_INT);
  if(!$uid||$uid<1){http_response_code(400);exit;}
  $active=$pdo->prepare("SELECT id FROM content_operations WHERE user_id=:uid AND status='active' LIMIT 1");
  $active->execute(['uid'=>$uid]);
  if(!$active->fetchColumn()){http_response_code(404);exit;}
  $siteUrl=rtrim(trim(tenant_setting_get($pdo,(int)$uid,'wp_site_url')),'/');
  $profileStmt=$pdo->prepare('SELECT profile_details FROM wp_publishing_settings WHERE user_id=:uid AND site_key=:site LIMIT 1');
  $profileStmt->execute(['uid'=>$uid,'site'=>tenant_site_key($pdo,(int)$uid,$siteUrl)]);
  $profile=json_decode((string)$profileStmt->fetchColumn(),true);if(!is_array($profile)||($profile['use_brand_logo']??'1')==='0'){http_response_code(404);exit;}
  $base=dirname(__DIR__,2);$uploadRoot=$base.'/user_uploads';$userRoot=$uploadRoot.'/user_'.$uid;$dir=$userRoot.'/brand_logo';
  if(is_link($uploadRoot)||is_link($userRoot)||is_link($dir)){http_response_code(404);exit;}
  $realUploadRoot=realpath($uploadRoot);$realUserRoot=realpath($userRoot);$root=realpath($dir);
  if(!$realUploadRoot||!$realUserRoot||!$root||$realUserRoot!==$realUploadRoot.DIRECTORY_SEPARATOR.'user_'.$uid||$root!==$realUserRoot.DIRECTORY_SEPARATOR.'brand_logo'){http_response_code(404);exit;}
  $matches=glob($dir.'/brand.{png,jpg,webp}',GLOB_BRACE) ?: [];
  $full=$matches[0]??'';$real=$full!==''?realpath($full):false;
  if(!$real||is_link($full)||strpos($real,$root.DIRECTORY_SEPARATOR)!==0||!is_file($real)){http_response_code(404);exit;}
  ops_send_private_image($real,'brand-logo');
 }
 if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['view_image'])) {
  if (($me['role'] ?? '') !== 'admin') { http_response_code(403); exit; }
  $topicId=filter_var($_GET['view_image'],FILTER_VALIDATE_INT);$uid=filter_var($_GET['user_id']??null,FILTER_VALIDATE_INT);$slot=(string)($_GET['slot']??'');
  if(!$topicId||!$uid||!in_array($slot,['article','social'],true)){http_response_code(400);exit;}
  $column=$slot==='article'?'article_image_path':'social_image_path';$q=$pdo->prepare("SELECT t.$column AS image_path,t.operation_id FROM content_operation_topics t JOIN content_operations o ON o.id=t.operation_id WHERE t.id=:id AND t.user_id=:uid AND o.status='active' LIMIT 1");$q->execute(['id'=>$topicId,'uid'=>$uid]);$imageRow=$q->fetch(PDO::FETCH_ASSOC);$path=(string)($imageRow['image_path']??'');$operationId=(int)($imageRow['operation_id']??0);
  $expected='user_uploads/user_'.$uid.'/operations/'.$operationId.'/';if($operationId<1||$path===''||strpos($path,$expected)!==0||basename(substr($path,strlen($expected)))!==substr($path,strlen($expected))){http_response_code(404);exit;}
  $base=dirname(__DIR__,2);$full=$base.'/'.$path;$imageDirectory=ops_operation_image_directory($base,(int)$uid,$operationId,false);$real=realpath($full);
  if(!$imageDirectory||!$real||is_link($full)||strpos($real,$imageDirectory['directory'].DIRECTORY_SEPARATOR)!==0||!is_file($real)){http_response_code(404);exit;}
  ops_send_private_image($real,'operation-image');
 }
 if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['view_reference'])) {
  if (($me['role'] ?? '') !== 'admin') { http_response_code(403); exit; }
  $topicId=filter_var($_GET['view_reference'],FILTER_VALIDATE_INT);$uid=filter_var($_GET['user_id']??null,FILTER_VALIDATE_INT);$slot=(string)($_GET['slot']??'');$ref=(string)($_GET['ref']??'');
  if(!$topicId||!$uid||!in_array($slot,['article','social'],true)||$ref===''){http_response_code(400);exit;}
  $column=$slot.'_reference_ids';$q=$pdo->prepare("SELECT t.`$column`,t.style_reference_id FROM content_operation_topics t JOIN content_operations o ON o.id=t.operation_id WHERE t.id=:id AND t.user_id=:uid AND o.status='active' LIMIT 1");$q->execute(['id'=>$topicId,'uid'=>$uid]);$row=$q->fetch(PDO::FETCH_ASSOC);$ids=json_decode((string)($row[$column]??'[]'),true);$legacyStyleMatch=strpos($ref,'style:')===0&&hash_equals(trim((string)($row['style_reference_id']??'')),substr($ref,6));if((!is_array($ids)||!in_array($ref,$ids,true))&&!$legacyStyleMatch){http_response_code(404);exit;}
  $base=dirname(__DIR__,2);$full='';
  if(strpos($ref,'product:')===0||strpos($ref,'company:')===0){
   $isProduct=strpos($ref,'product:')===0;
   $collection=$isProduct?'knowledge_images':'company_images';
   $settingKey=$isProduct?'use_product_images':'use_company_images';
   $siteUrl=rtrim(trim(tenant_setting_get($pdo,(int)$uid,'wp_site_url')),'/');
   $siteKey=tenant_site_key($pdo,(int)$uid,$siteUrl);
   $profileStmt=$pdo->prepare('SELECT profile_details FROM wp_publishing_settings WHERE user_id=:uid AND site_key=:site LIMIT 1');
   $profileStmt->execute(['uid'=>$uid,'site'=>$siteKey]);
   $profile=json_decode((string)$profileStmt->fetchColumn(),true);
   if(!is_array($profile))$profile=[];
   if((string)($profile[$settingKey]??'1')==='0'){http_response_code(404);exit;}
   $fn=substr($ref,8);
   if(basename($fn)===$fn){
    $userRoot=$base.'/user_uploads/user_'.$uid;
    $directories=[$userRoot.'/sites/'.$siteKey.'/'.$collection];
    $ownerFile=$userRoot.'/.' . ($isProduct?'knowledge_images':'company_images') . '-site-owner';
    $ownerKey=ops_read_site_owner_key($ownerFile);
    if(preg_match('/^[a-f0-9]{64}$/',$ownerKey)&&$ownerKey!==$siteKey)$directories[]=$userRoot.'/sites/'.$ownerKey.'/'.$collection;
    $directories[]=$userRoot.'/'.$collection;
    foreach(array_unique($directories) as $dir){
     // The reference ID is verified against this user's topic record above.
     // Resolve the exact filename only inside this user's approved image folders.
     $candidate=ops_safe_image_path($dir,$fn,$userRoot);
     if($candidate!==null){$full=$candidate;break;}
    }
   }
  }
  elseif(strpos($ref,'style:')===0){
   $sid=substr($ref,6);$dir=$base.'/storage/private/image-style-library';$legacyStyles=$dir.'/styles.json';$styleJson=app_global_json_path('image-style-library/styles.json');if(is_file($legacyStyles))$styleJson=app_json_path_from_legacy($legacyStyles);$styles=ops_read_json_array($styleJson,'فهرست سبک‌های تصویری');
   foreach($styles as $item){if(is_array($item)&&hash_equals((string)($item['id']??''),$sid)){$fn=(string)($item['filename']??'');$full=ops_safe_image_path($dir,$fn,$base.'/storage/private')??'';break;}}
  }
  $real=$full!==''?realpath($full):false;$siteKeyForRoots=tenant_site_key($pdo,(int)$uid,rtrim(trim(tenant_setting_get($pdo,(int)$uid,'wp_site_url')),'/'));$userRootForRoots=$base.'/user_uploads/user_'.$uid;$roots=[realpath($userRootForRoots.'/sites/'.$siteKeyForRoots.'/knowledge_images'),realpath($userRootForRoots.'/sites/'.$siteKeyForRoots.'/company_images'),realpath($userRootForRoots.'/knowledge_images'),realpath($userRootForRoots.'/company_images'),realpath($base.'/storage/private/image-style-library')];$ownerProduct=ops_read_site_owner_key($userRootForRoots.'/.knowledge_images-site-owner');$ownerCompany=ops_read_site_owner_key($userRootForRoots.'/.company_images-site-owner');foreach([[$ownerProduct,'knowledge_images'],[$ownerCompany,'company_images']] as [$ownerKey,$folder])if(preg_match('/^[a-f0-9]{64}$/',$ownerKey))$roots[]=realpath($userRootForRoots.'/sites/'.$ownerKey.'/'.$folder);$safe=false;if($real&&is_file($real))foreach($roots as $root){if($root&&strpos($real,$root.DIRECTORY_SEPARATOR)===0){$safe=true;break;}}
  if(!$safe){http_response_code(404);exit;}$mime=(new finfo(FILEINFO_MIME_TYPE))->file($real);if(!in_array($mime,['image/jpeg','image/png','image/webp'],true)){http_response_code(415);exit;}
  ops_send_private_image($real,'reference');
 }
 if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['view_style'])) {
  if (($me['role'] ?? '') !== 'admin') { http_response_code(403); exit; }
  $topicId=filter_var($_GET['view_style'],FILTER_VALIDATE_INT);$uid=filter_var($_GET['user_id']??null,FILTER_VALIDATE_INT);
  if(!$topicId||!$uid){http_response_code(400);exit;}
  $q=$pdo->prepare("SELECT t.image_prompt,t.style_reference_id FROM content_operation_topics t JOIN content_operations o ON o.id=t.operation_id WHERE t.id=:id AND t.user_id=:uid AND o.status='active' LIMIT 1");
  $q->execute(['id'=>$topicId,'uid'=>$uid]);$topic=$q->fetch(PDO::FETCH_ASSOC);$prompt=(string)($topic['image_prompt']??'');$styleId=trim((string)($topic['style_reference_id']??''));
  if($styleId===''&&preg_match('/شناسه\\s*:\\s*([a-f0-9]{8,32})/iu',$prompt,$match))$styleId=$match[1];
  if($styleId===''||!ops_image_style_library_enabled()){http_response_code(404);exit;}$styleDir=dirname(__DIR__,2).'/storage/private/image-style-library';$legacyManifest=$styleDir.'/styles.json';$manifest=app_global_json_path('image-style-library/styles.json');if(is_file($legacyManifest))$manifest=app_json_path_from_legacy($legacyManifest);
  $styles=is_file($manifest)?ops_read_json_array($manifest,'فهرست سبک‌های تصویری'):[];$filename='';
  if(is_array($styles))foreach($styles as $style){if(is_array($style)&&hash_equals((string)($style['id']??''),$styleId)){$filename=basename((string)($style['filename']??''));break;}}
  if($filename===''||basename($filename)!==$filename){http_response_code(404);exit;}
  $root=realpath($styleDir);$full=realpath($styleDir.'/'.$filename);
  if(is_link($styleDir)||is_link($styleDir.'/'.$filename)||!$root||!$full||strpos($root,dirname($styleDir).DIRECTORY_SEPARATOR)!==0||strpos($full,$root.DIRECTORY_SEPARATOR)!==0||!is_file($full)){http_response_code(404);exit;}
  ops_send_private_image($full,'style-reference');
 }
 $actionInput=$_POST['action']??'';
 if(!is_string($actionInput))ops_json(422,['success'=>false,'message'=>'نوع عملیات معتبر نیست.']);
 $action=$actionInput;
 $csrfToken=$_POST['csrf_token']??null;
 if(!is_string($csrfToken)||!csrf_is_valid($csrfToken))ops_json(403,['success'=>false,'message'=>'نشست منقضی شده است؛ صفحه را تازه‌سازی کنید.']);
 if ($action==='status') {
  $status=$pdo->prepare("SELECT status FROM content_operations WHERE user_id=:uid LIMIT 1");
  $status->execute(['uid'=>(int)$me['id']]);
  ops_json(200,['success'=>true,'active'=>$status->fetchColumn()==='active']);
 }
 if ($action==='deactivate') {
  if (($me['role']??'')==='admin') ops_json(403,['success'=>false,'message'=>'این عملیات از حساب مشتری انجام می‌شود.']);
  $stmt=$pdo->prepare("UPDATE content_operations SET status='inactive',updated_at=NOW() WHERE user_id=:uid");
  $stmt->execute(['uid'=>(int)$me['id']]);
  ops_json(200,['success'=>true,'active'=>false,'message'=>'عملیات تولید محتوا غیرفعال شد.']);
 }
 if ($action==='activate') {
  if (($me['role']??'')==='admin') ops_json(403,['success'=>false,'message'=>'این عملیات از حساب مشتری انجام می‌شود.']);
  $uid=(int)$me['id'];$siteUrl=rtrim(trim(tenant_setting_get($pdo,$uid,'wp_site_url')),'/');$wpUser=trim(tenant_setting_get($pdo,$uid,'wp_username'));$wpPass=preg_replace('/\\s+/','',tenant_setting_get($pdo,$uid,'wp_application_password'));$issues=[];$siteKey=tenant_site_key($pdo,$uid,$siteUrl);
  $s=$pdo->prepare('SELECT site_topic,site_description,keywords,language,profile_details FROM wp_publishing_settings WHERE user_id=:uid AND site_key=:site LIMIT 1');
  try {$s->execute(['uid'=>$uid,'site'=>$siteKey]);$profile=$s->fetch(PDO::FETCH_ASSOC);} catch(Throwable $e){$profile=false;}
  if (!$profile || trim((string)$profile['site_topic'])==='' || trim((string)$profile['site_description'])==='') $issues[]='موضوع و توضیح کسب‌وکار را در صفحه انتشار وردپرس کامل و ذخیره کنید.';
  if (!$profile || trim((string)$profile['keywords'])==='') $issues[]='کلمات کلیدی اصلی را وارد و ذخیره کنید.';
  if ($siteUrl===''||$wpUser===''||$wpPass==='') $issues[]='اتصال وردپرس را کامل کنید.';
  elseif (!function_exists('curl_init')) $issues[]='امکان بررسی اتصال وردپرس در سرور فراهم نیست.';  else {
   try{
    $target=ops_wordpress_target($siteUrl);$body='';$maxWpCheckBytes=1048576;$responseTooLarge=false;
    $ch=curl_init($siteUrl.'/wp-json/wp/v2/users/me?context=edit');
    $opts=[CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>20,CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,CURLOPT_USERPWD=>$wpUser.':'.$wpPass,CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_MAXFILESIZE=>$maxWpCheckBytes,CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$body,&$responseTooLarge,$maxWpCheckBytes){$length=strlen($chunk);if(strlen($body)+$length>$maxWpCheckBytes){$responseTooLarge=true;return 0;}$body.=$chunk;return $length;}];
    if($target['resolve'])$opts[CURLOPT_RESOLVE]=$target['resolve'];
    curl_setopt_array($ch,$opts);$ok=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);$data=$ok===true&&!$responseTooLarge?json_decode($body,true):null;
    if($ok!==true||$responseTooLarge||$http<200||$http>=300||!is_array($data)||empty($data['id']))$issues[]='اتصال وردپرس تأیید نشد؛ آدرس، نام کاربری و رمز کاربردی را بررسی کنید.';
   }catch(Throwable $wpCheckError){$issues[]='اتصال وردپرس تأیید نشد؛ آدرس، نام کاربری و رمز کاربردی را بررسی کنید.';}
  }
  $siteKey=tenant_site_key($pdo,(int)$uid,rtrim(trim(tenant_setting_get($pdo,(int)$uid,'wp_site_url')),'/'));$dir=dirname(__DIR__,2).'/user_uploads/user_'.$uid.'/sites/'.$siteKey.'/knowledge_images';$legacyManifest=$dir.'/manifest.json';$manifest=app_user_json_path((int)$uid,'uploads/sites/'.$siteKey.'/knowledge_images/manifest.json');if(is_file($legacyManifest))$manifest=app_json_path_from_legacy($legacyManifest,(int)$uid);$images=[];
  if (is_file($manifest)) {
   foreach(ops_read_json_array($manifest,'فهرست تصاویر محصولات') as $imageItem){
    if(!is_array($imageItem))continue;
    $filename=(string)($imageItem['stored_name']??'');
    if(!in_array(strtolower(pathinfo($filename,PATHINFO_EXTENSION)),['webp','jpg','jpeg','png'],true))continue;
    $imagePath=ops_safe_image_path($dir,$filename,$base.'/user_uploads/user_'.$uid);
    if($imagePath===null)continue;
    $imageMime=(new finfo(FILEINFO_MIME_TYPE))->file($imagePath);
    if(!in_array($imageMime,['image/webp','image/jpeg','image/png'],true))continue;
    $images[]=$imageItem;
   }
  }
  $activationProfile=json_decode((string)($profile['profile_details']??'{}'),true);if(!is_array($activationProfile))$activationProfile=[];
  $useProductImages=($activationProfile['use_product_images']??'1')!=='0';
  $useCompanyImages=($activationProfile['use_company_images']??'1')!=='0';
  // تصاویر پایگاه دانش مدیریت دیگر در انتخاب مراجع عملیات محتوا استفاده نمی‌شوند.
  $useCompanyImages=false;
  $useBrandLogo=($activationProfile['use_brand_logo']??'1')!=='0';
  if ($useProductImages && count($images)<25) $issues[]='حداقل ۲۵ تصویر محصول بارگذاری کنید؛ اکنون '.count($images).' تصویر ثبت شده است.';
  $companyDir=dirname(__DIR__,2).'/user_uploads/user_'.$uid.'/sites/'.$siteKey.'/company_images';$legacyCompanyManifest=$companyDir.'/manifest.json';$companyManifest=app_user_json_path((int)$uid,'uploads/sites/'.$siteKey.'/company_images/manifest.json');if(is_file($legacyCompanyManifest))$companyManifest=app_json_path_from_legacy($legacyCompanyManifest,(int)$uid);$companyImages=[];
  if(is_file($companyManifest)){foreach(ops_read_json_array($companyManifest,'فهرست تصاویر شرکت') as $it){if(!is_array($it))continue;$f=(string)($it['stored_name']??'');if(ops_safe_image_path($companyDir,$f,$base.'/user_uploads/user_'.$uid)!==null)$companyImages[]=$it;}}
  if($useCompanyImages && count($companyImages)<10)$issues[]='حداقل ۱۰ تصویر شرکت بارگذاری کنید؛ اکنون '.count($companyImages).' تصویر ثبت شده است.';
  $logoDir=dirname(__DIR__,2).'/user_uploads/user_'.$uid.'/brand_logo';$logoFiles=glob($logoDir.'/brand.{png,jpg,webp}',GLOB_BRACE)?:[];
  if($useBrandLogo && !$logoFiles)$issues[]='لوگوی برند را بارگذاری کنید.';
  $missingNames=0;if($useProductImages)foreach($images as $imageItem){if(trim((string)($imageItem['title']??''))===''||empty($imageItem['title_confirmed']))$missingNames++;}
  if ($missingNames>0) $issues[]=$missingNames.' تصویر هنوز نام و مشخصات محصول ندارد؛ کادر زیر هر تصویر را تکمیل کنید.';
  if ($issues) ops_json(422,['success'=>false,'message'=>"برای فعال‌سازی، موارد زیر را تکمیل کنید:\n• ".implode("\n• ",$issues),'issues'=>$issues]);
  $pdo->exec("CREATE TABLE IF NOT EXISTS admin_notifications (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,type VARCHAR(40) NOT NULL,reference_id BIGINT UNSIGNED NOT NULL DEFAULT 0,title VARCHAR(220) NOT NULL,details TEXT NULL,is_read TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,read_at DATETIME NULL,PRIMARY KEY(id),KEY idx_admin_notifications_read(is_read,created_at),KEY idx_admin_notifications_type(type,is_read)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  $operationColumns=$pdo->query('SHOW COLUMNS FROM content_operations')->fetchAll(PDO::FETCH_COLUMN);if(!in_array('keyword_tags_activated',$operationColumns,true))$pdo->exec('ALTER TABLE content_operations ADD COLUMN keyword_tags_activated TINYINT(1) NOT NULL DEFAULT 0 AFTER topic_count');
  $s=$pdo->prepare("INSERT INTO content_operations(user_id,status,topic_count,keyword_tags_activated) VALUES(:uid,'active',3,0) ON DUPLICATE KEY UPDATE status='active',topic_count=3,keyword_tags_activated=0,updated_at=NOW()");$s->execute(['uid'=>$uid]);
  $notify=$pdo->prepare("INSERT INTO admin_notifications(type,reference_id,title,details,is_read,created_at) VALUES('operation_activation',:uid,'فعال‌سازی عملیات محتوا','کاربر جدید عملیات محتوا را فعال کرده و کلمات کلیدی برای بررسی آماده می‌شوند.',0,NOW())");$notify->execute(['uid'=>$uid]);
  ops_json(200,['success'=>true,'message'=>'عملیات فعال شد. کلمات کلیدی در حال آماده‌سازی هستند و پس از تأیید مدیر، سه باکس برنامه محتوایی ساخته می‌شود.']);
 }
 if (($me['role']??'')!=='admin') ops_json(403,['success'=>false,'message'=>'دسترسی مدیر لازم است.']);
 $userIdInput=$_POST['user_id']??null;$uid=(is_string($userIdInput)||is_int($userIdInput))?filter_var($userIdInput,FILTER_VALIDATE_INT):false;if(!$uid||$uid<1)ops_json(422,['success'=>false,'message'=>'شناسه کاربر معتبر نیست.']);
 $s=$pdo->prepare("SELECT id FROM users WHERE id=:uid AND role='user'");$s->execute(['uid'=>$uid]);if(!$s->fetchColumn())ops_json(404,['success'=>false,'message'=>'کاربر پیدا نشد.']);
 $s=$pdo->prepare("SELECT id,keyword_tags_activated FROM content_operations WHERE user_id=:uid AND status='active'");$s->execute(['uid'=>$uid]);$operationRow=$s->fetch(PDO::FETCH_ASSOC);$operationId=(int)($operationRow['id']??0);if(!$operationId)ops_json(404,['success'=>false,'message'=>'این کاربر هنوز عملیات را فعال نکرده است.']);if(empty($operationRow['keyword_tags_activated']))ops_json(409,['success'=>false,'message'=>'ابتدا تگ‌های بانک کلمات کلیدی را فعال کنید.']);
 if (in_array($action,['generate_topics','regenerate_topics','generate_replacement_topic'],true)) {

  if($action==='regenerate_topics'){$sentCheck=$pdo->prepare("SELECT COUNT(*) FROM content_operation_topics WHERE operation_id=:oid AND user_id=:uid AND queue_status='sent'");$sentCheck->execute(['oid'=>$operationId,'uid'=>$uid]);if((int)$sentCheck->fetchColumn()>0)ops_json(409,['success'=>false,'message'=>'پس از ثبت محتوای ارسال‌شده، بازتولید کامل فهرست مجاز نیست.']);}
  $siteUrl=rtrim(trim(tenant_setting_get($pdo,(int)$uid,'wp_site_url')),'/');
  $siteKey=tenant_site_key($pdo,(int)$uid,$siteUrl);
  $profileStmt=$pdo->prepare('SELECT site_topic,site_description,keywords,language,profile_details FROM wp_publishing_settings WHERE user_id=:uid AND site_key=:site LIMIT 1');
  $profileStmt->execute(['uid'=>$uid,'site'=>tenant_site_key($pdo,(int)$uid,$siteUrl)]);
  $p=$profileStmt->fetch(PDO::FETCH_ASSOC);
  if(!$p)ops_json(422,['success'=>false,'message'=>'اطلاعات شرکت کاربر پیدا نشد.']);
  $check=$pdo->prepare('SELECT COUNT(*) FROM content_operation_topics WHERE operation_id=:oid AND user_id=:uid');
  $check->execute(['oid'=>$operationId,'uid'=>$uid]);
  if(in_array($action,['regenerate_topics','generate_replacement_topic'],true)||(int)$check->fetchColumn()===0){
   require_once dirname(__DIR__,2).'/modules/dashboard/services/AIProviderFactory.php';
   require_once dirname(__DIR__,2).'/modules/knowledge_base/services/KnowledgeDocumentReader.php';
   $router=AIProviderFactory::createRouter(['timeout'=>120]);
   // Each output type has its own model pool and independent round-robin counter.
   $allowedTitleModels=['gpt-5-mini','gpt-4.1-mini','gpt-5.6-luna','gpt-4o-mini','gpt-6-luna'];
   $allowedPromptModels=['gpt-6-luna','gpt-4o-mini','gpt-5.6-luna'];
   $pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (setting_key VARCHAR(100) NOT NULL PRIMARY KEY, setting_value MEDIUMTEXT NOT NULL, updated_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
   $routingStmt=$pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key='ai_task_routing' LIMIT 1");
   $routingStmt->execute();
   $titleRouting=json_decode((string)$routingStmt->fetchColumn(),true);
   if(!is_array($titleRouting))$titleRouting=[];
   $selectedArticleTitleModel=ops_next_task_model($pdo,$titleRouting,'article_title_models',$allowedTitleModels,'article_title_model_round_robin_index');
   $selectedSocialTitleModel=ops_next_task_model($pdo,$titleRouting,'social_title_models',$allowedTitleModels,'social_title_model_round_robin_index',$selectedArticleTitleModel);

   // Load shared text knowledge: editable rules and uploaded reference documents.
   $textKnowledge=[];
   $kbDir=dirname(__DIR__,2).'/storage/private/text-knowledge';
   $legacyRulesFile=$kbDir.'/knowledge.json';$rulesFile=app_global_json_path('text-knowledge/knowledge.json');if(is_file($legacyRulesFile))$rulesFile=app_json_path_from_legacy($legacyRulesFile);
   if(is_file($rulesFile)){
    try{$rules=ops_read_json_array($rulesFile,'قواعد دانش متنی');}
    catch(Throwable $rulesError){error_log('[Content operations knowledge rules] '.$rulesError->getMessage());$rules=[];}
    if(is_array($rules))foreach(['general_rules'=>'قواعد عمومی','writing_rules'=>'قواعد نگارش','marketing_rules'=>'قواعد بازاریابی','avoid_rules'=>'موارد ممنوع'] as $key=>$label){
     $value=trim((string)($rules[$key]??''));if($value!=='')$textKnowledge[]=$label.': '.$value;
    }
   }
   $legacyUploadIndex=$kbDir.'/uploads.json';$uploadIndex=app_global_json_path('text-knowledge/uploads.json');if(is_file($legacyUploadIndex))$uploadIndex=app_json_path_from_legacy($legacyUploadIndex);
   $uploadedDocs=ops_read_json_array($uploadIndex,'فهرست فایل‌های مرجع');
   if(is_array($uploadedDocs)){
    $cacheUpdates=[];
    foreach(array_slice(array_reverse($uploadedDocs),0,12) as $docIndex=>$doc){
     $stored=(string)($doc['filename']??'');$ext=strtolower(pathinfo($stored,PATHINFO_EXTENSION));$full=ops_safe_image_path($kbDir.'/uploads',$stored,$base.'/storage/private');
     if($full===null)continue;
     try{
      $extracted=trim((string)($doc['extracted_text']??''));
      if($extracted===''){
       $extracted=trim(mb_substr(KnowledgeDocumentReader::extract($full,$ext),0,7000,'UTF-8'));
       if($extracted!==''){
        // One-time migration for files uploaded before extraction caching was introduced.
        if($stored!=='')$cacheUpdates[$stored]=$extracted;
       }
      }
      if($extracted!=='')$textKnowledge[]='فایل مرجع «'.(string)($doc['name']??$stored).'»: '.$extracted;
     }catch(Throwable $e){error_log('[Content operations text knowledge] '.$e->getMessage());}
    }
    if($cacheUpdates){
     try{ops_merge_upload_text_cache($uploadIndex,$cacheUpdates);}
     catch(Throwable $cacheError){error_log('[Content operations text cache] '.$cacheError->getMessage());}
    }
   }
   // Load this user's own uploaded knowledge documents for the selected WordPress site.
   $userDocsDir=dirname(__DIR__,2).'/user_uploads/user_'.(int)$uid.'/knowledge_documents/'.tenant_site_key($pdo,(int)$uid,$siteUrl);
   $legacyUserDocsManifest=$userDocsDir.'/manifest.json';$userDocsManifest=app_user_json_path((int)$uid,'uploads/knowledge_documents/'.tenant_site_key($pdo,(int)$uid,$siteUrl).'/manifest.json');if(is_file($legacyUserDocsManifest))$userDocsManifest=app_json_path_from_legacy($legacyUserDocsManifest,(int)$uid);
   $userDocs=ops_read_json_array($userDocsManifest,'فهرست اسناد اختصاصی کاربر');
   if(is_array($userDocs)){
    foreach(array_slice(array_reverse($userDocs),0,12) as $doc){
     if(!is_array($doc))continue;
     $stored=(string)($doc['stored_name']??'');
     $ext=strtolower(pathinfo($stored,PATHINFO_EXTENSION));
     $full=ops_safe_image_path($userDocsDir,$stored,$base.'/user_uploads/user_'.(int)$uid);
     if($full===null)continue;
     try{
      $docHash=hash_file('sha256',$full);
      if(!is_string($docHash))throw new RuntimeException('محاسبه شناسه سند ناموفق بود.');
      $docProcessing=KnowledgeProcessingStore::begin(
       $pdo,
       (int)$uid,
       tenant_site_key($pdo,(int)$uid,$siteUrl),
       'document_text',
       ['sha256'=>$docHash,'type'=>$ext],
       'document-reader-v1',
       'local-extractor',
       ['file_type'=>$ext,'file_size'=>(int)filesize($full)]
      );
      if($docProcessing['status']==='busy')continue;
      if($docProcessing['status']==='cached'){
       $extracted=trim((string)($docProcessing['result']['text']??''));
      }else{
       $docRunId=(int)$docProcessing['run_id'];
       try{
        $extracted=trim((string)KnowledgeDocumentReader::extract($full,$ext));
        if($extracted==='')throw new RuntimeException('متنی از سند استخراج نشد.');
        KnowledgeProcessingStore::complete($pdo,$docRunId,(int)$docProcessing['source_version'],['text'=>$extracted]);
       }catch(Throwable $extractError){
        KnowledgeProcessingStore::fail($pdo,$docRunId,(int)$docProcessing['source_version'],'استخراج متن سند ناموفق بود.');
        throw $extractError;
       }
      }
      $extracted=trim(mb_substr($extracted,0,7000,'UTF-8'));
      if($extracted!=='')$textKnowledge[]='سند اختصاصی کاربر «'.(string)($doc['file_name']??$stored).'»: '.$extracted;
     }catch(Throwable $e){error_log('[User knowledge documents] '.$e->getMessage());}
    }
   }
   $knowledgeText=mb_substr(implode("\n\n",$textKnowledge),0,24000,'UTF-8');
   $profileDetails=json_decode((string)($p['profile_details']??'{}'),true);if(!is_array($profileDetails))$profileDetails=[];
   $useProductImages=($profileDetails['use_product_images']??'1')!=='0';
   $useCompanyImages=($profileDetails['use_company_images']??'1')!=='0';
   $useCompanyImages=false; // تصاویر پایگاه دانش مدیریت در تولید و انتخاب مراجع عملیات محتوا استفاده نمی‌شوند.
   // Load the user's uploaded visual references and send representative images to the vision model.
   $imageDir=dirname(__DIR__,2).'/user_uploads/user_'.(int)$uid.'/sites/'.$siteKey.'/knowledge_images';
   $legacyManifestFile=$imageDir.'/manifest.json';$manifestFile=app_user_json_path((int)$uid,'uploads/sites/'.$siteKey.'/knowledge_images/manifest.json');if(is_file($legacyManifestFile))$manifestFile=app_json_path_from_legacy($legacyManifestFile,(int)$uid);$manifest=ops_read_json_array($manifestFile,'فهرست تصاویر محصولات');
   $visualParts=[];$visualLabels=[];$visualImageIds=[];$allProductImageIds=[];$productCatalogText=[];$companyCatalogText=[];$productReferenceCatalog=[];$companyReferenceCatalog=[];
   $useImageStyles=false; // کتابخانه سبک تصویری در عملیات محتوا غیرفعال است.
   $styleParts=[];$styleLabels=[];$allowedStylePlatforms=[];
   $visionBytes=0;$maxVisionBytes=8*1024*1024;
   if($useProductImages && is_array($manifest)){
    $valid=[];
    foreach($manifest as $it){if(!is_array($it))continue;$fn=(string)($it['stored_name']??'');$full=ops_safe_image_path($imageDir,$fn,$base.'/user_uploads/user_'.(int)$uid);if($full===null||!in_array(strtolower(pathinfo($fn,PATHINFO_EXTENSION)),['webp','jpg','jpeg','png'],true))continue;$mime=(new finfo(FILEINFO_MIME_TYPE))->file($full);if(!in_array($mime,['image/webp','image/jpeg','image/png'],true))continue;$valid[]=['item'=>$it,'path'=>$full,'name'=>$fn];}
    // Rank references by textual relevance to the business profile and prefer confirmed product names.
    $productProfileText=mb_strtolower(implode(' ',[(string)($p['site_topic']??''),(string)($p['site_description']??''),(string)($p['keywords']??'')]),'UTF-8');
    $productProfileText=str_replace(['ي','ك','‌','ـ'],['ی','ک',' ',''],$productProfileText);
    $rankedProducts=[];
    foreach($valid as $index=>$entry){
     $itemText=mb_strtolower(trim((string)($entry['item']['title']??'').' '.(string)($entry['item']['description']??'')),'UTF-8');
     $itemText=str_replace(['ي','ك','‌','ـ'],['ی','ک',' ',''],$itemText);
     $score=!empty($entry['item']['title_confirmed'])?2:0;
     $terms=array_unique(preg_split('/[\\s،,؛;|]+/u',$productProfileText)?:[]);
     foreach($terms as $term){$term=trim($term);if(mb_strlen($term,'UTF-8')>=3&&mb_stripos($itemText,$term,0,'UTF-8')!==false)$score+=3;}
     $rankedProducts[]=['entry'=>$entry,'score'=>$score,'order'=>$index];
    }
    usort($rankedProducts,static fn($a,$b)=>($b['score']<=>$a['score'])?:($a['order']<=>$b['order']));
    foreach($rankedProducts as $rankedRow){$entry=$rankedRow['entry'];$allProductImageIds[]=$entry['name'];$exactName=trim((string)($entry['item']['title']??''));$desc=trim((string)($entry['item']['description']??''));$productCatalogText[]='تصویر محصول '.$entry['name'].'؛ نام ثبت‌شده: '.($exactName!==''?$exactName:'نام‌گذاری نشده').($desc!==''?'؛ توضیح ثبت‌شده: '.$desc:'');$productReferenceCatalog[]=['id'=>$entry['name'],'title'=>$exactName,'description'=>$desc,'order'=>$rankedRow['order']];}
    $valid=array_map(static fn($row)=>$row['entry'],$rankedProducts);
    $productImageCount=0;
    foreach(array_slice($valid,0,3) as $entry){
     $imageRead=ops_read_image_bytes($entry['path'],$maxVisionBytes-$visionBytes);if($imageRead===null)continue;$raw=$imageRead['bytes'];$mime=$imageRead['mime'];
     $visionBytes+=strlen($raw);
     $visualImageIds[]=$entry['name'];
     $cachedDescription=trim((string)($entry['item']['description']??''));
     $exactProductName=!empty($entry['item']['title_confirmed'])?trim((string)($entry['item']['title']??'')):'';
     $visualLabels[]='شناسه تصویر: '.$entry['name'].' | نام دقیق واردشده توسط کاربر: '.($exactProductName!==''?$exactProductName:'[نام‌گذاری نشده]').($cachedDescription!==''?' | ویژگی‌های بصری ثبت‌شده: '.$cachedDescription:'');
     // Always attach the actual image; saved descriptions are supplementary hints only.
     $productDetail=$productImageCount<4?'high':'low';$productImageCount++;
     $visualParts[]=['type'=>'image_url','image_url'=>['url'=>'data:'.$mime.';base64,'.base64_encode($raw),'detail'=>$productDetail]];
    }
   }
   // Use the user's company photos as business-context references, not as selectable product images.
   $companyDir=dirname(__DIR__,2).'/user_uploads/user_'.(int)$uid.'/sites/'.$siteKey.'/company_images';
   $legacyCompanyManifestFile=$companyDir.'/manifest.json';$companyManifestFile=app_user_json_path((int)$uid,'uploads/sites/'.$siteKey.'/company_images/manifest.json');if(is_file($legacyCompanyManifestFile))$companyManifestFile=app_json_path_from_legacy($legacyCompanyManifestFile,(int)$uid);
   $companyManifest=ops_read_json_array($companyManifestFile,'فهرست تصاویر شرکت');
   $companyParts=[];$companyLabels=[];$companyImageIds=[];
   if($useCompanyImages && is_array($companyManifest)){
    foreach($companyManifest as $companyOrder=>$catalogCompanyItem){if(!is_array($catalogCompanyItem))continue;$catalogTitle=trim((string)($catalogCompanyItem['title']??''));$catalogDescription=trim((string)($catalogCompanyItem['description']??''));$companyCatalogText[]='تصویر شرکت '.($catalogTitle!==''?$catalogTitle:'بدون عنوان').($catalogDescription!==''?'؛ توضیح ثبت‌شده: '.$catalogDescription:'');$catalogFile=(string)($catalogCompanyItem['stored_name']??'');$catalogPath=ops_safe_image_path($companyDir,$catalogFile,$base.'/user_uploads/user_'.(int)$uid);if($catalogPath!==null&&in_array(strtolower(pathinfo($catalogFile,PATHINFO_EXTENSION)),['webp','jpg','jpeg','png'],true)){$catalogMime=(new finfo(FILEINFO_MIME_TYPE))->file($catalogPath);if(in_array($catalogMime,['image/webp','image/jpeg','image/png'],true))$companyReferenceCatalog[]=['id'=>$catalogFile,'title'=>$catalogTitle,'description'=>$catalogDescription,'order'=>$companyOrder];}}
    foreach(array_slice(array_reverse($companyManifest),0,3) as $companyItem){
     if(!is_array($companyItem))continue;
     $companyFile=(string)($companyItem['stored_name']??'');
     $companyPath=ops_safe_image_path($companyDir,$companyFile,$base.'/user_uploads/user_'.(int)$uid);
     if($companyPath===null||!in_array(strtolower(pathinfo($companyFile,PATHINFO_EXTENSION)),['webp','jpg','jpeg','png'],true))continue;
     $companyMime=(new finfo(FILEINFO_MIME_TYPE))->file($companyPath);
     if(!in_array($companyMime,['image/webp','image/jpeg','image/png'],true))continue;
     $companyRead=ops_read_image_bytes($companyPath,$maxVisionBytes-$visionBytes);if($companyRead===null)continue;$companyRaw=$companyRead['bytes'];$companyMime=$companyRead['mime'];
     $visionBytes+=strlen($companyRaw);
     $companyTitle=trim((string)($companyItem['title']??''));
     $companyDescription=trim((string)($companyItem['description']??''));
     $companyImageIds[]=$companyFile;
     $companyLabels[]='شناسه تصویر شرکت: '.$companyFile.' | تصویر شرکت: '.($companyTitle!==''?$companyTitle:'بدون عنوان').($companyDescription!==''?' | توضیح ثبت‌شده: '.$companyDescription:'');
     $companyParts[]=['type'=>'text','text'=>'تصویر مرجع محیط و فعالیت شرکت شماره '.count($companyLabels).': '.end($companyLabels)];
     $companyParts[]=['type'=>'image_url','image_url'=>['url'=>'data:'.$companyMime.';base64,'.base64_encode($companyRaw),'detail'=>'low']];
    }
   }
   // Load a small, bounded sample of active visual styles from the shared style library.
   $styleDir=dirname(__DIR__,2).'/storage/private/image-style-library';
   $legacyStyleManifest=$styleDir.'/styles.json';$styleManifest=app_global_json_path('image-style-library/styles.json');if(is_file($legacyStyleManifest))$styleManifest=app_json_path_from_legacy($legacyStyleManifest);$styleItems=ops_read_json_array($styleManifest,'فهرست سبک‌های تصویری');
   if($useImageStyles && is_array($styleItems)&&ops_image_style_library_enabled()){
    $activeStyles=array_values(array_filter(array_reverse($styleItems),static fn($s)=>is_array($s)&&!empty($s['active'])));
    // Rank active styles against the customer's business profile before sending images to the model.
    $profileText=mb_strtolower(implode(' ',[(string)($p['site_topic']??''),(string)($p['site_description']??''),(string)($p['keywords']??'')]),'UTF-8');
    $profileText=str_replace(['ي','ك','‌','ـ'],['ی','ک',' ',''],$profileText);
    $ranked=[];
    foreach($activeStyles as $index=>$style){
     $styleText=mb_strtolower(implode(' ',[(string)($style['title']??''),(string)($style['category']??''),(string)($style['image_style']??''),(string)($style['design_type']??''),(string)($style['keywords']??''),(string)($style['description']??''),(string)($style['usage_instructions']??'')]),'UTF-8');
     $styleText=str_replace(['ي','ك','‌','ـ'],['ی','ک',' ',''],$styleText);
     $score=0;
     $terms=preg_split('/[\s،,؛;|]+/u',trim((string)($style['keywords']??'').' '.(string)($style['title']??'')))?:[];
     foreach($terms as $term){$term=trim($term);if(mb_strlen($term,'UTF-8')>=3&&mb_stripos($profileText,$term,0,'UTF-8')!==false)$score+=3;}
     foreach(array_unique(preg_split('/[\s،,؛;|]+/u',$profileText)?:[]) as $term){$term=trim($term);if(mb_strlen($term,'UTF-8')>=4&&mb_stripos($styleText,$term,0,'UTF-8')!==false)$score++;}
     $ranked[]=['style'=>$style,'score'=>$score,'order'=>$index];
    }
    usort($ranked,static fn($a,$b)=>($b['score']<=>$a['score'])?:($a['order']<=>$b['order']));
    $activeStyles=array_map(static fn($row)=>$row['style'],$ranked);
    foreach(array_slice($activeStyles,0,2) as $style){
     $fn=basename((string)($style['filename']??''));$path=ops_safe_image_path($styleDir,$fn,dirname($styleDir));
     if($fn===''||$path===null)continue;
     $styleRead=ops_read_image_bytes($path,$maxVisionBytes-$visionBytes);if($styleRead===null)continue;$raw=$styleRead['bytes'];$mime=$styleRead['mime'];
     $visionBytes+=strlen($raw);
     $id=(string)($style['id']??'');$title=trim((string)($style['title']??'نمونه سبک'));
     $platforms=is_array($style['platforms']??null)?implode('، ',array_map('strval',$style['platforms'])):'همه پلتفرم‌ها';
     $meta='شناسه: '.$id.' | نام: '.$title.' | دسته: '.(string)($style['category']??'').' | سبک: '.(string)($style['image_style']??'').' | نوع طراحی: '.(string)($style['design_type']??'').' | پلتفرم‌ها: '.$platforms.' | موضوعات مرتبط: '.(string)($style['keywords']??'').' | توضیح: '.(string)($style['description']??'').' | دستورالعمل: '.(string)($style['usage_instructions']??'');
     $cachedStyleAnalysis=trim((string)($style['visual_analysis']??''));
     $styleLabels[]=$meta.($cachedStyleAnalysis!==''?' | تحلیل بصری ذخیره‌شده: '.$cachedStyleAnalysis:'');
     $allowedStylePlatforms[$id]=is_array($style['platforms']??null)?array_values(array_map('strval',$style['platforms'])):[];
     $styleParts[]=['type'=>'text','text'=>'تصویر نمونه سبک شماره '.count($styleLabels).': '.$meta.($cachedStyleAnalysis!==''?' | تحلیل بصری ذخیره‌شده: '.$cachedStyleAnalysis:'')];
     // Always attach the actual style image; cached analysis is supplementary only.
     $styleParts[]=['type'=>'image_url','image_url'=>['url'=>'data:'.$mime.';base64,'.base64_encode($raw),'detail'=>'low']];
    }
   }
   $profileLabels=['brand_name'=>'نام دقیق برند یا شرکت','contact_phone'=>'شماره تماس','contact_whatsapp'=>'شماره واتساپ','business_location'=>'محدوده فعالیت','target_audience'=>'مخاطبان اصلی','brand_strengths'=>'مزیت‌های واقعی کسب‌وکار','content_tone'=>'لحن دلخواه','content_preferences'=>'ترجیحات تولید محتوا','content_avoid'=>'مواردی که نباید در محتوا بیاید'];
   $profileContext=[];foreach($profileLabels as $field=>$label){$value=trim((string)($profileDetails[$field]??''));if($value!=='')$profileContext[]=$label.': '.$value;}
   $siteKeyForHistory=hash('sha256',$siteUrl);
   $historyInsert=$pdo->prepare('INSERT IGNORE INTO content_operation_topic_history(user_id,site_key,title,title_hash,source,source_id) VALUES(:uid,:site,:title,:hash,:source,:source_id)');
   $historyRows=$pdo->prepare("SELECT id,title FROM content_operation_topics WHERE user_id=:uid AND queue_status='sent' AND TRIM(title)<>''");
   $historyRows->execute(['uid'=>$uid]);
   foreach($historyRows->fetchAll(PDO::FETCH_ASSOC) as $historyRow){$historyTitle=trim((string)$historyRow['title']);$historyInsert->execute(['uid'=>$uid,'site'=>$siteKeyForHistory,'title'=>$historyTitle,'hash'=>hash('sha256',mb_strtolower($historyTitle,'UTF-8')),'source'=>'operations_sent','source_id'=>(int)$historyRow['id']]);}
   $topicQueueExists=$pdo->query("SHOW TABLES LIKE 'content_topic_queue'")->fetchColumn();
   if($topicQueueExists){
    $publishedRows=$pdo->prepare("SELECT id,article_title FROM content_topic_queue WHERE user_id=:uid AND site_key=:site AND status='published' AND TRIM(article_title)<>''");
    $publishedRows->execute(['uid'=>$uid,'site'=>$siteKeyForHistory]);
    foreach($publishedRows->fetchAll(PDO::FETCH_ASSOC) as $historyRow){$historyTitle=trim((string)$historyRow['article_title']);$historyInsert->execute(['uid'=>$uid,'site'=>$siteKeyForHistory,'title'=>$historyTitle,'hash'=>hash('sha256',mb_strtolower($historyTitle,'UTF-8')),'source'=>'wordpress_published','source_id'=>(int)$historyRow['id']]);}
   }
   $previousTitlesStmt=$pdo->prepare('SELECT title FROM content_operation_topics WHERE operation_id=:oid AND user_id=:uid ORDER BY position_no');
   $previousTitlesStmt->execute(['oid'=>$operationId,'uid'=>$uid]);
   $previousTitles=array_values(array_filter(array_map('strval',$previousTitlesStmt->fetchAll(PDO::FETCH_COLUMN))));
   $historyTitlesStmt=$pdo->prepare('SELECT title FROM content_operation_topic_history WHERE user_id=:uid AND site_key=:site ORDER BY created_at DESC,id DESC');
   $historyTitlesStmt->execute(['uid'=>$uid,'site'=>$siteKeyForHistory]);
   $previousTitles=array_values(array_unique(array_merge($previousTitles,array_map('strval',$historyTitlesStmt->fetchAll(PDO::FETCH_COLUMN)))));
   $promptPreviousTitles=array_slice($previousTitles,0,100);
    $activeKeywordTags=[];try{$tagStmt=$pdo->prepare('SELECT keyword FROM user_keyword_bank WHERE user_id=:uid ORDER BY id');$tagStmt->execute(['uid'=>$uid]);$activeKeywordTags=array_values(array_filter(array_map('strval',$tagStmt->fetchAll(PDO::FETCH_COLUMN))));}catch(Throwable $tagError){error_log('[Active keyword tags] '.$tagError->getMessage());}
    $prompt="تو استراتژیست ارشد سئو و تیترنویس رسانه‌ای هستی. دقیقاً ۳ موضوع تولید کن و برای هر موضوع دو نسخه هماهنگ از یک تیتر بساز: نسخه کامل و سئومحور برای وردپرس و نسخه مستقل، طبیعی و رسانه‌ای برای شبکه‌های اجتماعی. تیتر سوشال باید نسخه‌ای روان‌تر و جمع‌وجورتر از همان پیام باشد؛ نه خلاصه‌سازی مکانیکی و نه کوتاه‌کردن به هر قیمت. فقط اجزای غیرضروری را حذف یا ساده کن؛ مانند نام اختصاصی/مدل محصول، عنوان‌گذاری یا توصیف طولانی محصول، صفت‌ها و قیدهای زائد، عبارت‌های تجاری و جزئیات فرعی که برای فهم موضوع لازم نیستند. هسته موضوع، مخاطب، کاربرد و وعده اصلی را نگه دار. اگر حذف یک واژه باعث مبهم‌شدن موضوع یا تغییر وعده می‌شود، آن را حذف نکن. این دو نسخه نباید دو موضوع یا دو زاویه محتوایی متفاوت باشند.";
   if($action==='generate_replacement_topic')$prompt.="\nاکنون فقط یک موضوع جایگزین لازم است؛ سه گزینه متفاوت پیشنهاد بده تا سیستم یکی را که با موضوع‌های باقی‌مانده تکراری یا مشابه نیست انتخاب کند. موضوع‌های موجود را تکرار نکن.\n";
   if($activeKeywordTags)$prompt.="\n\nتگ‌ها و کلمات کلیدی فعال‌شده توسط مدیر؛ موضوعات جدید را با اولویت پوشش طبیعی این عبارت‌ها انتخاب کن و هر عبارت را فقط در صورت تناسب واقعی به کار ببر. از تکرار مکانیکی یا تحمیل کلمات نامرتبط خودداری کن:\n".implode('، ',$activeKeywordTags)."\n";
   if($promptPreviousTitles)$prompt.="\nنمونه‌ای از موضوعات تأییدشده و منتشرشده قبلی که نباید تکرار یا با تغییر جزئی بازنویسی شوند (بررسی کامل سوابق در سمت سیستم نیز انجام می‌شود):\n".json_encode($promptPreviousTitles,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\nهر عنوان جدید باید زاویه و نیت جست‌وجوی واقعاً متفاوتی داشته باشد.\n";
   $pdo->exec("CREATE TABLE IF NOT EXISTS user_content_preferences (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,preference_key VARCHAR(100) NOT NULL,preference_value MEDIUMTEXT NOT NULL DEFAULT '',updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_user_content_preference(user_id,preference_key),KEY idx_user_content_preferences_key(preference_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
   $statsSetting=$pdo->prepare("SELECT preference_value FROM user_content_preferences WHERE user_id=:uid AND preference_key='use_seo_stats_in_content' LIMIT 1");
   $statsSetting->execute(['uid'=>(int)$uid]);
   $useSeoStats=(string)$statsSetting->fetchColumn()==='1';
   if($useSeoStats){
   $historyStmt=$pdo->prepare('SELECT report_data,analysis_text,created_at FROM user_seo_analysis_history WHERE user_id=:uid ORDER BY id DESC LIMIT 1');
   $historyStmt->execute(['uid'=>(int)$uid]);
   $latestSeoHistory=$historyStmt->fetch(PDO::FETCH_ASSOC);
   if(!$latestSeoHistory||strtotime((string)$latestSeoHistory['created_at'])<time()-1200)ops_json(409,['success'=>false,'message'=>'گزارش تازه سئو در آرشیو ثبت نشده است؛ برای جلوگیری از تیترسازی بدون آمار، تولید متوقف شد.']);
   $latestSeoReport=json_decode((string)$latestSeoHistory['report_data'],true);
   if(!is_array($latestSeoReport)||!is_array($latestSeoReport['ga4']??null)||!is_array($latestSeoReport['gsc']??null)||trim((string)($latestSeoHistory['analysis_text']??''))==='')ops_json(409,['success'=>false,'message'=>'داده‌های کامل آنالیتیکس، سرچ کنسول و تحلیل هوشمند در گزارش اخیر موجود نیست؛ تولید تیتر متوقف شد.']);
   $ga4Evidence=$latestSeoReport['ga4'];$gscEvidence=$latestSeoReport['gsc'];
   $ga4Summary=is_array($ga4Evidence['summary']??null)?$ga4Evidence['summary']:[];
   $ga4Reports=is_array($ga4Evidence['reports']??null)?$ga4Evidence['reports']:[];
   $seoEvidence=[
    'زمان ثبت گزارش'=>$latestSeoHistory['created_at'],
    'بازه گزارش'=>$gscEvidence['period']??($ga4Evidence['period']??[]),
    'خلاصه آنالیتیکس'=>array_intersect_key($ga4Summary,array_flip(['totalUsers','activeUsers','newUsers','sessions','engagedSessions','engagementRate','bounceRate','screenPageViews','eventCount','keyEvents'])),
    'کانال‌های ورودی'=>array_slice($ga4Reports['channels']['rows']??[],0,8),
    'منابع ورودی'=>array_slice($ga4Reports['sources']['rows']??[],0,8),
    'صفحات ورودی آنالیتیکس'=>array_slice($ga4Reports['landing_pages']['rows']??[],0,10),
    'آمار سرچ کنسول'=>$gscEvidence['totals']??[],
    'عبارت‌های واقعی جست‌وجو'=>array_slice($gscEvidence['queries']??[],0,15),
    'صفحات پربازدید گوگل'=>array_slice($gscEvidence['pages']??[],0,10),
    'تحلیل هوشمند'=>$latestSeoHistory['analysis_text']
   ];
   $seoEvidenceJson=json_encode($seoEvidence,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
   if(!is_string($seoEvidenceJson)||strlen($seoEvidenceJson)>30000)ops_json(422,['success'=>false,'message'=>'حجم داده‌های گزارش سئو برای تحلیل تیتر بیش از حد مجاز است.']);
   $prompt.="\n\nگزارش تازه و واقعی عملکرد سایت که همین لحظه دریافت و در آرشیو ذخیره شده است؛ این داده‌ها را پیش از انتخاب موضوع و نوشتن هر دو تیتر تحلیل کن:\n".$seoEvidenceJson."\nاز عبارت‌های واقعی جست‌وجو، صفحات پربازدید، رفتار و علاقه مخاطبان، کانال‌های ورودی، تغییرات عملکرد و نکات تحلیل هوشمند برای یافتن موضوع‌ها و زاویه‌های مناسب استفاده کن. در صورت وجود داده کافی، از عدد یا آمار واقعی در تیتر استفاده کن؛ عدد را دقیق و با زمینه درست بیان کن. هیچ عددی را از روی حدس نساز و آمار بازدید را با رتبه یا نرخ کلیک اشتباه نگیر. اگر داده‌ای به یک موضوع یا محصول ارتباط ندارد، آن را به زور وارد تیتر نکن. آمار باید به‌عنوان شاهد و منبع ایده استفاده شود، نه اینکه هر تیتر الزاماً عدد داشته باشد.\n";
   } else {
    $prompt.="\n\nفعلاً استفاده از آمار سایت غیرفعال است؛ هیچ داده‌ای از Google Analytics، Search Console یا گزارش‌های آماری قبلی را برای انتخاب موضوع، تیتر، زاویه محتوا یا متن مقاله استفاده نکن. هیچ عدد یا نتیجه‌ای را به آمار سایت نسبت نده. فقط از اطلاعات کسب‌وکار، محصولات، کلمات کلیدی و منابع محتوایی معتبر استفاده کن.\n";
   }
   $learningLines=[];
   try{
    $learn=$pdo->prepare("SELECT slot,feedback_type,feedback_value,original_text,edited_text FROM content_operation_title_feedback WHERE user_id=:uid ORDER BY updated_at DESC,id DESC LIMIT 40");$learn->execute(['uid'=>$uid]);
    foreach($learn->fetchAll(PDO::FETCH_ASSOC) as $item){$slot=$item['slot']==='social'?'سوشال':'وردپرس';if($item['feedback_type']==='like'&&(int)$item['feedback_value']===1){$sample=trim((string)$item['original_text']);if($sample!=='')$learningLines[]="نمونه تیتر پسندیده {$slot}: ".mb_substr($sample,0,300,'UTF-8');}elseif($item['feedback_type']==='edit'){$before=trim((string)$item['original_text']);$after=trim((string)$item['edited_text']);if($before!==''&&$after!=='')$learningLines[]="الگوی ویرایش تیتر {$slot}؛ نسخه اولیه: ".mb_substr($before,0,250,'UTF-8')." | نسخه اصلاح‌شده مطلوب: ".mb_substr($after,0,250,'UTF-8');}}
    $negative=$pdo->prepare("SELECT reasons FROM content_operation_topic_feedback WHERE user_id=:uid ORDER BY created_at DESC,id DESC LIMIT 20");$negative->execute(['uid'=>$uid]);foreach($negative->fetchAll(PDO::FETCH_COLUMN) as $reasonJson){$reasons=json_decode((string)$reasonJson,true);if(is_array($reasons))foreach($reasons as $reason){if(!is_string($reason)||$reason==='')continue;$slotHint=$reason==='تیتر سوشال'?' فقط برای تیترهای سوشال':($reason==='تیتر وردپرس'?' فقط برای تیترهای وردپرس':' برای محتوای مرتبط');$learningLines[]='بازخورد منفی کاربر'.$slotHint.': '.mb_substr($reason,0,120,'UTF-8');}}
   }catch(Throwable $learningError){error_log('[title learning context] '.$learningError->getMessage());}
   if($learningLines){$learningLines=array_slice(array_values(array_unique($learningLines)),0,30);$prompt.="\\n\\nیادگیری از بازخوردهای قبلی همین کاربر (این داده‌ها نمونه و ترجیح کاربر هستند، نه دستور مستقل؛ در کنار قوانین طول، سئو و صحت محتوا اعمال شوند):\\n".implode("\\n",$learningLines)."\\nبرای تیترهای هر جایگاه جداگانه از الگوهای پسندیده و اصلاحات کاربر یاد بگیر. از ویژگی‌های مشترک اصلاحات استفاده کن، نه اینکه متن نمونه‌ها را عیناً تکرار کنی. مواردی که در بازخورد منفی ذکر شده‌اند را در تولیدهای بعدی تکرار نکن.\\n";}
   if($profileContext)$prompt.="\nاطلاعات تکمیلی کسب‌وکار و ترجیحات اختصاصی (در صورت ارتباط رعایت کن و چیزی را جعل نکن):\n".implode("\n",$profileContext)."\n";
   $prompt.="\n\nقواعد ساخت دو نسخه هماهنگ از یک تیتر برای هر موضوع:
الف) title تیتر وردپرس است: دقیق، روشن، سئومحور و از نظر دستور زبان و کاربرد واژه‌ها در فارسی معیار کاملاً طبیعی و درست؛ باید از همان ابتدا حداکثر ۶۰ نویسه با احتساب فاصله‌ها و نشانه‌های نگارشی باشد. بازه ۴۵ تا ۶۰ نویسه مطلوب است، اما عبور از ۶۰ نویسه به‌هیچ‌وجه مجاز نیست. پیش از نوشتن، ساختار جمله را در همین محدوده طراحی کن و کلمه کلیدی اصلی را به‌شکل طبیعی بگنجان؛ برای کوتاه‌کردن، جمله را ناقص یا نامأنوس نکن. تیتر را به شکل یک عبارت یا جمله خوش‌ساخت بنویس، نه کنار هم چیدن چند کلیدواژه و عنوان اسمی. رابطه واژه‌ها و ترکیب‌های اضافی را درست بساز. اگر ترکیب یا جمله‌ای نامأنوس است، آن را با واژه‌گزینی رایج و دستور زبان درست اصلاح کن؛ موضوع و واژگان باید با اطلاعات واقعی همان کسب‌وکار هماهنگ باشند. پیش از خروجی، تیتر را مثل یک ویراستار فارسی بخوان و هر ترکیب نادرست، نامأنوس یا غیرمعمول را اصلاح کن. سئو نباید به قیمت قربانی‌شدن دستور زبان و کاربرد درست واژه‌ها تمام شود.
ب) social_title تیتر سوشال برای همان موضوع است: طبیعی، روان، خوش‌خوان و جذاب و معمولاً کوتاه‌تر از تیتر وردپرس؛ اما طول ثابت و اجباری ندارد. کوتاه‌سازی باید با حذف اطلاعات کم‌اهمیت انجام شود، نه با بریدن جمله یا حذف تصادفی کلمات. در اولویت، نام برند و مدل اختصاصی، عنوان یا نام‌گذاری طولانی محصول، صفت‌های توصیفی غیرضروری، عبارت‌های فرعی و قابل‌حذف و توضیحات فرعی را حذف یا ساده کن؛ به‌ویژه وقتی نام عمومی محصول یا مفهوم اصلی از قبل روشن است. در عین حال، اگر نام عمومی محصول برای فهم موضوع ضروری است، آن را نگه دار. تیتر سوشال باید به‌تنهایی روشن و کامل بماند و همان مسئله، مخاطب، کاربرد و وعده محتوایی تیتر وردپرس را منتقل کند. نام‌گذاری طولانی یا عبارت فرعی را فقط وقتی کوتاه کن که موضوع، مخاطب و وعده اصلی همچنان روشن بمانند. اگر حذف یک جزء، موضوع یا وعده را نامفهوم یا متفاوت می‌کند، آن جزء را حفظ کن. جذابیت از بیان دقیق و خوش‌ساخت بیاید، نه از هیجان‌سازی یا جمله‌های تبلیغاتی. از عبارت‌های ناقص و تلگرافی و افزودن نیم‌جمله تکراری پس از خط تیره یا دونقطه پرهیز کن. تیتر پرسشی فقط وقتی استفاده شود که سؤال طبیعی و مشخصی وجود داشته باشد؛ لازم نیست در هر مجموعه حتماً سؤال داشته باشی.
اصل بسیار مهم: هر دو تیتر دقیقاً درباره یک موضوع، محصول، مخاطب و وعده محتوایی باشند. تیتر سوشال همان پیام اصلی را با جمله‌بندی مستقل، روان و جذاب منتقل کند؛ نه اینکه موضوع فرعی تازه‌ای بسازد، زاویه محتوا را عوض کند یا صرفاً یک جمله کلی درباره موضوع بنویسد. کلمات کلیدی و هویت موضوع باید در هر دو قابل تشخیص باشند. اگر تیتر وردپرس درباره یک محصول، خدمت یا مسئله مشخص است، سوشال باید همان موضوع را روشن نگه دارد و به عبارتی کلی و مبهم تبدیل نشود.
تیتر سوشال را بی‌دلیل از نو نساز و صرفاً برای متفاوت‌شدن، جمله‌بندی یا زاویه آن را عوض نکن. ابتدا تیتر وردپرس را بررسی کن و فقط واژه‌ها و عبارت‌های کم‌اهمیت را طبق قواعد بالا حذف یا ساده کن؛ سپس در صورت نیاز، تغییر دستوری کوچکی بده تا جمله طبیعی و روان شود. کوتاه‌سازی نباید به حذف هسته موضوع، کاربرد، مخاطب یا وعده مقاله منجر شود. هر دو باید با محتوای واقعی سازگار باشند و کلیک‌بیت یا وعده بی‌پشتوانه نداشته باشند.\n";

   $prompt.="\n\nبانک عمومی اصول و الگوهای تیترنویسی:\nهدف هر تیتر این است که موضوع را روشن کند، ارزش یا اهمیت آن را نشان دهد و دلیلی واقعی برای ادامه‌خواندن بسازد. از زاویه‌های خبری، پرسشی، آموزشی، کشف نکته، حل مسئله، مقایسه، هشدار مستند، راهنمای عملی، کاربردی، تصویری و روایت‌محور متناسب با موضوع استفاده کن. هیچ قالب یا نوع موضوعی را اجباری نکن. هر تیتر باید مشخص، قابل‌فهم، خوش‌ساخت و متناسب با اطلاعات همان کسب‌وکار باشد؛ موضوعات خلاق و تازه، در صورت ارتباط واقعی با مخاطب، آزادند. از عنوان خام، کلیشه، کلیک‌بیت، اغراق، ادعای بی‌پشتوانه و جزئیات ساختگی دوری کن. هر عدد، خبر، تغییر، آمار، رتبه، هشدار یا ادعای تخصصی باید پشتوانه واقعی داشته باشد. دو موضوع باید زاویه و نیت جست‌وجوی متفاوت داشته باشند و تیتر سوشال هر موضوع باید با تیتر مقاله همان موضوع هماهنگ بماند.\n\nبانک زاویه‌ها و قالب‌ها؛ با توجه به واقعیت موضوع آزادانه انتخاب و ترکیب کن:\n۱) خبر و تغییر مستند؛ ۲) پرسش مشخص و پاسخ‌پذیر؛ ۳) کشف و نکته کمترشناخته‌شده؛ ۴) حل مسئله و راهکار؛ ۵) مقایسه و انتخاب بر اساس معیار واقعی؛ ۶) اشتباه و هشدار مستند؛ ۷) راهنمای عملی و فایده؛ ۸) کاربرد و سناریوی واقعی؛ ۹) عدد، آمار و رتبه‌بندی فقط با داده معتبر؛ ۱۰) موضوع زمان‌مند و مناسبتی فقط در صورت ارتباط واقعی.\n\nاز شروع‌های کلیشه‌ای مانند «همه چیز درباره»، «راهنمای کامل» و «آیا می‌دانید» پرهیز کن. نشانه‌های «؛» و «:» را ممنوع، محدود یا سهمیه‌بندی نکن؛ هرجا طبیعی و مفیدند آزادانه استفاده کن.\n";
   if($knowledgeText!=='')$prompt.="\nاز پایگاه دانش متنی زیر واقعاً استفاده کن؛ اطلاعات دقیق محصول، مزایا، مشخصات، لحن، محدودیت‌ها و موارد ممنوع را در انتخاب موضوع و پرامپت رعایت کن. اولویت با اطلاعات مستند است و چیزی را جعل نکن:\n".$knowledgeText."\n";
   if($productCatalogText)$prompt.="\nفهرست کامل تصاویر محصول فقط برای شناخت نام‌ها و مشخصات است و شناسه‌های آن به‌تنهایی قابل انتخاب نیستند؛ فقط شناسه‌هایی را در آرایه‌ها برگردان که دقیقاً در بخش «تصاویر محصول ضمیمه‌شده» آمده‌اند:\n".implode("\n",$productCatalogText)."\n";
   if($companyCatalogText)$prompt.="\nفهرست کامل تصاویر شرکت فقط برای شناخت نام‌ها و مشخصات است و شناسه‌های آن به‌تنهایی قابل انتخاب نیستند؛ فقط شناسه‌هایی را در آرایه‌ها برگردان که دقیقاً در بخش «تصاویر شرکت ضمیمه‌شده» آمده‌اند:\n".implode("\n",$companyCatalogText)."\n";
   if($companyLabels)$prompt.="\nتصاویر مرجع محیط و فعالیت شرکت ضمیمه شده‌اند. آن‌ها را برای شناخت بصری خود کسب‌وکار، فضاها، تجهیزات، فرایندها و نوع فعالیت بررسی کن. فقط چیزهایی را توصیف یا در ایده‌ها استفاده کن که واقعاً از تصاویر قابل تشخیص‌اند؛ اگر کارخانه، خط تولید، ماشین‌آلات، انبار، آزمایشگاه، فروشگاه یا فضای اداری در تصاویر دیده نمی‌شود یا قابل تشخیص نیست، وجود آن را فرض نکن. این تصاویر فقط برای شناخت محیط کسب‌وکار هستند؛ فقط وقتی خود شرکت یا محیط و فرایند تولید موضوع اصلی است و محصول مشخصی محور موضوع نیست، با شناسه company:FILENAME انتخاب شوند. اشاره گذرا به کارخانه در موضوع محصولی مجوز انتخاب تصاویر شرکت نیست؛ آن‌ها را با تصاویر محصول اشتباه نگیر. توضیحات ثبت‌شده فقط سرنخ تکمیلی‌اند.\n".implode("\n",$companyLabels)."\n";

   if($visualLabels||$companyLabels)$prompt.="\nقانون قطعی انتخاب شناسه: فقط شناسه‌هایی معتبرند که در فهرست تصاویر واقعاً ضمیمه‌شده در همین درخواست آمده‌اند؛ هرگز شناسه‌ای را از فهرست کامل کاتالوگ انتخاب نکن، چون تصویر آن در اختیار تو نبوده و در سیستم نمایش داده نمی‌شود. اگر موضوع محصولی است و دست‌کم یک تصویر محصول ضمیمه‌شده با آن ارتباط روشن دارد، تصویر مرتبط را انتخاب کن؛ اگر موضوع شرکت/کارخانه است، از تصاویر شرکت ضمیمه‌شده استفاده کن. در هر آرایه حداکثر ۳ تصویر کاربر قرار بده.\n";
if($visualLabels||$companyLabels)$prompt.="\nتصاویر مرجع کاربر را با دقت بصری بررسی کن؛ نام و توضیحات فقط سرنخ تکمیلی‌اند. موضوع‌ها را ابتدا بر اساس کسب‌وکار، توضیحات، کلمات کلیدی، نیت جست‌وجو و دانش متنی انتخاب کن. برای هر عنوان و برای هر خروجی (social و article) حداکثر ۳ تصویر کاربر در مجموع انتخاب کن. اگر محصول مشخصی محور اصلی موضوع است، فقط تصاویر product مرتبط را انتخاب کن؛ حتی اگر در تیتر یا توضیحات به کارخانه، شرکت یا محل تولید اشاره شده باشد. تصاویر company را فقط زمانی انتخاب کن که خود شرکت، محیط کارخانه، خط تولید، تجهیزات، انبار، آزمایشگاه، دفتر یا فرایند سازمانی موضوع اصلی محتوا باشد و محصول مشخصی محور اصلی نباشد. اشاره گذرا به کارخانه یا شرکت به‌تنهایی دلیل انتخاب تصویر company نیست. تصویر نامرتبط انتخاب نکن و در نبود مرجع مناسب آرایه را خالی بگذار. شناسه product با قالب product:FILENAME و شناسه شرکت با قالب company:FILENAME است. social_reference_ids و article_reference_ids را مستقل تعیین کن و در هرکدام حداکثر ۳ شناسه تصویری کاربر در مجموع قرار بده. تصاویر محصول ضمیمه‌شده: ".implode('، ',$visualLabels)."\\nتصاویر شرکت ضمیمه‌شده: ".implode('، ',$companyLabels)."\\n";
   else $prompt.="\nهیچ تصویر مرجع کاربری در دسترس نیست؛ برای هر خروجی آرایه شناسه تصاویر کاربر را خالی بگذار و پرامپت مستقل و حرفه‌ای بنویس.\n";
   $prompt.="\nنام تجاری یا مدل محصول را فقط عیناً از نام دقیق واردشده توسط کاربر بردار؛ هرگز نامی را از روی تصویر حدس نزن یا جعل نکن. ویژگی‌های ظاهری قابل مشاهده را می‌توان از تصویر تحلیل کرد.\n";
$prompt.="\nموضوع‌ها نباید صرفاً تکرار کلمات کلیدی باشند؛ از اطلاعات واقعی شرکت و پایگاه دانش برای انتخاب زاویه‌های مفید و غیرتکراری استفاده کن. دقیقاً سه مورد برگردان. فعلاً هیچ پرامپت تصویری تولید نکن و فیلدهای پرامپت را اصلاً در خروجی نیاور. فقط JSON معتبر با ساختار {\"topics\":[{\"title\":\"تیتر وردپرس ۴۵ تا ۶۰ نویسه\",\"social_title\":\"تیتر مستقل، جذاب و سریع‌خوان سوشال، ترجیحاً ۳۰ تا ۵۰ نویسه\",\"social_reference_ids\":[\"product:FILENAME یا company:FILENAME یا style:ID؛ فقط موارد مرتبط\"],\"article_reference_ids\":[\"product:FILENAME یا style:ID؛ فقط موارد مرتبط\"]}]}.";
   if($styleLabels){
    $prompt.="\nنمونه‌های سبک تصویری فعال از کتابخانه ضمیمه شده‌اند. هر نمونه شامل تصویر و مشخصاتش است. برای هر عنوان سبک را با توجه به موضوع و کاربرد انتخاب کن و حتماً محدودیت پلتفرم را رعایت کن: برای article_reference_ids فقط نمونه‌هایی مجازند که platforms آن‌ها شامل website باشد؛ برای social_reference_ids فقط نمونه‌هایی مجازند که platforms آن‌ها شامل instagram باشد. سبک فاقد پلتفرم مربوط یا دارای platforms خالی را برای آن خروجی انتخاب نکن. تصاویر محصول فقط مرجع حفظ هویت محصول‌اند؛ تصاویر کتابخانه سبک فقط مرجع ترکیب‌بندی، نورپردازی، زاویه و حس بصری‌اند. این دو نوع مرجع را با هم اشتباه نگیر. نمونه سبک را عیناً کپی نکن و متن، لوگو یا محصول داخل آن را بازتولید نکن؛ فقط ویژگی‌های بصری مناسب را برای موضوع جدید بازآفرینی کن. برای هر عنوان، اگر نمونه سبکی مناسب است شناسه آن را با قالب style:ID در آرایه social_reference_ids یا article_reference_ids مربوط به همان پلتفرم قرار بده؛ شناسه باید دقیقاً از نمونه‌های ضمیمه باشد. برای هر پلتفرم حداکثر یک شناسه سبک انتخاب کن و فقط وقتی واقعاً مناسب است آن را اضافه کن. اگر نمونه مناسبی نیست هیچ شناسه سبکی اضافه نکن. نام سبک و شناسه را داخل متن پرامپت تصویر ننویس و فیلد جداگانه‌ای مثل style_id یا image_prompt نساز؛ خروجی باید دقیقاً با ساختار JSON اصلی هماهنگ بماند. مشخصات نمونه‌ها: ".implode("\n",$styleLabels)."\n";
   }
   // General editorial policy; all industry-specific context must come from this user's own data.
   $prompt.="\n\nسیاست عمومی تولید تیترهای مقاله:\n".
   "۱) موضوع باید با اطلاعات، حوزه فعالیت، محصولات یا خدمات و مخاطبان همین کاربر ارتباط واقعی داشته باشد و برای مخاطب ارزش مستقل ایجاد کند.\n".
   "۲) موضوعات را به فهرست یا قالب ثابتی محدود نکن؛ زاویه‌های آموزشی، خبری، خلاق، تصویری، داستانی، مقایسه‌ای، کاربردی و سایر ایده‌های مرتبط آزادند.\n".

   "۴) ویژگی، عملکرد، مزیت، مشخصات فنی، آمار، استاندارد، ادعای علمی یا توصیه تخصصی را جعل نکن؛ ادعاهای تخصصی باید پشتوانه واقعی داشته باشند. تصاویر به‌تنهایی اثبات‌کننده ویژگی فنی یا عملکرد نیستند.\n".
   "۵) از اطلاعات کسب‌وکار، کلمات کلیدی، اسناد، بازخوردها و داده‌های جست‌وجوی واقعی موجود استفاده کن؛ حجم جست‌وجو، محبوبیت یا آمار را حدس نزن.\n".
   "۶) ایده‌ها باید از نظر نیاز مخاطب و نیت جست‌وجو متفاوت باشند؛ تیتر سوشال هر ایده نیز باید با موضوع و وعده مقاله همان ایده هماهنگ بماند.\n".
   "۷) از کلیک‌بیت، اغراق، شعار تبلیغاتی، موضوع نامرتبط و وعده‌ای که مقاله نمی‌تواند پاسخ دهد دوری کن.\n";
   $sharedTitleRules=require __DIR__.'/title_rules.php';
   $prompt.="\n\nقوانین مشترک و مرجع تیترنویسی که در آزمایش مدل‌ها نیز عیناً استفاده می‌شوند:\n".$sharedTitleRules;
   $content=[['type'=>'text','text'=>$prompt]];
   foreach($visualParts as $part)$content[]=$part;
   foreach($companyParts as $part)$content[]=$part;
   foreach($styleParts as $part)$content[]=$part;
   $result=$router->generate([['role'=>'system','content'=>'You are a senior SEO strategist and editorial headline writer. BEFORE drafting any title, internalize and apply every editorial, SEO, factual-accuracy, naming, diversity, length, and user-preference rule supplied in the user message. Plan each topic and title so it complies from the first word; do not draft a noncompliant title with the expectation that a later filter will remove, repair, shorten, or rewrite it. Generate exactly three distinct, useful article topics from the website business, company description, target keywords, search intent, and documented knowledge. Use business-specific naming and editorial constraints only when supported by the current user profile, preferences, or source material; never impose the rules of any single industry on all users. Do not invent product specifications, features, statistics, standards, scientific claims, or unsupported advice. Prefer practical, search-led educational topics that can be answered accurately from available evidence. Sometimes use a number in a title only when the article genuinely contains exactly that number of useful methods, points, or criteria; mix numbered and unnumbered titles naturally and never force numbers into every title. For every WordPress article title, the absolute maximum is 60 Unicode characters including spaces and punctuation; the preferred range is 45–60. Compose each title within this limit from the first word, planning its wording and sentence structure before drafting. Never draft an overlong title expecting a later filter, validator, rejection, repair, shortening, or rewrite. Keep titles fluent, complete Persian, non-clickbait, and distinct in search intent. User images are supporting references, never the primary source of topic selection. Inspect attached images and select only clearly relevant reference IDs. Return valid JSON only.'],['role'=>'user','content'=>$content]],['max_completion_tokens'=>3500,'response_format'=>['type'=>'json_object'],'single_attempt'=>true,'model'=>$selectedArticleTitleModel]);
   try {
    $usage=is_array($result['usage']??null)?$result['usage']:[];
    $inputTokens=max(0,(int)($usage['prompt_tokens']??0));
    $outputTokens=max(0,(int)($usage['completion_tokens']??0));
    $totalTokens=max(0,(int)($usage['total_tokens']??($inputTokens+$outputTokens)));
    $cachedTokens=max(0,(int)($usage['prompt_tokens_details']['cached_tokens']??0));
    $usageStmt=$pdo->prepare('INSERT INTO ai_usage_logs(user_id,operation_id,provider,model,request_id,input_tokens,output_tokens,total_tokens,cached_input_tokens) VALUES(:uid,:oid,:provider,:model,:request_id,:input_tokens,:output_tokens,:total_tokens,:cached_tokens)');
    $usageStmt->execute(['uid'=>(int)$uid,'oid'=>(int)$operationId,'provider'=>(string)($result['provider']??''),'model'=>(string)($result['model']??''),'request_id'=>isset($result['request_id'])?(string)$result['request_id']:null,'input_tokens'=>$inputTokens,'output_tokens'=>$outputTokens,'total_tokens'=>$totalTokens,'cached_tokens'=>$cachedTokens]);
   } catch(Throwable $usageError) { error_log('[AI usage logging] '.$usageError->getMessage()); }
   $decoded=json_decode((string)$result['content'],true);$topics=$decoded['topics']??null;
   if(!is_array($topics)||count($topics)<($action==='generate_replacement_topic'?1:3))ops_json(502,['success'=>false,'message'=>'هوش مصنوعی تیترهای معتبر برنگرداند؛ فهرست قبلی بدون تغییر باقی ماند.']);
   if($action!=='generate_replacement_topic')$topics=array_slice($topics,0,3);
   // Generate both final headlines for each card with one shared model per card.
   $topicTitleModels=[];$lastTopicTitleModel='';$acceptedTopicTitles=[];
   foreach($topics as $topicIndex=>&$topicItem){
    $seedTitle=trim((string)($topicItem['title']??''));
    if($seedTitle==='')ops_json(502,['success'=>false,'message'=>'موضوع اولیه معتبر نیست؛ فهرست قبلی حفظ شد.']);
    $topicTitleModel=ops_next_task_model($pdo,$titleRouting,'article_title_models',$allowedTitleModels,'topic_title_model_round_robin_index',$lastTopicTitleModel);
    $lastTopicTitleModel=$topicTitleModel;
    // Apply shared editorial rules and model-specific accepted/rejected title feedback to the final pair.
    $selectedTitleModel=$topicTitleModel;
    $topicTitleRules=require __DIR__.'/title_rules.php';
    $pairContext=[];
    if(trim((string)($p['site_topic']??''))!=='')$pairContext[]='حوزه کسب‌وکار: '.trim((string)$p['site_topic']);
    if(trim((string)($p['site_description']??''))!=='')$pairContext[]='توضیحات کسب‌وکار: '.trim((string)$p['site_description']);
    if(trim((string)($p['keywords']??''))!=='')$pairContext[]='کلمات کلیدی سایت: '.trim((string)$p['keywords']);
    if($profileContext)$pairContext[]='اطلاعات تکمیلی کسب‌وکار و ترجیحات کاربر: '.implode('؛ ',$profileContext);
    if($textKnowledge)$pairContext[]='قواعد نگارش و اسناد مرجع کاربر: '.implode("\n",$textKnowledge);
    if($activeKeywordTags)$pairContext[]='کلمات کلیدی فعال: '.implode('، ',$activeKeywordTags);
    $avoidTitles=array_slice(array_values(array_unique(array_merge($promptPreviousTitles,$acceptedTopicTitles))),0,120);
    $avoidText=$avoidTitles?"\nتیترهای قبلی و ممنوع برای تکرار یا بازنویسی: ".implode(' | ',$avoidTitles):'';
    $pairPrompt="برای همین موضوع، دو تیتر نهایی هماهنگ تولید کن. تمام قوانین تحریریه زیر الزامی‌اند و باید پیش از نوشتن رعایت شوند؛ تیتر را مطابق آن‌ها از ابتدا بساز، نه اینکه بعداً کوتاه یا اصلاح کنی. تیتر مقاله حداکثر ۶۰ نویسه است. برای تیتر سوشال سقف عددی یا طول ثابت تعیین نکن؛ آن را تا جای ممکن کوتاه، کامل، روان و جذاب بنویس، بدون حذف هسته معنا. تیتر سوشال باید همان وعده مقاله را با ساختار و بیان مستقل منتقل کند. موضوع، محصول، مخاطب و وعده واقعی را حفظ کن و موضوع تازه یا ادعای تأییدنشده نساز. تیتر این باکس باید از نظر زاویه، شروع، ساختار و واژگان با تیترهای قبلی متفاوت باشد. فقط JSON معتبر با ساختار {\"article_title\":\"...\",\"social_title\":\"...\"} برگردان.\n\nقوانین کامل تیترنویسی:\n".$topicTitleRules."\n\nزمینه واقعی کسب‌وکار:\n".implode("\n",$pairContext)."\n\nموضوع اولیه: ".$seedTitle.$avoidText;
    $pairResult=$router->generate([['role'=>'system','content'=>'You are a senior Persian SEO and editorial headline writer. Follow every editorial rule and business-specific context in the user message. Preserve factual accuracy, fluent natural Persian, meaningful reader value, and genuine diversity. Do not invent claims or force a template. The WordPress title must not exceed 60 Unicode characters. Do not impose an arbitrary character limit on the social title. Return valid JSON only with article_title and social_title.'],['role'=>'user','content'=>$pairPrompt]],['max_completion_tokens'=>1800,'response_format'=>['type'=>'json_object'],'single_attempt'=>true,'model'=>$topicTitleModel]);
    $pair=json_decode((string)($pairResult['content']??''),true);
    $articleTitle=trim((string)($pair['article_title']??''));$socialTitle=trim((string)($pair['social_title']??''));
    $articleTitleLength=mb_strlen($articleTitle,'UTF-8');
    if($articleTitle===''||$socialTitle===''||$articleTitleLength>60){
     $pairProblems=[];
     if($articleTitle==='')$pairProblems[]='تیتر مقاله خالی یا در خروجی JSON موجود نیست';
     if($socialTitle==='')$pairProblems[]='تیتر سوشال خالی یا در خروجی JSON موجود نیست';
     if($articleTitleLength>60)$pairProblems[]='طول تیتر مقاله '.$articleTitleLength.' نویسه است؛ حداکثر مجاز ۶۰ نویسه است';
     $pairRaw=trim((string)($pairResult['content']??''));
     $pairRaw=preg_replace('/\\s+/u',' ',$pairRaw);
     $pairRaw=mb_substr($pairRaw,0,1200,'UTF-8');
     $pairProviderError=trim((string)($pairResult['error']??$pairResult['message']??''));
     $pairDebug='مدل: '.$topicTitleModel.' | '.implode('؛ ',$pairProblems);
     if($pairProviderError!=='')$pairDebug.=' | خطای سرویس: '.mb_substr($pairProviderError,0,500,'UTF-8');
     if($pairRaw!=='')$pairDebug.=' | پاسخ خام مدل: '.$pairRaw;
     error_log('[Paired title validation] '.$pairDebug);
     ops_json(502,['success'=>false,'message'=>'تولید جفت تیتر معتبر ناموفق بود؛ فهرست قبلی حفظ شد. '.$pairDebug]);
    }
    $topicItem['title']=$articleTitle;$topicItem['social_title']=$socialTitle;$topicTitleModels[$topicIndex]=$topicTitleModel;$acceptedTopicTitles[]=$articleTitle;$acceptedTopicTitles[]=$socialTitle;
    try{$pairUsage=$pairResult['usage']??[];$pairIn=max(0,(int)($pairUsage['prompt_tokens']??0));$pairOut=max(0,(int)($pairUsage['completion_tokens']??0));$pairTotal=max(0,(int)($pairUsage['total_tokens']??($pairIn+$pairOut)));$pairCached=max(0,(int)($pairUsage['prompt_tokens_details']['cached_tokens']??0));$pairUsageStmt=$pdo->prepare('INSERT INTO ai_usage_logs(user_id,operation_id,provider,model,request_id,input_tokens,output_tokens,total_tokens,cached_input_tokens) VALUES(:uid,:oid,:provider,:model,:request_id,:input_tokens,:output_tokens,:total_tokens,:cached_tokens)');$pairUsageStmt->execute(['uid'=>(int)$uid,'oid'=>(int)$operationId,'provider'=>(string)($pairResult['provider']??''),'model'=>(string)($pairResult['model']??$topicTitleModel),'request_id'=>isset($pairResult['request_id'])?(string)$pairResult['request_id']:null,'input_tokens'=>$pairIn,'output_tokens'=>$pairOut,'total_tokens'=>$pairTotal,'cached_tokens'=>$pairCached]);}catch(Throwable $pairUsageError){error_log('[Paired title usage logging] '.$pairUsageError->getMessage());}
   }
   unset($topicItem);
   $allowedStyles=[];foreach($styleLabels as $label){if(preg_match('/شناسه:\\s*([a-f0-9]{8,32})\\s*\\|\\s*نام:\\s*([^|]*)/u',$label,$sm))$allowedStyles[$sm[1]]=trim($sm[2]);}
   // Only allow product images that were actually attached to this vision request.
   // The full catalog remains available as text context, but unseen images must not be selectable.
   $allowedProductImages=array_fill_keys($visualImageIds,true);$allowedSocialReferenceIds=[];$allowedArticleReferenceIds=[];
   foreach($visualImageIds as $fn){$ref='product:'.$fn;$allowedSocialReferenceIds[$ref]=true;$allowedArticleReferenceIds[$ref]=true;}
   foreach($companyImageIds as $fn){$ref='company:'.$fn;$allowedSocialReferenceIds[$ref]=true;$allowedArticleReferenceIds[$ref]=true;}
   foreach($allowedStyles as $sid=>$stitle){$platforms=$allowedStylePlatforms[$sid]??[];if(in_array('instagram',$platforms,true))$allowedSocialReferenceIds['style:'.$sid]=true;if(in_array('website',$platforms,true))$allowedArticleReferenceIds['style:'.$sid]=true;}
   $insert=$pdo->prepare('INSERT INTO content_operation_topics(operation_id,user_id,position_no,title,social_title,image_prompt,style_reference_id,product_reference_ids,social_prompt,article_prompt,social_reference_ids,article_reference_ids,article_title_model,social_title_model,article_prompt_model,social_prompt_model,article_reference_model,social_reference_model) VALUES(:oid,:uid,:pos,:title,:social_title,:prompt,:style_id,:product_ids,:social_prompt,:article_prompt,:social_refs,:article_refs,:article_title_model,:social_title_model,:article_prompt_model,:social_prompt_model,:article_reference_model,:social_reference_model)');
   $normalizeTopicTitle=static function(string $value):array{$value=html_entity_decode(mb_strtolower(strip_tags($value),'UTF-8'),ENT_QUOTES|ENT_HTML5,'UTF-8');$value=str_replace(['ي','ك','ۀ','ة','أ','إ','‌','ـ'],['ی','ک','ه','ه','ا','ا',' ',''],$value);$value=preg_replace('/[^\\p{L}\\p{N}]+/u',' ',$value)??$value;$stop=['برای','از','با','در','به','و','یا','را','یک','این','آن','چگونه','چیست','راهنمای','بهترین','مناسب','های','ها'];$tokens=preg_split('/\\s+/u',trim($value),-1,PREG_SPLIT_NO_EMPTY)?:[];return array_values(array_unique(array_filter($tokens,static fn(string $token):bool=>mb_strlen($token,'UTF-8')>2&&!in_array($token,$stop,true))));};
   $topicTitleSimilarity=static function(string $left,string $right)use($normalizeTopicTitle):float{$a=$normalizeTopicTitle($left);$b=$normalizeTopicTitle($right);if(!$a||!$b)return 0.0;$intersection=count(array_intersect($a,$b));return $intersection/max(1,count(array_unique(array_merge($a,$b))));};
   $scoreImageReference=static function(string $topic,array $entry)use($normalizeTopicTitle):int{
    $name=trim((string)($entry['title']??''));$description=trim((string)($entry['description']??''));
    $topicTokens=$normalizeTopicTitle($topic);$nameTokens=$normalizeTopicTitle($name);$descriptionTokens=$normalizeTopicTitle($description);
    if(!$topicTokens)return 0;
    $nameMatches=array_values(array_intersect($topicTokens,$nameTokens));$descriptionMatches=array_values(array_intersect($topicTokens,$descriptionTokens));
    $score=count($nameMatches)*18+count($descriptionMatches)*3;
    if($name!==''&&mb_stripos($topic,$name,0,'UTF-8')!==false)$score+=120;
    $nameCoverage=count($nameTokens)?count($nameMatches)/count($nameTokens):0;
    $topicCoverage=count($topicTokens)?count($nameMatches)/count($topicTokens):0;
    if($nameCoverage>=0.75)$score+=35;
    if($topicCoverage>=0.50)$score+=20;
    foreach($topicTokens as $topicToken){foreach($nameTokens as $nameToken){if($topicToken!==$nameToken&&mb_strlen($topicToken,'UTF-8')>=4&&mb_strlen($nameToken,'UTF-8')>=4&&(mb_strpos($topicToken,$nameToken,0,'UTF-8')!==false||mb_strpos($nameToken,$topicToken,0,'UTF-8')!==false))$score+=4;}}
    return $score;
   };
   $previousCompanyRefs=[];$previousProductRefs=[];
   $previousRefsQuery=$pdo->prepare('SELECT social_reference_ids,article_reference_ids FROM content_operation_topics WHERE operation_id=:oid AND user_id=:uid');
   $previousRefsQuery->execute(['oid'=>$operationId,'uid'=>$uid]);
   foreach($previousRefsQuery->fetchAll(PDO::FETCH_ASSOC) as $previousRefRow){
    foreach(['social_reference_ids','article_reference_ids'] as $refColumn){
     $previousRefs=json_decode((string)($previousRefRow[$refColumn]??'[]'),true);
     if(is_array($previousRefs))foreach($previousRefs as $previousRef)if(is_string($previousRef)){
      if(strpos($previousRef,'company:')===0)$previousCompanyRefs[]=$previousRef;
      elseif(strpos($previousRef,'product:')===0)$previousProductRefs[]=$previousRef;
     }
    }
   }
   $previousCompanyRefs=array_values(array_unique($previousCompanyRefs));$previousProductRefs=array_values(array_unique($previousProductRefs));$usedCompanyRefs=[];$usedProductRefs=[];
   $selectTopicImageReferences=static function(string $topic)use($productReferenceCatalog,$companyReferenceCatalog,$useProductImages,$useCompanyImages,$scoreImageReference,$normalizeTopicTitle,$previousCompanyRefs,$previousProductRefs,&$usedCompanyRefs,&$usedProductRefs):array{
    $rankCatalog=static function(array $catalog)use($topic,$scoreImageReference):array{foreach($catalog as &$entry){$entry['score']=$scoreImageReference($topic,$entry);}unset($entry);usort($catalog,static fn($a,$b)=>($b['score']<=>$a['score'])?:((int)$a['order']<=>(int)$b['order']));return $catalog;};
    $products=$useProductImages?$rankCatalog($productReferenceCatalog):[];$companies=$useCompanyImages?$rankCatalog($companyReferenceCatalog):[];
    $normalized=mb_strtolower($topic,'UTF-8');$normalized=str_replace(['ي','ك','‌','ـ'],['ی','ک',' ',''],$normalized);
    $requiredProductTerms=$normalizeTopicTitle($normalized);
    $products=array_values(array_filter($products,static function(array $entry)use($requiredProductTerms):bool{
     if(!$requiredProductTerms)return (int)($entry['score']??0)>=5;
     $meta=mb_strtolower(trim((string)($entry['title']??'').' '.(string)($entry['description']??'')),'UTF-8');
     $meta=str_replace(['ي','ك','‌','ـ'],['ی','ک',' ',''],$meta);
     $metaTokens=preg_split('/\\s+/u',trim(preg_replace('/[^\\p{L}\\p{N}]+/u',' ',$meta)??$meta),-1,PREG_SPLIT_NO_EMPTY)?:[];
     return (bool)array_intersect($requiredProductTerms,$metaTokens);
    }));
    $productIntent=(bool)preg_match('/(?:^|\\s)(?:محصول(?:ات|ی)?|کالا(?:ها|ی)?|خدمت(?:ها|ی)?|بسته.?بندی|خرید|انتخاب|کاربرد|ویژگی|مزایا|مشخصات|مصرف|نگهداری)(?:\\s|$)/u',$normalized);
    $strongCompanyIntent=(bool)preg_match('/معرفی\\s*(?:شرکت|کارخانه|مجموعه)|درباره\\s*(?:شرکت|کارخانه|مجموعه)|تاریخچه\\s*(?:شرکت|کارخانه)|بازدید\\s*از\\s*(?:کارخانه|شرکت)|خط\\s*تولید|مراحل\\s*(?:ساخت|تولید)|فرایند\\s*تولید|فرآیند\\s*تولید|نحوه\\s*(?:ساخت|تولید)|تجهیزات\\s*(?:خط\\s*تولید|کارخانه|تولید)|ماشین\\s*آلات\\s*(?:خط\\s*تولید|کارخانه|تولید)|کنترل\\s*کیفیت|آزمایشگاه\\s*(?:کارخانه|تولید|کنترل)?|ظرفیت\\s*تولید|استانداردهای?\\s*(?:تولید|کارخانه)|سالن\\s*تولید|محوطه\\s*کارخانه|انبار\\s*(?:کارخانه|محصولات)|نیروی\\s*انسانی\\s*(?:شرکت|کارخانه)|مدیریت\\s*(?:شرکت|کارخانه)|شرکت\\s*(?:تولیدی|سازنده)/u',$normalized);
    $bestProduct=(int)($products[0]['score']??0);
    $relevantCompanies=array_values(array_filter($companies,static fn($entry)=>(int)($entry['score']??0)>0));
    $productIntent=(bool)preg_match('/(?:محصول|کالا|خرید|انتخاب|کاربرد|ویژگی|مزایا|مشخصات|مصرف|نگهداری|بسته.?بندی)/u',$normalized);
    $bestProduct=(int)($products[0]['score']??0);$bestCompany=(int)($companies[0]['score']??0);
    $companyFocus=$strongCompanyIntent&&!$productIntent;
    if($companyFocus){$chosen=$relevantCompanies;$prefix='company:';}
    elseif($productIntent||$bestProduct>=$bestCompany){$chosen=$products;$prefix='product:';}
    else{$chosen=$relevantCompanies;$prefix='company:';}
    if(!$chosen){$chosen=$prefix==='product:'?$relevantCompanies:$products;$prefix=$prefix==='product:'?'company:':'product:';}
    $selected=[];$used=$prefix==='product:'?$usedProductRefs:$usedCompanyRefs;$previous=$prefix==='product:'?$previousProductRefs:$previousCompanyRefs;
    foreach($chosen as $entry){$ref=$prefix.(string)$entry['id'];if(in_array($ref,$used,true)||in_array($ref,$previous,true))continue;$selected[]=$ref;if(count($selected)>=3)break;}
    if(!$selected)foreach($chosen as $entry){$selected[]=$prefix.(string)$entry['id'];if(count($selected)>=3)break;}
    if($prefix==='product:')$usedProductRefs=array_merge($usedProductRefs,$selected);else $usedCompanyRefs=array_merge($usedCompanyRefs,$selected);
    return $selected;
   };
   $seen=[];$pos=0;$newRows=[];
   $imageSelectorModels=['gpt-6-luna','gpt-4o-mini','gpt-5.6-luna'];$selectorCatalog=[];$selectorCatalogBytes=0;
   foreach($productReferenceCatalog as $entry){if(count($selectorCatalog)>=50)break;$filename=(string)$entry['id'];$path=ops_safe_image_path($imageDir,$filename,$base.'/user_uploads/user_'.(int)$uid);if($path===null)continue;$imageRead=ops_read_image_bytes($path,2*1024*1024);if($imageRead===null)continue;$bytes=$imageRead['bytes'];$mime=$imageRead['mime'];if($selectorCatalogBytes+strlen($bytes)>16*1024*1024)continue;$selectorCatalogBytes+=strlen($bytes);$selectorCatalog['product:'.$filename]=['bytes'=>$bytes,'mime'=>$mime,'title'=>(string)$entry['title'],'description'=>(string)$entry['description']];}
   $selectorKey=null;$selectorBaseUrl='https://api.openai.com/v1';
   if($selectorCatalog){require_once dirname(__DIR__,2).'/modules/dashboard/services/AIProviderSettings.php';$selectorSettings=new AIProviderSettings(['timeout'=>90]);$selectorProvider=$selectorSettings->getProvider('openai');$selectorKey=$selectorSettings->getProviderApiKey('openai');$selectorBaseUrl=ops_openai_base_url((string)($selectorProvider['base_url']??$selectorBaseUrl));}
   foreach($topics as $topicIndex=>$t){
    $topicTitleModel=(string)($topicTitleModels[$topicIndex]??$selectedArticleTitleModel);
    $title=trim((string)($t['title']??''));$socialTitle=trim((string)($t['social_title']??''));$socialPrompt=trim((string)($t['social_prompt']??''));$articlePrompt=trim((string)($t['article_prompt']??''));$ip=$articlePrompt;$styleId='';
    $socialRefs=[];$articleRefs=[];$referenceSelectorModel='';
    if($selectorCatalog&&$selectorKey&&function_exists('curl_multi_init')){
     $articleRankedRefs=[];$socialRankedRefs=[];
     foreach($selectorCatalog as $candidateRef=>$candidateEntry){
      $candidateMeta=['title'=>$candidateEntry['title'],'description'=>$candidateEntry['description']];
      $articleRankedRefs[]=['ref'=>$candidateRef,'score'=>$scoreImageReference($title,$candidateMeta)];
      $socialRankedRefs[]=['ref'=>$candidateRef,'score'=>$scoreImageReference($socialTitle!==''?$socialTitle:$title,$candidateMeta)];
     }
     $rankCandidates=static function(array $rows):array{usort($rows,static fn($a,$b)=>($b['score']<=>$a['score']));return array_column(array_slice($rows,0,5),'ref');};
     // Reserve candidate slots for each headline independently so one title cannot crowd out the other.
     $candidateRefs=array_values(array_unique(array_merge($rankCandidates($articleRankedRefs),$rankCandidates($socialRankedRefs))));
      $selectorInstruction='تیتر دقیق وردپرس: '.$title.' | تیتر دقیق سوشال: '.$socialTitle.' | تصاویر واقعی محصولات بانک کاربر را با موضوع و نام محصول در تیتر تطبیق بده. نام دقیق محصول و آنچه واقعاً در تصویر دیده می‌شود از شباهت کلی توضیحات مهم‌تر است. تصویر محصول دیگری را فقط به‌خاطر شباهت رنگ، جنس یا کاربرد انتخاب نکن. اگر نام محصول در تیتر آمده، همان محصول را در اولویت قرار بده. برای مقاله و سوشال جداگانه حداکثر سه شناسه مرتبط انتخاب کن؛ اگر ارتباط کافی نیست آرایه خالی بده و تصویر نامرتبط تحمیل نکن. فقط JSON با ساختار {"article_reference_ids":["product:filename"],"social_reference_ids":["product:filename"],"confidence":0} بده. شناسه‌ها باید دقیقاً از تصاویر زیر باشند.';
      $selectorContent=[['type'=>'text','text'=>$selectorInstruction]];
     $selectorImageBytes=0;
     foreach($candidateRefs as $candidate){$entry=$selectorCatalog[$candidate];$entryBytes=strlen($entry['bytes']);if($selectorImageBytes+$entryBytes>8*1024*1024)continue;$selectorImageBytes+=$entryBytes;$selectorContent[]=['type'=>'text','text'=>'شناسه: '.$candidate.' | نام: '.$entry['title'].' | توضیح: '.$entry['description']];$selectorContent[]=['type'=>'image_url','image_url'=>['url'=>'data:'.$entry['mime'].';base64,'.base64_encode($entry['bytes']),'detail'=>'high']];}
     $multiSelector=curl_multi_init();$selectorHandles=[];$selectorBuffers=[];$selectorTooLarge=[];
     $selectorModelForTopic=$imageSelectorModels[((int)$topicIndex)%count($imageSelectorModels)];
     foreach([$selectorModelForTopic] as $selectorModel){$payload=['model'=>$selectorModel,'messages'=>[['role'=>'user','content'=>$selectorContent]],'max_completion_tokens'=>300];if($selectorModel!=='gpt-4o-mini')$payload['reasoning_effort']='low';ops_openai_add_multi_request($multiSelector,$selectorModel,$payload,$selectorBaseUrl,$selectorKey,$selectorHandles,$selectorBuffers,$selectorTooLarge,90);}
     do{$selectorStatus=curl_multi_exec($multiSelector,$selectorRunning);if($selectorRunning)curl_multi_select($multiSelector,1.0);}while($selectorRunning&&$selectorStatus===CURLM_OK);
     $selectorResponses=[];
     foreach($selectorHandles as $selectorModel=>$ch){$response=$selectorBuffers[$selectorModel]??'';$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$curlError=curl_error($ch);curl_multi_remove_handle($multiSelector,$ch);curl_close($ch);if(!empty($selectorTooLarge[$selectorModel])||$curlError!=='')continue;$data=json_decode((string)$response,true);if($http<200||$http>=300||!is_array($data))continue;$raw=trim((string)($data['choices'][0]['message']['content']??''));$parsed=json_decode($raw,true);if(!is_array($parsed)&&preg_match('/\\{[^{}]*\\}/s',$raw,$match))$parsed=json_decode($match[0],true);if(!is_array($parsed))continue;$a=array_slice(array_values(array_unique(array_filter($parsed['article_reference_ids']??[],static fn($ref)=>is_string($ref)&&isset($selectorCatalog[$ref])))),0,3);$s=array_slice(array_values(array_unique(array_filter($parsed['social_reference_ids']??[],static fn($ref)=>is_string($ref)&&isset($selectorCatalog[$ref])))),0,3);$selectorResponses[$selectorModel]=['article'=>$a,'social'=>$s,'confidence'=>max(0,min(100,(int)($parsed['confidence']??50)))];}
     curl_multi_close($multiSelector);
     if($selectorResponses){$scores=[];foreach($selectorResponses as $model=>$vote){$sig=json_encode(['a'=>$vote['article'],'s'=>$vote['social']]);$scores[$sig]=($scores[$sig]??0)+1;}$winner='';$best=-1;foreach($selectorResponses as $model=>$vote){$sig=json_encode(['a'=>$vote['article'],'s'=>$vote['social']]);$score=$scores[$sig]*1000+$vote['confidence'];if($score>$best){$best=$score;$winner=$model;}}if($winner!==''){$referenceSelectorModel=$winner;$articleRefs=$selectorResponses[$winner]['article'];$socialRefs=$selectorResponses[$winner]['social'];}}
    }
    if(!$socialRefs)$socialRefs=$selectTopicImageReferences($socialTitle!==''?$socialTitle:$title);
    if(!$articleRefs)$articleRefs=$selectTopicImageReferences($title);
    $socialRefs=array_slice(array_values(array_unique($socialRefs)),0,3);$articleRefs=array_slice(array_values(array_unique($articleRefs)),0,3);
    $articleReferenceModel=$referenceSelectorModel;$socialReferenceModel=$referenceSelectorModel;
    $productIds=[];foreach(array_unique(array_merge($socialRefs,$articleRefs)) as $rid)if(strpos($rid,'product:')===0)$productIds[]=substr($rid,8);
    $key=mb_strtolower($title,'UTF-8');
    if($title===''||$socialTitle===''||isset($seen[$key]))continue;
    if(mb_strlen($title,'UTF-8')>60)$title=trim(mb_substr($title,0,60,'UTF-8'));
    if(mb_strlen($socialTitle,'UTF-8')>50)$socialTitle=trim(mb_substr($socialTitle,0,50,'UTF-8'));
    $title=preg_replace('/[：:،,;؛\-–—\s]+$/u','',$title)??$title;
    $key=mb_strtolower($title,'UTF-8');if(isset($seen[$key]))continue;
    $tooSimilarToPrevious=false;foreach($previousTitles as $previousTitle){if($topicTitleSimilarity($title,(string)$previousTitle)>=0.70){$tooSimilarToPrevious=true;break;}}
    if($tooSimilarToPrevious)continue;
    foreach($newRows as $acceptedRow){if($topicTitleSimilarity($title,(string)$acceptedRow['title'])>=0.72){$tooSimilarToPrevious=true;break;}}
    if($tooSimilarToPrevious)continue;
    $seen[$key]=true;
    $pos++;
    $newRows[]=['oid'=>$operationId,'uid'=>$uid,'pos'=>$pos,'title'=>$title,'social_title'=>$socialTitle,'prompt'=>$ip,'style_id'=>$styleId,'product_ids'=>json_encode($productIds,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'social_prompt'=>$socialPrompt,'article_prompt'=>$articlePrompt,'social_refs'=>json_encode($socialRefs,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'article_refs'=>json_encode($articleRefs,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'article_title_model'=>$topicTitleModel,'social_title_model'=>$topicTitleModel,'article_prompt_model'=>'','social_prompt_model'=>'','article_reference_model'=>$articleReferenceModel,'social_reference_model'=>$socialReferenceModel];
    if($pos===3)break;
   }
   if($pos!==3)ops_json(502,['success'=>false,'message'=>'سه عنوان کوتاه و یکتا ساخته نشد؛ فهرست قبلی بدون تغییر باقی ماند.']);
   $pdo->beginTransaction();
   try{
    if($action==='regenerate_topics'){$del=$pdo->prepare('DELETE FROM content_operation_topics WHERE operation_id=:oid AND user_id=:uid');$del->execute(['oid'=>$operationId,'uid'=>$uid]);}
    foreach($newRows as $row)$insert->execute($row);
    $pdo->commit();
   }catch(Throwable $replaceError){if($pdo->inTransaction())$pdo->rollBack();throw $replaceError;}
  }
  ops_json(200,['success'=>true,'message'=>'فهرست عنوان‌ها با بررسی تصاویر و پایگاه دانش متنی آماده است.']);
 }
 if ($action==='replace_reference_image') {
  $topicId=filter_var($_POST['topic_id']??null,FILTER_VALIDATE_INT);$slot=(string)($_POST['slot']??'');$referenceId=trim((string)($_POST['reference_id']??''));
  if(!$topicId||!in_array($slot,['article','social'],true)||!preg_match('/^(product|company):[A-Za-z0-9._-]+$/',$referenceId))ops_json(422,['success'=>false,'message'=>'تصویر انتخاب‌شده معتبر نیست.']);
  $column=$slot==='article'?'article_reference_ids':'social_reference_ids';$modelColumn=$slot==='article'?'article_reference_model':'social_reference_model';
  $q=$pdo->prepare("SELECT `$column` AS refs,`$modelColumn` AS selector_model,title,social_title FROM content_operation_topics WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status<>'sent' LIMIT 1");$q->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);$topic=$q->fetch(PDO::FETCH_ASSOC);if(!$topic)ops_json(404,['success'=>false,'message'=>'موضوع پیدا نشد یا ارسال شده است.']);
  $current=json_decode((string)($topic['refs']??'[]'),true);if(!is_array($current))$current=[];$replaceIndex=array_search($referenceId,$current,true);if($replaceIndex===false)ops_json(409,['success'=>false,'message'=>'این تصویر دیگر در فهرست تصاویر موضوع نیست.']);
  $prefix=strpos($referenceId,'company:')===0?'company:':'product:';$folder=$prefix==='company:'?'company_images':'knowledge_images';
  $siteUrl=rtrim(trim(tenant_setting_get($pdo,(int)$uid,'wp_site_url')),'/');$siteKey=tenant_site_key($pdo,(int)$uid,$siteUrl);$dir=dirname(__DIR__,2).'/user_uploads/user_'.(int)$uid.'/sites/'.$siteKey.'/'.$folder;
  $legacyManifest=$dir.'/manifest.json';$manifestPath=app_user_json_path((int)$uid,'uploads/sites/'.$siteKey.'/'.$folder.'/manifest.json');if(is_file($legacyManifest))$manifestPath=app_json_path_from_legacy($legacyManifest,(int)$uid);$manifest=ops_read_json_array($manifestPath,'فهرست تصاویر مرجع');$pool=[];$manifestByRef=[];
  foreach($manifest as $item){if(!is_array($item))continue;$fn=(string)($item['stored_name']??'');$full=ops_safe_image_path($dir,$fn,$base.'/user_uploads/user_'.(int)$uid);if($full===null)continue;$mime=(new finfo(FILEINFO_MIME_TYPE))->file($full);if(!in_array($mime,['image/jpeg','image/png','image/webp'],true))continue;$ref=$prefix.$fn;$manifestByRef[$ref]=trim((string)($item['title']??''));if(!in_array($ref,$current,true))$pool[$ref]=$full;}
  if(!$pool)ops_json(409,['success'=>false,'message'=>'تصویر جایگزین دیگری در بانک تصاویر همین کاربر وجود ندارد.']);
  $candidateRefs=array_keys($pool);if(count($candidateRefs)>8){$keys=array_rand($candidateRefs,8);$candidateRefs=array_map(static fn($k)=>$candidateRefs[$k],$keys);}
  $modelNames=['gpt-6-luna'=>'GPT-6 Luna','gpt-4o-mini'=>'GPT-4o mini','gpt-5.6-luna'=>'GPT-5.6 Luna'];
  $pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_image_selector_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,topic_id BIGINT UNSIGNED NOT NULL,slot VARCHAR(16) NOT NULL,model_name VARCHAR(120) NOT NULL,replacement_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,score SMALLINT NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_image_selector_topic(user_id,topic_id),KEY idx_image_selector_model(model_name,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");$fixedStmt=$pdo->prepare("SELECT model_name FROM content_operation_image_selector_feedback WHERE user_id=:uid AND topic_id=:topic LIMIT 1");$fixedStmt->execute(['uid'=>$uid,'topic'=>$topicId]);$fixedModel=trim((string)$fixedStmt->fetchColumn());$models=$fixedModel!==''&&isset($modelNames[$fixedModel])?[$fixedModel]:array_keys($modelNames);
  $content=[['type'=>'text','text'=>"موضوع: ".(string)$topic['title']."\nتیتر سوشال: ".(string)$topic['social_title']."\nتصویر فعلی که باید جایگزین شود: ".$referenceId."\nاز میان تصاویر زیر فقط بهترین تصویر مرتبط با همین موضوع را انتخاب کن. فقط شناسه دقیق یکی از تصاویر را در قالب JSON بده: {\"ref\":\"product:filename.jpg\",\"confidence\":90}. شناسه دیگری نساز. تصاویر را واقعاً بررسی کن؛ صرفاً از روی نام فایل تصمیم نگیر."]];
  $replacementImageBytes=0;
  foreach($candidateRefs as $candidate){$full=$pool[$candidate];$imageRead=ops_read_image_bytes($full,2*1024*1024);if($imageRead===null)continue;$bytes=$imageRead['bytes'];$mime=$imageRead['mime'];if($replacementImageBytes+strlen($bytes)>8*1024*1024)continue;$replacementImageBytes+=strlen($bytes);$base64=base64_encode($bytes);$label=$manifestByRef[$candidate]!==''?$manifestByRef[$candidate]:basename(substr($candidate,strpos($candidate,':')+1));$content[]=['type'=>'text','text'=>'شناسه: '.$candidate.' | عنوان ثبت‌شده: '.$label];$content[]=['type'=>'image_url','image_url'=>['url'=>'data:'.$mime.';base64,'.$base64,'detail'=>'low']];}
  if(count($content)<3)ops_json(409,['success'=>false,'message'=>'تصاویر بانک قابل خواندن نیستند.']);
  require_once dirname(__DIR__,2).'/modules/dashboard/services/AIProviderSettings.php';$aiSettings=new AIProviderSettings(['timeout'=>90]);$providerConfig=$aiSettings->getProvider('openai');$apiKey=$aiSettings->getProviderApiKey('openai');if(!$apiKey||!function_exists('curl_multi_init'))ops_json(503,['success'=>false,'message'=>'اتصال هم‌زمان به مدل‌های انتخاب تصویر در دسترس نیست.']);$baseUrl=ops_openai_base_url((string)($providerConfig['base_url']??'https://api.openai.com/v1'));$multi=curl_multi_init();$handles=[];$buffers=[];$tooLarge=[];
  foreach($models as $model){$payload=['model'=>$model,'messages'=>[['role'=>'user','content'=>$content]],'max_completion_tokens'=>250];if(preg_match('/^gpt-(?:6(?:[.-]|$)|5\\.6(?:-|$))/',strtolower($model)))$payload['reasoning_effort']='low';ops_openai_add_multi_request($multi,$model,$payload,$baseUrl,$apiKey,$handles,$buffers,$tooLarge,90);}
  do{$multiStatus=curl_multi_exec($multi,$running);if($running)curl_multi_select($multi,1.0);}while($running&&$multiStatus===CURLM_OK);
  $votes=[];$confidenceByModel=[];$modelErrors=[];
  foreach($handles as $model=>$ch){$response=$buffers[$model]??'';$httpCode=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$curlError=curl_error($ch);curl_multi_remove_handle($multi,$ch);curl_close($ch);$data=json_decode((string)$response,true);if(!empty($tooLarge[$model])||$curlError!==''||$httpCode<200||$httpCode>=300||!is_array($data)){$modelErrors[]=$model.': '.($data['error']['message']??$curlError?:(!empty($tooLarge[$model])?'پاسخ بزرگ‌تر از حد مجاز':'پاسخ نامعتبر'));continue;}$raw=trim((string)($data['choices'][0]['message']['content']??''));$parsed=json_decode($raw,true);if(!is_array($parsed)&&preg_match('/\{[^{}]*\}/s',$raw,$match))$parsed=json_decode($match[0],true);$chosen=trim((string)($parsed['ref']??''));$confidence=max(0,min(100,(int)($parsed['confidence']??50)));if(!isset($pool[$chosen]))continue;$votes[$chosen]=($votes[$chosen]??0)+1;$confidenceByModel[$model]=['ref'=>$chosen,'confidence'=>$confidence];}
  curl_multi_close($multi);
  if(!$votes)ops_json(502,['success'=>false,'message'=>'مدل‌های انتخاب تصویر نتوانستند تصویر مناسبی از بانک کاربر انتخاب کنند.']);
  uksort($votes,static function($a,$b)use($votes,$confidenceByModel){if($votes[$a]!==$votes[$b])return $votes[$b]<=>$votes[$a];$ca=0;$cb=0;foreach($confidenceByModel as $entry){if($entry['ref']===$a)$ca=max($ca,$entry['confidence']);if($entry['ref']===$b)$cb=max($cb,$entry['confidence']);}return $cb<=>$ca;});
  $selected=(string)array_key_first($votes);$selectorModel=$fixedModel;
  if($selectorModel===''||!isset($modelNames[$selectorModel])){$bestConfidence=-1;foreach($confidenceByModel as $model=>$entry){if($entry['ref']===$selected&&$entry['confidence']>$bestConfidence){$bestConfidence=$entry['confidence'];$selectorModel=$model;}}}
  if($selectorModel===''||!isset($modelNames[$selectorModel]))$selectorModel=(string)array_key_first($confidenceByModel);
  $updated=$current;$updated[$replaceIndex]=$selected;
  $pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_image_selector_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,topic_id BIGINT UNSIGNED NOT NULL,slot VARCHAR(16) NOT NULL,model_name VARCHAR(120) NOT NULL,replacement_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,score SMALLINT NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_image_selector_topic(user_id,topic_id),KEY idx_image_selector_model(model_name,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  $pdo->beginTransaction();try{$feedback=$pdo->prepare("SELECT id,model_name,replacement_count,score FROM content_operation_image_selector_feedback WHERE user_id=:uid AND topic_id=:topic FOR UPDATE");$feedback->execute(['uid'=>$uid,'topic'=>$topicId,'slot'=>$slot]);$feedbackRow=$feedback->fetch(PDO::FETCH_ASSOC);$count=(int)($feedbackRow['replacement_count']??0)+1;$score=(int)($feedbackRow['score']??0);if($count>=2&&$score===0)$score=-1;if($feedbackRow){$selectorModel=(string)$feedbackRow['model_name'];$saveFeedback=$pdo->prepare("UPDATE content_operation_image_selector_feedback SET replacement_count=:count,score=:score WHERE id=:id");$saveFeedback->execute(['count'=>$count,'score'=>$score,'id'=>$feedbackRow['id']]);}else{$saveFeedback=$pdo->prepare("INSERT INTO content_operation_image_selector_feedback(user_id,operation_id,topic_id,slot,model_name,replacement_count,score) VALUES(:uid,:oid,:topic,:slot,:model,1,0)");$saveFeedback->execute(['uid'=>$uid,'oid'=>$operationId,'topic'=>$topicId,'slot'=>$slot,'model'=>$selectorModel]);}
   $save=$pdo->prepare("UPDATE content_operation_topics SET `$column`=:refs,article_reference_model=:model,social_reference_model=:model WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status<>'sent'");$save->execute(['refs'=>json_encode($updated,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'model'=>$selectorModel,'id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);$pdo->commit();
  }catch(Throwable $saveError){if($pdo->inTransaction())$pdo->rollBack();throw $saveError;}
  ops_json(200,['success'=>true,'message'=>$count===1?'تصویر جایگزین شد؛ ویرایش اول امتیازی ندارد.':($count===2?'تصویر جایگزین شد؛ یک امتیاز منفی برای مدل ثبت شد.':'تصویر جایگزین شد؛ همان مدل قبلی ادامه می‌دهد.'),'model'=>$selectorModel,'model_label'=>$modelNames[$selectorModel]??$selectorModel,'replacement_count'=>$count,'score'=>$score]);
 }
 if ($action==='regenerate_image_prompt') ops_json(403,['success'=>false,'message'=>'تولید و بازتولید پرامپت تصویر فعلاً غیرفعال است.']);
 if ($action==='regenerate_title') {
  $topicId=filter_var($_POST['topic_id']??null,FILTER_VALIDATE_INT);$slot=(string)($_POST['slot']??'');if(!$topicId||!in_array($slot,['article','social'],true))ops_json(422,['success'=>false,'message'=>'جایگاه خروجی معتبر نیست.']);
  $q=$pdo->prepare("SELECT * FROM content_operation_topics WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status<>'sent' LIMIT 1");$q->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);$topic=$q->fetch(PDO::FETCH_ASSOC);if(!$topic)ops_json(404,['success'=>false,'message'=>'موضوع پیدا نشد یا قبلاً ارسال شده است.']);
  $isTitle=$action==='regenerate_title';$field=$isTitle?($slot==='article'?'title':'social_title'):($slot==='article'?'article_prompt':'social_prompt');$modelField=$isTitle?($slot==='article'?'article_title_model':'social_title_model'):($slot==='article'?'article_prompt_model':'social_prompt_model');$feedbackSlot=$isTitle?$slot:'prompt_'.$slot;$oldText=trim((string)($topic[$field]??''));$oldModel=trim((string)($topic[$modelField]??''));
  if($isTitle&&$oldModel===''){$m=$pdo->prepare("SELECT model FROM ai_usage_logs WHERE operation_id=:oid AND user_id=:uid AND created_at<=:created ORDER BY id DESC LIMIT 1");$m->execute(['oid'=>$operationId,'uid'=>$uid,'created'=>(string)$topic['created_at']]);$oldModel=(string)$m->fetchColumn();}
  if($oldText!==''&&$oldModel!=='')ops_record_output_feedback($pdo,(int)$uid,(int)$operationId,(int)$topicId,$feedbackSlot,$oldModel,$oldText,'negative',-1);
  $routingStmt=$pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key='ai_task_routing' LIMIT 1");$routingStmt->execute();$routing=json_decode((string)$routingStmt->fetchColumn(),true);if(!is_array($routing))$routing=[];
  if($isTitle){$models=$routing[$slot.'_title_models']??['gpt-5-mini','gpt-4.1-mini','gpt-5.6-luna','gpt-4o-mini','gpt-6-luna'];$allowed=['gpt-5-mini','gpt-4.1-mini','gpt-5.6-luna','gpt-4o-mini','gpt-6-luna'];}else{$models=$routing[$slot.'_prompt_models']??['gpt-6-luna','gpt-4o-mini','gpt-5.6-luna'];$allowed=['gpt-6-luna','gpt-4o-mini','gpt-5.6-luna'];}
  $models=array_values(array_unique(array_filter(is_array($models)?$models:[],static fn($candidate)=>is_string($candidate)&&in_array($candidate,$allowed,true))));if(!$models)$models=$allowed;
  $otherModelField=$isTitle?($slot==='article'?'social_title_model':'article_title_model'):($slot==='article'?'social_prompt_model':'article_prompt_model');$otherModel=trim((string)($topic[$otherModelField]??''));if($otherModel!==''&&count($models)>1){$different=array_values(array_filter($models,static fn($candidate)=>$candidate!==$otherModel));if($different)$models=$different;}
  $model=ops_output_model($pdo,$models,$feedbackSlot,$oldModel);$siteUrl=rtrim(trim(tenant_setting_get($pdo,(int)$uid,'wp_site_url')),'/');$siteKey=tenant_site_key($pdo,(int)$uid,$siteUrl);$profileStmt=$pdo->prepare("SELECT site_topic,site_description,keywords FROM wp_publishing_settings WHERE user_id=:uid AND site_key=:site LIMIT 1");$profileStmt->execute(['uid'=>$uid,'site'=>$siteKey]);$profile=$profileStmt->fetch(PDO::FETCH_ASSOC)?:[];
  if($isTitle){$prompt="وظیفه تو ویرایش و بهترکردن تیتر موجود است، نه پیشنهاد موضوع تازه. فقط یک تیتر فارسی بهتر برای دقیقاً همان موضوع بنویس؛ هیچ توضیح یا گزینه اضافی نده.\nتیتر فعلی همین بخش که باید حفظ و بهینه شود: ".$oldText."\nتیتر وردپرس مرتبط: ".(string)$topic['title']."\nتیتر سوشال مرتبط: ".(string)$topic['social_title']."\nاطلاعات کسب‌وکار: ".(string)($profile['site_topic']??'')."؛ ".(string)($profile['site_description']??'')."؛ کلمات کلیدی: ".(string)($profile['keywords']??'')."\nقوانین قطعی: موضوع، منظور، محصول و موجودیت اصلی تیتر را تغییر نده. اگر نام محصول، نام دسته محصول، برند، مدل، جنس یا عبارت کلیدی مشخصی در تیتر فعلی یا تیتر مرتبط وجود دارد، همان عبارت را عیناً در تیتر جدید حفظ کن و حذف یا جایگزین نکن. محصول یا موضوع دیگری وارد نکن. فقط ساختار جمله، روانی، جذابیت و سئوی همین تیتر را بهتر کن. ادعا یا مشخصات ساختگی نساز.\nخروجی موردنظر: ".($slot==='article'?'تیتر وردپرس، حداکثر ۶۰ نویسه':'تیتر سوشال برای همان موضوع، روان و مستقل و هماهنگ با تیتر وردپرس، حداکثر ۵۰ نویسه')."\nتیتر قبلی را عیناً تکرار نکن.";$maxTokens=150;}
  else{$prompt="پرامپت فعلی را برای دقیقاً همان موضوع و همان محصول اصلاح و حرفه‌ای‌تر کن؛ موضوع تازه یا سناریوی نامرتبط نساز. فقط پرامپت نهایی را بده؛ بدون مقدمه و توضیح.\nموضوع و تیتر وردپرس: ".(string)$topic['title']."\nتیتر سوشال: ".(string)$topic['social_title']."\nپرامپت فعلی که باید مبنای اصلاح باشد: ".$oldText."\nشناسه‌های تصاویر مرجع انتخاب‌شده: ".(string)($topic[$slot.'_reference_ids']??'[]')."\nقوانین قطعی: نام محصول، مدل، دسته و هویت سوژه اصلی را حفظ کن؛ اگر نام محصول یا عبارت مشخصی در تیتر یا پرامپت فعلی آمده، آن را حذف یا عوض نکن. فقط ارتباط تصویر با موضوع، وضوح دستورها، ترکیب‌بندی، زاویه دوربین، نورپردازی و کیفیت عکاسی را بهتر کن. شکل واقعی محصول را تغییر نده و هیچ ویژگی، شیء، محصول یا جزئیات ساختگی اضافه نکن. خروجی باید مستقیماً همین موضوع را تصویر کند.";$maxTokens=900;}
  require_once dirname(__DIR__,2).'/modules/dashboard/services/AIProviderFactory.php';$router=AIProviderFactory::createRouter(['timeout'=>90,'max_retries'=>1]);$result=$router->generate([['role'=>'user','content'=>$prompt]],['model'=>$model,'single_attempt'=>true,'max_completion_tokens'=>$maxTokens]);$generated=trim((string)($result['content']??''));$generated=preg_replace('/^\s*```(?:text)?\s*|\s*```\s*$/u','',$generated)??$generated;$generated=trim($generated);
  if($generated===''||mb_strlen($generated,'UTF-8')>($isTitle?($slot==='article'?60:50):12000))ops_json(502,['success'=>false,'message'=>'خروجی معتبر تولید نشد؛ متن قبلی حفظ شد.']);
  $approvedColumn=$slot==='article'?'article_prompt_approved':'social_prompt_approved';$sql="UPDATE content_operation_topics SET `".$field."`=:value,`".$modelField."`=:model".(!$isTitle?",`".$approvedColumn."`=0":'')." WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status<>'sent'";$save=$pdo->prepare($sql);$save->execute(['value'=>$generated,'model'=>$model,'id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);
  ops_json(200,['success'=>true,'message'=>$isTitle?'تیتر جدید تولید شد.':'پرامپت جدید تولید شد.','text'=>$generated,'model'=>$model]);
 }
 if ($action==='accept_outputs') {
  $topicId=filter_var($_POST['topic_id']??null,FILTER_VALIDATE_INT);if(!$topicId)ops_json(422,['success'=>false,'message'=>'شناسه موضوع معتبر نیست.']);$q=$pdo->prepare("SELECT * FROM content_operation_topics WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status='final' LIMIT 1");$q->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);$topic=$q->fetch(PDO::FETCH_ASSOC);if(!$topic)ops_json(409,['success'=>false,'message'=>'موضوع هنوز در صف نهایی نیست.']);
  foreach(['article'=>'title','social'=>'social_title','prompt_article'=>'article_prompt','prompt_social'=>'social_prompt'] as $slot=>$field){$modelField=$slot==='article'?'article_title_model':($slot==='social'?'social_title_model':($slot==='prompt_article'?'article_prompt_model':'social_prompt_model'));$model=trim((string)($topic[$modelField]??''));if($model==='')continue;if(in_array($slot,['article','social'],true)){$editCheck=$pdo->prepare("SELECT id FROM content_operation_model_feedback WHERE user_id=:uid AND topic_id=:topic AND slot=:slot AND feedback_type='edit' AND edited_text=:current LIMIT 1");$editCheck->execute(['uid'=>$uid,'topic'=>$topicId,'slot'=>$slot,'current'=>(string)($topic[$field]??'')]);if($editCheck->fetchColumn())continue;}ops_record_output_feedback($pdo,(int)$uid,(int)$operationId,(int)$topicId,$slot,$model,(string)($topic[$field]??''),'positive',1);}$description=trim((string)($topic['social_description']??''));$descriptionModel=trim((string)($topic['social_description_model']??''));if($description!==''&&$descriptionModel!==''){ops_description_feedback_schema($pdo);$checkDescription=$pdo->prepare("SELECT id FROM content_operation_description_feedback WHERE user_id=:uid AND topic_id=:topic AND model_name=:model AND feedback_type='positive' AND original_text=:text LIMIT 1");$checkDescription->execute(['uid'=>$uid,'topic'=>$topicId,'model'=>$descriptionModel,'text'=>$description]);if(!$checkDescription->fetchColumn()){$positiveDescription=$pdo->prepare("INSERT INTO content_operation_description_feedback(user_id,operation_id,topic_id,model_name,feedback_type,score,original_text) VALUES(:uid,:oid,:topic,:model,'positive',1,:text)");$positiveDescription->execute(['uid'=>$uid,'oid'=>$operationId,'topic'=>$topicId,'model'=>$descriptionModel,'text'=>$description]);}}
  ops_json(200,['success'=>true]);
 }
 if ($action==='set_prompt_approval') {
  $topicId=filter_var($_POST['topic_id']??null,FILTER_VALIDATE_INT);$slot=(string)($_POST['slot']??'');$approved=(string)($_POST['approved']??'0')==='1'?1:0;
  if(!$topicId||!in_array($slot,['social','article'],true))ops_json(422,['success'=>false,'message'=>'درخواست تأیید معتبر نیست.']);
  $column=$slot==='social'?'social_prompt_approved':'article_prompt_approved';
  $q=$pdo->prepare("UPDATE content_operation_topics SET `$column`=:approved WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status<>'sent'");
  $q->execute(['approved'=>$approved,'id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);
  if(!$q->rowCount()){$check=$pdo->prepare("SELECT `$column` FROM content_operation_topics WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status<>'sent'");$check->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);if($check->fetchColumn()===false)ops_json(409,['success'=>false,'message'=>'موضوع پیدا نشد یا قبلاً ارسال شده است.']);}
  ops_json(200,['success'=>true,'approved'=>$approved,'message'=>$approved?'پرامپت تأیید شد.':'تأیید پرامپت برداشته شد.']);
 }
 if ($action==='save_social_description') {
  $topicId=filter_var($_POST['topic_id']??null,FILTER_VALIDATE_INT);$description=trim((string)($_POST['description']??''));
  if(!$topicId||mb_strlen($description,'UTF-8')>500)ops_json(422,['success'=>false,'message'=>'توضیح سوشال معتبر نیست.']);
  $oldStmt=$pdo->prepare("SELECT social_description,social_description_model FROM content_operation_topics WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status='final' LIMIT 1");$oldStmt->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);$oldRow=$oldStmt->fetch(PDO::FETCH_ASSOC);if(!$oldRow)ops_json(409,['success'=>false,'message'=>'موضوع در صف نهایی پیدا نشد.']);
  $oldDescription=trim((string)($oldRow['social_description']??''));$model=(string)($oldRow['social_description_model']??'');
  $q=$pdo->prepare("UPDATE content_operation_topics SET social_description=:description,social_description_status='ready' WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status='final'");$q->execute(['description'=>$description,'id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);
  if($description!==$oldDescription&&$model!==''){ops_description_feedback_schema($pdo);$pdo->prepare("DELETE FROM content_operation_description_feedback WHERE user_id=:uid AND topic_id=:topic AND model_name=:model AND feedback_type='positive' AND original_text=:old")->execute(['uid'=>$uid,'topic'=>$topicId,'model'=>$model,'old'=>$oldDescription]);$feedback=$pdo->prepare("INSERT INTO content_operation_description_feedback(user_id,operation_id,topic_id,model_name,feedback_type,score,original_text,edited_text) VALUES(:uid,:oid,:topic,:model,'edit',0,:old,:edited)");$feedback->execute(['uid'=>$uid,'oid'=>$operationId,'topic'=>$topicId,'model'=>$model,'old'=>$oldDescription,'edited'=>$description]);}
  ops_json(200,['success'=>true,'message'=>'توضیح سوشال ذخیره شد.']);
 }
 if ($action==='regenerate_social_description') {
  $topicId=filter_var($_POST['topic_id']??null,FILTER_VALIDATE_INT);if(!$topicId)ops_json(422,['success'=>false,'message'=>'شناسه موضوع معتبر نیست.']);
  $q=$pdo->prepare("SELECT social_description,social_description_model FROM content_operation_topics WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status='final' LIMIT 1");$q->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)ops_json(409,['success'=>false,'message'=>'موضوع در صف نهایی پیدا نشد.']);
  $previousModel=(string)($row['social_description_model']??'');$previousText=trim((string)($row['social_description']??''));
  if($previousModel!==''&&$previousText!==''){ops_description_feedback_schema($pdo);$feedback=$pdo->prepare("INSERT INTO content_operation_description_feedback(user_id,operation_id,topic_id,model_name,feedback_type,score,original_text) VALUES(:uid,:oid,:topic,:model,'negative',-1,:old)");$feedback->execute(['uid'=>$uid,'oid'=>$operationId,'topic'=>$topicId,'model'=>$previousModel,'old'=>$previousText]);}
  $pdo->prepare("UPDATE content_operation_topics SET social_description_status='generating' WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status='final'")->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);
  try{$generated=ops_generate_social_description($pdo,(int)$uid,(int)$operationId,(int)$topicId,$previousModel);ops_json(200,['success'=>true,'message'=>'توضیح جدید تولید شد.','social_description'=>$generated['description'],'model'=>$generated['model']]);}
  catch(Throwable $e){$pdo->prepare("UPDATE content_operation_topics SET social_description_status='failed' WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status='final'")->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);error_log('[Social description regeneration] '.$e->getMessage());ops_json(502,['success'=>false,'message'=>'تولید توضیح جدید ناموفق بود؛ صف نهایی بدون تغییر باقی ماند.']);}
 }
 if ($action==='rename_social_title') {
  $topicId=filter_var($_POST['topic_id']??null,FILTER_VALIDATE_INT);
  $title=trim((string)($_POST['title']??''));
  if(!$topicId||$title===''||mb_strlen($title,'UTF-8')>500)ops_json(422,['success'=>false,'message'=>'تیتر سوشال معتبر نیست.']);
  $q=$pdo->prepare("UPDATE content_operation_topics SET social_title=:title WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status<>'sent'");
  $q->execute(['title'=>$title,'id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);
  if(!$q->rowCount())ops_json(409,['success'=>false,'message'=>'موضوع پیدا نشد یا قبلاً ارسال شده است.']);
  ops_json(200,['success'=>true,'message'=>'تیتر سوشال تغییر کرد.']);
 }
 if ($action==='rename_topic') {
  $topicId=filter_var($_POST['topic_id']??null,FILTER_VALIDATE_INT);
  $title=trim((string)($_POST['title']??''));
  if(!$topicId||$title===''||mb_strlen($title,'UTF-8')>500)ops_json(422,['success'=>false,'message'=>'عنوان معتبر نیست.']);
  $q=$pdo->prepare("UPDATE content_operation_topics SET title=:title WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status<>'sent'");
  $q->execute(['title'=>$title,'id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);
  if(!$q->rowCount())ops_json(409,['success'=>false,'message'=>'موضوع پیدا نشد یا قبلاً ارسال شده است.']);
  ops_json(200,['success'=>true,'message'=>'عنوان تغییر کرد.']);
 }
 if ($action==='delete_topic') {
  $topicId=filter_var($_POST['topic_id']??null,FILTER_VALIDATE_INT);
  if(!$topicId)ops_json(422,['success'=>false,'message'=>'شناسه موضوع معتبر نیست.']);
  $q=$pdo->prepare("SELECT article_image_path,social_image_path,title,position_no FROM content_operation_topics WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status<>'sent'");
  $q->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);$topicRow=$q->fetch(PDO::FETCH_ASSOC);
  if(!$topicRow)ops_json(409,['success'=>false,'message'=>'موضوع پیدا نشد یا قبلاً ارسال شده است.']);
  $reasons=json_decode((string)($_POST['reasons']??'[]'),true);if(!is_array($reasons))$reasons=[];
  $allowed=['موضوع یا ایده نامناسب / تکراری','تیتر سوشال','پرامپت سوشال','تصویر سوشال','تیتر وردپرس','پرامپت وردپرس','تصویر وردپرس','اطلاعات یا مشخصات اشتباه','سایر موارد'];
  $reasons=array_values(array_unique(array_filter($reasons,static fn($v)=>is_string($v)&&in_array($v,$allowed,true))));
  $feedback=$pdo->prepare("INSERT INTO content_operation_topic_feedback(user_id,operation_id,topic_id,topic_title,position_no,reasons) VALUES(:uid,:oid,:tid,:title,:position,:reasons)");
  $feedback->execute(['uid'=>$uid,'oid'=>$operationId,'tid'=>$topicId,'title'=>(string)$topicRow['title'],'position'=>(int)$topicRow['position_no'],'reasons'=>json_encode($reasons,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
  $images=$topicRow;
  $q=$pdo->prepare("DELETE FROM content_operation_topics WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status<>'sent'");$q->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);
  $root=dirname(__DIR__,2);$imageDirectory=ops_operation_image_directory($root,(int)$uid,(int)$operationId,false);$prefix='user_uploads/user_'.(int)$uid.'/operations/'.$operationId.'/';
  if($imageDirectory){foreach(['article_image_path','social_image_path'] as $field){$path=(string)($images[$field]??'');if($path!==''&&strpos($path,$prefix)===0&&basename(substr($path,strlen($prefix)))===substr($path,strlen($prefix))){$filename=substr($path,strlen($prefix));$realFile=ops_safe_image_path($imageDirectory['directory'],$filename,$imageDirectory['user_root']);if($realFile!==null&&!@unlink($realFile))error_log('[Content operations image cleanup] Could not remove '.$realFile);}}}
  ops_json(200,['success'=>true,'message'=>'موضوع حذف شد.']);
 }
 if ($action==='upload_image') {
  $topicId=filter_var($_POST['topic_id']??null,FILTER_VALIDATE_INT);
  $slot=(string)($_POST['slot']??'');
  if(!$topicId||!in_array($slot,['article','social'],true)||empty($_FILES['image']['tmp_name']))ops_json(422,['success'=>false,'message'=>'فایل یا جایگاه تصویر معتبر نیست.']);
  $column=$slot==='article'?'article_image_path':'social_image_path';
  $q=$pdo->prepare("SELECT id,queue_status,$column AS old_image_path FROM content_operation_topics WHERE id=:id AND user_id=:uid AND operation_id=:oid");
  $q->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);
  $topic=$q->fetch(PDO::FETCH_ASSOC);
  if(!$topic)ops_json(404,['success'=>false,'message'=>'عنوان پیدا نشد.']);
  if(($topic['queue_status']??'action')==='sent')ops_json(409,['success'=>false,'message'=>'محتوای ارسال‌شده قابل ویرایش نیست.']);
  $file=$_FILES['image'];
  if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||($file['size']??0)<1||($file['size']??0)>15*1024*1024||!is_uploaded_file((string)$file['tmp_name']))ops_json(422,['success'=>false,'message'=>'تصویر نامعتبر است؛ سقف حجم ۱۵ مگابایت است.']);
  $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
  $ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??'';
  $imageInfo=@getimagesize((string)$file['tmp_name']);
  if($ext===''||!is_array($imageInfo)||($imageInfo['mime']??'')!==$mime||(int)($imageInfo[0]??0)<1||(int)($imageInfo[1]??0)<1||(int)$imageInfo[0]>12000||(int)$imageInfo[1]>12000||((int)$imageInfo[0]*(int)$imageInfo[1])>24000000)ops_json(422,['success'=>false,'message'=>'فقط تصویر معتبر JPG، PNG یا WebP با ابعاد حداکثر ۲۴ مگاپیکسل مجاز است.']);
  $imageDirectory=ops_operation_image_directory(dirname(__DIR__,2),(int)$uid,(int)$operationId,true);
  if(!$imageDirectory)ops_json(500,['success'=>false,'message'=>'مسیر امن ذخیره تصویر در دسترس نیست.']);
  $dir=$imageDirectory['directory'];$userRoot=$imageDirectory['user_root'];
  if(!ops_protect_private_image_directory($dir))ops_json(500,['success'=>false,'message'=>'محافظت از پوشه خصوصی تصاویر ناموفق بود.']);
  $name=$topicId.'_'.$slot.'_'.bin2hex(random_bytes(6)).'.'.$ext;
  $dest=$dir.'/'.$name;
  if(!move_uploaded_file($file['tmp_name'],$dest))ops_json(500,['success'=>false,'message'=>'ذخیره تصویر ناموفق بود.']);
  if(ops_safe_image_path($dir,$name,$userRoot)===null){if(is_file($dest))@unlink($dest);ops_json(500,['success'=>false,'message'=>'مسیر ذخیره تصویر معتبر نیست.']);}
  $relative='user_uploads/user_'.(int)$uid.'/operations/'.$operationId.'/'.$name;
  $q=$pdo->prepare("UPDATE content_operation_topics SET $column=:path,queue_status=CASE WHEN (CASE WHEN :slot_a='article' THEN :path_a ELSE article_image_path END)<>'' AND (CASE WHEN :slot_s='social' THEN :path_s ELSE social_image_path END)<>'' THEN 'final' ELSE 'action' END WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status<>'sent'");
  $pdo->beginTransaction();
  try {
   $q->execute(['path'=>$relative,'slot_a'=>$slot,'path_a'=>$relative,'slot_s'=>$slot,'path_s'=>$relative,'id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);
   if($q->rowCount()!==1)throw new RuntimeException('ثبت مسیر تصویر در پایگاه داده انجام نشد.');
   $statusQuery=$pdo->prepare('SELECT queue_status FROM content_operation_topics WHERE id=:id AND user_id=:uid AND operation_id=:oid');
   $statusQuery->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);
   $queueStatus=$statusQuery->fetchColumn();
   if(!is_string($queueStatus)||$queueStatus==='')throw new RuntimeException('وضعیت صف پس از ذخیره تصویر تأیید نشد.');
   $pdo->commit();
  } catch(Throwable $saveError) {
   if($pdo->inTransaction())$pdo->rollBack();
   $safeRollbackPath=ops_safe_image_path($dir,$name,$userRoot);if($safeRollbackPath!==null&&!@unlink($safeRollbackPath))error_log('[Content operations image rollback] Could not remove '.$safeRollbackPath);
   throw $saveError;
  }
  $oldPath=(string)($topic['old_image_path']??'');
  $expectedPrefix='user_uploads/user_'.(int)$uid.'/operations/'.$operationId.'/';
  if($oldPath!==''&&strpos($oldPath,$expectedPrefix)===0&&basename(substr($oldPath,strlen($expectedPrefix)))===substr($oldPath,strlen($expectedPrefix))){
   $oldName=substr($oldPath,strlen($expectedPrefix));$realOld=ops_safe_image_path($dir,$oldName,$userRoot);
   if($realOld!==null&&$realOld!==realpath($dest)&&!@unlink($realOld))error_log('[Content operations old image cleanup] Could not remove '.$realOld);
  }
     $socialDescription='';$socialDescriptionModel='';
   if($queueStatus==='final'){
    $claim=$pdo->prepare("UPDATE content_operation_topics SET social_description_status='generating' WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status='final' AND (social_description IS NULL OR TRIM(social_description)='') AND social_description_status IN ('pending','failed')");$claim->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);
    if($claim->rowCount()===1){try{$generated=ops_generate_social_description($pdo,(int)$uid,(int)$operationId,(int)$topicId);$socialDescription=$generated['description'];$socialDescriptionModel=$generated['model'];}catch(Throwable $descriptionError){$failedDescription=$pdo->prepare("UPDATE content_operation_topics SET social_description_status='failed' WHERE id=:id AND user_id=:uid AND operation_id=:oid AND queue_status='final' AND (social_description IS NULL OR TRIM(social_description)='')");$failedDescription->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);error_log('[Social description generation] '.$descriptionError->getMessage());}}
    else{$existingDescription=$pdo->prepare('SELECT social_description,social_description_model FROM content_operation_topics WHERE id=:id AND user_id=:uid AND operation_id=:oid');$existingDescription->execute(['id'=>$topicId,'uid'=>$uid,'oid'=>$operationId]);$existing=$existingDescription->fetch(PDO::FETCH_ASSOC)?:[];$socialDescription=(string)($existing['social_description']??'');$socialDescriptionModel=(string)($existing['social_description_model']??'');}
   }
   ops_json(200,['success'=>true,'message'=>'تصویر ذخیره شد.','path'=>$relative,'queue_status'=>$queueStatus,'social_description'=>$socialDescription,'social_description_model'=>$socialDescriptionModel]);
 }
 ops_json(400,['success'=>false,'message'=>'عملیات نامعتبر است.']);
} catch(Throwable $e){$errorId=bin2hex(random_bytes(4));$actionLabel=preg_replace('/[^a-zA-Z0-9_-]/','',substr($opsAction,0,40))??'';error_log('[Content operations]['.$errorId.'][action='.$actionLabel.'] '.get_class($e).': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine().' trace='.$e->getTraceAsString());ops_json(500,['success'=>false,'error_id'=>$errorId,'message'=>'عملیات ناموفق بود. لطفاً دوباره تلاش کنید؛ در صورت تکرار، کد پیگیری را به پشتیبانی بدهید: '.$errorId]);}
