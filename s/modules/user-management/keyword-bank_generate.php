<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/bootstrap.php';
require_once dirname(__DIR__,2).'/app/helpers.php';
require_once dirname(__DIR__,2).'/app/security.php';
require_once dirname(__DIR__,2).'/app/auth.php';
require_once dirname(__DIR__,2).'/app/tenant_settings.php';
require_once dirname(__DIR__,2).'/app/secret_store.php';
require_once dirname(__DIR__).'/knowledge_base/services/KnowledgeDocumentReader.php';
require_once dirname(__DIR__).'/dashboard/services/AIProviderFactory.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function keyword_ai_json(int $status,array $data):never{http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
function keyword_ai_safe_file(string $dir,string $name,string $expectedRoot):?string{
 if($name===''||basename($name)!==$name||is_link($expectedRoot)||is_link($dir)||is_link($dir.DIRECTORY_SEPARATOR.$name))return null;
 $rootLimit=realpath($expectedRoot);$root=realpath($dir);$file=realpath($dir.DIRECTORY_SEPARATOR.$name);
 return $rootLimit&&$root&&$file&&strpos($root,$rootLimit.DIRECTORY_SEPARATOR)===0&&strpos($file,$root.DIRECTORY_SEPARATOR)===0&&is_file($file)?$file:null;
}
function keyword_ai_manifest(string $path):array{
 if(is_link($path))return [];$before=@lstat($path);if(!is_array($before)||(($before['mode']&0170000)!==0100000)||$before['size']<1||$before['size']>5*1024*1024)return [];
 $handle=@fopen($path,'rb');if($handle===false)return [];$opened=@fstat($handle);
 if(!is_array($opened)||(($opened['mode']&0170000)!==0100000)||$opened['dev']!==$before['dev']||$opened['ino']!==$before['ino']||$opened['size']!==$before['size']){fclose($handle);return [];}
 $raw=stream_get_contents($handle,5*1024*1024+1);$after=@fstat($handle);fclose($handle);
 if(!is_string($raw)||strlen($raw)>5*1024*1024||!is_array($after)||$after['dev']!==$opened['dev']||$after['ino']!==$opened['ino']||$after['size']!==$opened['size']||strlen($raw)!==$opened['size'])return [];
 $data=json_decode($raw,true);return is_array($data)?$data:[];
}
function keyword_ai_image_data(string $file):array{
 $before=@lstat($file);if(!is_array($before)||(($before['mode']&0170000)!==0100000)||$before['size']<1||$before['size']>5*1024*1024)return [];
 $handle=@fopen($file,'rb');if($handle===false)return [];$opened=@fstat($handle);
 if(!is_array($opened)||(($opened['mode']&0170000)!==0100000)||$opened['dev']!==$before['dev']||$opened['ino']!==$before['ino']||$opened['size']!==$before['size']){fclose($handle);return [];}
 $bytes=stream_get_contents($handle,5*1024*1024+1);$after=@fstat($handle);fclose($handle);
 if(!is_string($bytes)||$bytes===''||strlen($bytes)!==$before['size']||!is_array($after)||$after['dev']!==$opened['dev']||$after['ino']!==$opened['ino']||$after['size']!==$opened['size'])return [];
 $info=@getimagesizefromstring($bytes);if(!is_array($info)||empty($info[0])||empty($info[1])||$info[0]>12000||$info[1]>12000||$info[0]*$info[1]>24000000)return [];
 $mime=(string)($info['mime']??'');if(!in_array($mime,['image/jpeg','image/png','image/webp','image/gif'],true))return [];

 if(function_exists('imagecreatefromstring')&&function_exists('imagewebp')){
  $image=@imagecreatefromstring($bytes);
  if($image!==false){
   $w=imagesx($image);$h=imagesy($image);$max=1400;
   if($w>$max||$h>$max){$scale=min($max/$w,$max/$h);$nw=max(1,(int)round($w*$scale));$nh=max(1,(int)round($h*$scale));$resized=imagecreatetruecolor($nw,$nh);imagealphablending($resized,false);imagesavealpha($resized,true);imagecopyresampled($resized,$image,0,0,0,0,$nw,$nh,$w,$h);imagedestroy($image);$image=$resized;}
   ob_start();$ok=@imagewebp($image,null,82);$optimized=ob_get_clean();imagedestroy($image);
   if($ok&&is_string($optimized)&&$optimized!==''){$bytes=$optimized;$mime='image/webp';}
  }
 }
 return ['mime_type'=>$mime,'data'=>base64_encode($bytes),'bytes'=>strlen($bytes)];
}

try{
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')keyword_ai_json(405,['success'=>false,'message'=>'درخواست نامعتبر است.']);
 if(!$pdo instanceof PDO)keyword_ai_json(500,['success'=>false,'message'=>'دیتابیس در دسترس نیست.']);
 auth_ensure_schema($pdo);$actor=auth_current_user($pdo);
 if(!$actor)keyword_ai_json(401,['success'=>false,'message'=>'لطفاً دوباره وارد شوید.']);
 $csrfToken=$_POST['csrf_token']??null;
 if(!is_string($csrfToken)||!csrf_is_valid($csrfToken))keyword_ai_json(403,['success'=>false,'message'=>'نشست منقضی شده است؛ صفحه را تازه‌سازی کنید.']);
 $userIdInput=$_POST['user_id']??null;
 $userId=is_string($userIdInput)||is_int($userIdInput)?filter_var($userIdInput,FILTER_VALIDATE_INT):false;
 if(!$userId||$userId<1)keyword_ai_json(422,['success'=>false,'message'=>'شناسه کاربر معتبر نیست.']);
 if(($actor['role']??'')!=='admin' && (int)$actor['id']!==(int)$userId)keyword_ai_json(403,['success'=>false,'message'=>'دسترسی مجاز نیست.']);
 $user=$pdo->prepare("SELECT id,name FROM users WHERE id=:id AND role='user' LIMIT 1");$user->execute(['id'=>$userId]);$userRow=$user->fetch(PDO::FETCH_ASSOC);if(!$userRow)keyword_ai_json(404,['success'=>false,'message'=>'کاربر پیدا نشد.']);
$pdo->exec("CREATE TABLE IF NOT EXISTS content_operations (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,status VARCHAR(24) NOT NULL DEFAULT 'active',topic_count SMALLINT UNSIGNED NOT NULL DEFAULT 3,keyword_tags_activated TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_content_operations_user(user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$operationColumns=$pdo->query('SHOW COLUMNS FROM content_operations')->fetchAll(PDO::FETCH_COLUMN);if(!in_array('keyword_tags_activated',$operationColumns,true))$pdo->exec('ALTER TABLE content_operations ADD COLUMN keyword_tags_activated TINYINT(1) NOT NULL DEFAULT 0 AFTER topic_count');
 $siteUrl=rtrim(trim(tenant_setting_get($pdo,(int)$userId,'wp_site_url')),'/');$siteKey=tenant_site_key($pdo,(int)$userId,$siteUrl);
 $settingsStmt=$pdo->prepare('SELECT site_topic,site_description,keywords,language,profile_details FROM wp_publishing_settings WHERE user_id=:uid AND site_key=:site LIMIT 1');$settingsStmt->execute(['uid'=>$userId,'site'=>$siteKey]);$settings=$settingsStmt->fetch(PDO::FETCH_ASSOC)?:[];
 $profile=json_decode((string)($settings['profile_details']??'{}'),true);if(!is_array($profile))$profile=[];
 $context=['نام کاربر'=>$userRow['name']??'','نام برند'=>$profile['brand_name']??'','موضوع سایت'=>$settings['site_topic']??'','توضیحات کسب‌وکار'=>$settings['site_description']??'','زبان محتوا'=>$settings['language']??'fa','کلمات کلیدی فعلی'=>$settings['keywords']??''];
 foreach($profile as $key=>$value){if($value===null||$value==='')continue;$context[(string)$key]=is_array($value)?$value:(string)$value;}
 $userRoot=dirname(__DIR__,2).'/user_uploads/user_'.(int)$userId;
 $parts=[];$imageCount=0;$totalImageBytes=0;$totalSourceImageBytes=0;
 foreach(['products'=>'تصاویر محصولات','company'=>'تصاویر شرکت'] as $collection=>$label){
  $dir=$userRoot.'/sites/'.$siteKey.($collection==='company'?'/company_images':'/knowledge_images');
  $legacyManifest=$dir.'/manifest.json';$manifestPath=app_user_json_path((int)$userId,'uploads/sites/'.$siteKey.'/'.($collection==='company'?'company_images':'knowledge_images').'/manifest.json');if(is_file($legacyManifest))$manifestPath=app_json_path_from_legacy($legacyManifest,(int)$userId);foreach(keyword_ai_manifest($manifestPath) as $item){
   if(!is_array($item))continue;$stored=(string)($item['stored_name']??'');$file=keyword_ai_safe_file($dir,$stored,$userRoot);if(!$file)continue;
   if($imageCount>=100)break;$sourceImageSize=@filesize($file);if(!is_int($sourceImageSize)||$sourceImageSize<1||$sourceImageSize>5*1024*1024)continue;if($totalSourceImageBytes+$sourceImageSize>50*1024*1024)throw new RuntimeException('حجم مجموع فایل‌های تصویری برای تحلیل بیش از ۵۰ مگابایت است.');
  $totalSourceImageBytes+=$sourceImageSize;$imageData=keyword_ai_image_data($file);if(!$imageData)continue;
   $totalImageBytes+=$imageData['bytes'];if($totalImageBytes>15000000)throw new RuntimeException('حجم تصاویر فشرده‌شده برای تحلیل از سقف ۱۵ مگابایت بیشتر است.');
   $parts[]=['image_url'=>['url'=>'data:'.$imageData['mime_type'].';base64,'.$imageData['data'],'detail'=>'high']];
   $caption=trim((string)($item['title']??'').' '.(string)($item['description']??''));if($caption!=='')$parts[]=['text'=>$label.': '.$caption];
   $imageCount++;
  }
 }
 $docsDir=$userRoot.'/knowledge_documents/'.$siteKey;$docChars=0;$docCount=0;$totalDocumentSourceBytes=0;
 $legacyDocsManifest=$docsDir.'/manifest.json';$docsManifest=app_user_json_path((int)$userId,'uploads/knowledge_documents/'.$siteKey.'/manifest.json');if(is_file($legacyDocsManifest))$docsManifest=app_json_path_from_legacy($legacyDocsManifest,(int)$userId);foreach(keyword_ai_manifest($docsManifest) as $doc){
  if(!is_array($doc))continue;if($docCount>=100)break;$file=keyword_ai_safe_file($docsDir,(string)($doc['stored_name']??''),$userRoot);if(!$file)continue;$docSize=@filesize($file);if(!is_int($docSize)||$docSize<1||$docSize>10*1024*1024)continue;if($totalDocumentSourceBytes+$docSize>50*1024*1024)break;$totalDocumentSourceBytes+=$docSize;
  try{$txt=KnowledgeDocumentReader::extract($file,(string)($doc['file_type']??''));}catch(Throwable $e){continue;}
  if($txt==='')continue;$remaining=200000-$docChars;if($remaining<=0)break;$txt=mb_substr($txt,0,$remaining,'UTF-8');$docChars+=mb_strlen($txt,'UTF-8');$docCount++;
  $parts[]=['text'=>"محتوای سند مرجع ".(string)($doc['file_name']??'').":\n".$txt];
 }
 if($imageCount===0&&$docCount===0&&trim((string)($settings['site_topic']??''))===''&&trim((string)($settings['site_description']??''))===''&&trim((string)($profile['brand_name']??''))==='')keyword_ai_json(422,['success'=>false,'message'=>'اطلاعات و تصویر کافی برای شناخت کسب‌وکار ثبت نشده است.']);
 $existingStmt=$pdo->prepare('SELECT keyword FROM user_keyword_bank WHERE user_id=:uid');$existingStmt->execute(['uid'=>$userId]);$existing=$existingStmt->fetchAll(PDO::FETCH_COLUMN);
 $prompt="تو متخصص تحقیق کلمات کلیدی و ساخت بانک تگ‌های سئو هستی. از مجموع اطلاعات کسب‌وکار کاربر، شامل معرفی شرکت، توضیحات، مشخصات و اطلاعات محصولات، تصاویر شرکت و محصولات و اسناد پیوست‌شده، تگ‌ها و عبارت‌های کلیدی واقعی و قابل جست‌وجو استخراج کن. همه منابع را با هم تحلیل کن؛ تصاویر را برای تشخیص نوع محصول، جنس، شکل، اجزا، ویژگی‌های ظاهری و کاربردهای قابل مشاهده نیز بررسی کن و آن‌ها را صرفاً مرجع تزئینی در نظر نگیر.\nاطلاعات متنی کسب‌وکار:\n".json_encode($context,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\nکلمات موجود در بانک؛ هیچ‌کدام را تکرار نکن:\n".implode('، ',$existing)."\nدر هر بار دقیقاً ۵ تگ یا عبارت کلیدی پیشنهاد بده؛ فقط اگر کمتر از ۵ عبارت واقعاً مرتبط و باکیفیت وجود دارد، کمتر تولید کن و برای تکمیل تعداد عبارت نساز. خروجی باید تگ و کلمه کلیدی باشد، نه عنوان مقاله. عبارت‌ها متعادل و مشخص باشند: نه تک‌واژه‌های بیش از حد کوتاه و کلی مثل «بانکه»، نه جمله‌های طولانی و تیترمانند. معمولاً ۲ تا ۵ واژه و در صورت نیاز حداکثر حدود ۶ واژه باشند.\nترکیبی از عبارت‌های محصول‌محور، جنس و ویژگی‌محور، کاربردی، تجاری و خرید (مانند خرید، قیمت و عمده‌فروشی فقط در صورت ارتباط واقعی)، و نیازهای مشخص مشتری تولید کن. نمونه قالب مناسب: «بانکه شیشه‌ای درب‌دار»، «خرید بانکه شیشه‌ای»، «بانکه نگهداری حبوبات»، «ظروف شیشه‌ای نگهداری مواد غذایی». این نمونه‌ها صرفاً الگو هستند و فقط در صورت تناسب با کسب‌وکار استفاده شوند.\nاز تیتر مقاله و عبارت‌های تیترمحور مانند «راهنمای انتخاب بهترین...»، «چگونه ...» و «نکات مهم درباره ...»، جمله کامل، متن تبلیغاتی، عبارت عمومی و تکراری پرهیز کن. ویژگی یا کاربردی را که در اطلاعات متنی یا تصاویر تأیید نشده حدس نزن. فهرست باید جنبه‌های مختلف کسب‌وکار و محصولات را پوشش دهد، نه فقط نام برند یا یک محصول را.\nاین پیشنهادها برای بررسی بعدی در Google Trends هستند؛ حجم جست‌وجو، رتبه یا روند جعل نکن و ادعا نکن که در Google Trends بررسی شده‌اند. فقط یک شیء JSON با کلید keywords و مقدار آرایه‌ای از رشته‌ها برگردان، بدون توضیح و Markdown. زبان خروجی مطابق زبان محتوای کسب‌وکار باشد.";
 $content=[['type'=>'text','text'=>$prompt]];
 foreach($parts as $part){if(isset($part['image_url']))$content[]=['type'=>'image_url','image_url'=>$part['image_url']];elseif(isset($part['text']))$content[]=['type'=>'text','text'=>$part['text']];}
 $router=AIProviderFactory::createRouter(['timeout'=>150]);
 $response=$router->generate([['role'=>'user','content'=>$content]],['response_format'=>['type'=>'json_object'],'max_completion_tokens'=>5000]);
 $raw=(string)($response['content']??'');
 $decoded=json_decode($raw,true);if(!is_array($decoded))throw new RuntimeException('پاسخ هوش مصنوعی قابل پردازش نبود.');
 $candidates=$decoded['keywords']??$decoded['terms']??$decoded;if(!is_array($candidates))throw new RuntimeException('ساختار کلمات پیشنهادی معتبر نیست.');
 $normalize=static function(string $v):string{$v=mb_strtolower(trim($v),'UTF-8');$v=str_replace(['ي','ك','ۀ','ة',"‌","‍",'ـ'],['ی','ک','ه','ه','','',''],$v);return trim(preg_replace('/\s+/u',' ',$v)??$v);};
 $pdo->exec("CREATE TABLE IF NOT EXISTS user_keyword_bank (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,keyword VARCHAR(500) NOT NULL,keyword_normalized VARCHAR(500) NOT NULL,source VARCHAR(20) NOT NULL DEFAULT 'user',review_started_at DATETIME NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_user_keyword_normalized(user_id,keyword_normalized),KEY idx_user_keyword_bank_user(user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $columns=$pdo->query("SHOW COLUMNS FROM user_keyword_bank")->fetchAll(PDO::FETCH_COLUMN);if(!in_array('source',$columns,true))$pdo->exec("ALTER TABLE user_keyword_bank ADD COLUMN source VARCHAR(20) NOT NULL DEFAULT 'user' AFTER keyword_normalized");if(!in_array('review_started_at',$columns,true))$pdo->exec("ALTER TABLE user_keyword_bank ADD COLUMN review_started_at DATETIME NULL AFTER source");
 $insert=$pdo->prepare("INSERT IGNORE INTO user_keyword_bank(user_id,keyword,keyword_normalized,source,review_started_at) VALUES(:uid,:word,:normalized,'ai',NOW())");$added=[];$seen=[];$duplicates=0;
 foreach($candidates as $candidate){if(count($added)>=5)break;if(!is_string($candidate))continue;$word=trim(preg_replace('/^[\s\-•\d.)،]+|[\s]+$/u','',$candidate)??$candidate);$norm=$normalize($word);if($word===''||$norm===''||mb_strlen($word,'UTF-8')>500)continue;if(isset($seen[$norm])){$duplicates++;continue;}$seen[$norm]=true;$insert->execute(['uid'=>$userId,'word'=>$word,'normalized'=>$norm]);if($insert->rowCount()===1)$added[]=$word;else $duplicates++;}
 if(!$added)keyword_ai_json(200,['success'=>true,'added'=>0,'duplicates'=>$duplicates,'images'=>$imageCount,'documents'=>$docCount,'message'=>'کلمه جدیدی پیدا نشد؛ پیشنهادها با بانک فعلی تکراری بودند.']);
  keyword_ai_json(200,['success'=>true,'added'=>count($added),'duplicates'=>$duplicates,'images'=>$imageCount,'documents'=>$docCount,'message'=>count($added).' کلمه جدید با بررسی '.$imageCount.' تصویر و '.$docCount.' سند به بانک اضافه شد.']);
}catch(Throwable $e){$errorId=bin2hex(random_bytes(8));error_log('[Keyword bank AI]['.$errorId.'] '.$e->getMessage());if(strpos($e->getMessage(),'AI_CONNECTION_UNAVAILABLE:')===0)keyword_ai_json(503,['success'=>false,'message'=>'در حال حاضر اتصال هوش مصنوعی برقرار نیست. هیچ کلمه‌ای ثبت نشد؛ چند دقیقه دیگر دوباره تلاش کنید.']);keyword_ai_json(500,['success'=>false,'message'=>'پردازش بانک کلمات ناموفق بود. شناسه پیگیری: '.$errorId]);}
