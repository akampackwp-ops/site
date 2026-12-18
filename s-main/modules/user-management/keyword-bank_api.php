<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/bootstrap.php';
require_once dirname(__DIR__,2).'/app/helpers.php';
require_once dirname(__DIR__,2).'/app/security.php';
require_once dirname(__DIR__,2).'/app/auth.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function keyword_bank_json(int $status,array $data):void{http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
try{
 if(!$pdo instanceof PDO)keyword_bank_json(500,['success'=>false,'message'=>'دیتابیس در دسترس نیست.']);
 auth_ensure_schema($pdo);$admin=auth_current_user($pdo);
 if(!$admin)keyword_bank_json(401,['success'=>false,'message'=>'لطفاً دوباره وارد شوید.']);
 if(($admin['role']??'')!=='admin')keyword_bank_json(403,['success'=>false,'message'=>'دسترسی مجاز نیست.']);
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');keyword_bank_json(405,['success'=>false,'message'=>'فقط درخواست POST مجاز است.']);}
 $csrfToken = $_POST['csrf_token'] ?? null;
 if(!is_string($csrfToken)||!csrf_is_valid($csrfToken))keyword_bank_json(403,['success'=>false,'message'=>'نشست منقضی شده است؛ صفحه را تازه‌سازی کنید.']);
 $userIdInput=$_GET['user_id']??null;
 $userId=(is_string($userIdInput)||is_int($userIdInput))?filter_var($userIdInput,FILTER_VALIDATE_INT):false;
 if(!$userId||$userId<1)keyword_bank_json(422,['success'=>false,'message'=>'شناسه کاربر معتبر نیست.']);
 $user=$pdo->prepare("SELECT id FROM users WHERE id=:id AND role='user' LIMIT 1");$user->execute(['id'=>$userId]);
 if(!$user->fetchColumn())keyword_bank_json(404,['success'=>false,'message'=>'کاربر پیدا نشد.']);
$pdo->exec("CREATE TABLE IF NOT EXISTS content_operations (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,status VARCHAR(24) NOT NULL DEFAULT 'active',topic_count SMALLINT UNSIGNED NOT NULL DEFAULT 3,keyword_tags_activated TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_content_operations_user(user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$operationColumns=$pdo->query('SHOW COLUMNS FROM content_operations')->fetchAll(PDO::FETCH_COLUMN);if(!in_array('keyword_tags_activated',$operationColumns,true))$pdo->exec('ALTER TABLE content_operations ADD COLUMN keyword_tags_activated TINYINT(1) NOT NULL DEFAULT 0 AFTER topic_count');
 $pdo->exec("CREATE TABLE IF NOT EXISTS user_keyword_bank (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,keyword VARCHAR(500) NOT NULL,keyword_normalized VARCHAR(500) NOT NULL,source VARCHAR(20) NOT NULL DEFAULT 'user',review_started_at DATETIME NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_user_keyword_normalized(user_id,keyword_normalized),KEY idx_user_keyword_bank_user(user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $bankColumns=$pdo->query("SHOW COLUMNS FROM user_keyword_bank")->fetchAll(PDO::FETCH_COLUMN);
 if(!in_array('source',$bankColumns,true))$pdo->exec("ALTER TABLE user_keyword_bank ADD COLUMN source VARCHAR(20) NOT NULL DEFAULT 'user' AFTER keyword_normalized");
 if(!in_array('review_started_at',$bankColumns,true))$pdo->exec("ALTER TABLE user_keyword_bank ADD COLUMN review_started_at DATETIME NULL AFTER source");
 $normalize=static function(string $value):string{$value=html_entity_decode(trim($value),ENT_QUOTES|ENT_HTML5,'UTF-8');$value=mb_strtolower($value,'UTF-8');$value=str_replace(['ي','ك','ۀ','ة',"‌","‍",'ـ'],['ی','ک','ه','ه','','',''],$value);$value=preg_replace('/\s+/u',' ',$value)??$value;return trim($value);};
 $actionInput=$_POST['action']??'';if(!is_string($actionInput))keyword_bank_json(422,['success'=>false,'message'=>'نوع عملیات معتبر نیست.']);$action=$actionInput;
 if($action==='status'){
  $statusCheck=$pdo->prepare("SELECT status FROM content_operations WHERE user_id=:uid LIMIT 1");$statusCheck->execute(['uid'=>$userId]);$operationStatus=(string)($statusCheck->fetchColumn()?:'inactive');
  $statusRow=$statusCheck->fetch(PDO::FETCH_ASSOC);$statusCheck=$pdo->prepare('SELECT status,COALESCE(keyword_tags_activated,0) AS keyword_tags_activated FROM content_operations WHERE user_id=:uid LIMIT 1');$statusCheck->execute(['uid'=>$userId]);$statusRow=$statusCheck->fetch(PDO::FETCH_ASSOC)?:[];keyword_bank_json(200,['success'=>true,'active'=>($statusRow['status']??'')==='active','tags_activated'=>(int)($statusRow['keyword_tags_activated']??0)===1]);
 }
 if($action==='add'){
  $rawKeywords=$_POST['keywords']??'';if(!is_string($rawKeywords))keyword_bank_json(422,['success'=>false,'message'=>'فهرست کلمات معتبر نیست.']);$parts=preg_split('/[,،;؛\\r\\n]+/u',$rawKeywords,-1,PREG_SPLIT_NO_EMPTY)?:[];if(count($parts)>100)keyword_bank_json(422,['success'=>false,'message'=>'در هر درخواست حداکثر ۱۰۰ کلمه قابل افزودن است.']);
  $source=is_string($_POST['source']??null)?$_POST['source']:'manual';if(!in_array($source,['manual','ai'],true))$source='manual';$insert=$pdo->prepare('INSERT IGNORE INTO user_keyword_bank(user_id,keyword,keyword_normalized,source) VALUES(:uid,:keyword,:normalized,:source)');$added=[];$duplicates=0;
  foreach($parts as $word){$word=trim($word);$norm=$normalize($word);if($word===''||$norm===''||mb_strlen($word,'UTF-8')>500)continue;$insert->execute(['uid'=>$userId,'keyword'=>$word,'normalized'=>$norm,'source'=>$source]);if($insert->rowCount()===1)$added[]=['id'=>(int)$pdo->lastInsertId(),'keyword'=>$word];else $duplicates++;}
  keyword_bank_json(200,['success'=>true,'added'=>$added,'duplicates'=>$duplicates,'message'=>count($added).' کلمه جدید اضافه شد؛ '.$duplicates.' مورد تکراری نادیده گرفته شد.']);
 }
 if($action==='activate_tags'){
  $activeCheck=$pdo->prepare("SELECT id FROM content_operations WHERE user_id=:uid AND status='active' LIMIT 1");$activeCheck->execute(['uid'=>$userId]);if(!$activeCheck->fetchColumn())keyword_bank_json(403,['success'=>false,'message'=>'عملیات این کاربر غیرفعال است؛ فعال‌سازی تگ‌ها امکان‌پذیر نیست.']);
  $count=$pdo->prepare('SELECT COUNT(*) FROM user_keyword_bank WHERE user_id=:uid');$count->execute(['uid'=>$userId]);if((int)$count->fetchColumn()<1)keyword_bank_json(422,['success'=>false,'message'=>'بانک کلمات کلیدی خالی است.']);
  $pdo->exec("CREATE TABLE IF NOT EXISTS content_operations (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,status VARCHAR(24) NOT NULL DEFAULT 'active',topic_count SMALLINT UNSIGNED NOT NULL DEFAULT 3,keyword_tags_activated TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_content_operations_user(user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  $columns=$pdo->query('SHOW COLUMNS FROM content_operations')->fetchAll(PDO::FETCH_COLUMN);if(!in_array('keyword_tags_activated',$columns,true))$pdo->exec('ALTER TABLE content_operations ADD COLUMN keyword_tags_activated TINYINT(1) NOT NULL DEFAULT 0 AFTER topic_count');
  $operation=$pdo->prepare("UPDATE content_operations SET keyword_tags_activated=1,topic_count=3,updated_at=NOW() WHERE user_id=:uid AND status='active'");$operation->execute(['uid'=>$userId]);if($operation->rowCount()===0){$check=$pdo->prepare("SELECT id FROM content_operations WHERE user_id=:uid AND status='active'");$check->execute(['uid'=>$userId]);if(!$check->fetchColumn())keyword_bank_json(409,['success'=>false,'message'=>'عملیات این کاربر فعال نیست.']);}
  keyword_bank_json(200,['success'=>true,'message'=>'تگ‌ها فعال شدند.']);
 }
 if($action==='delete'){
  $tagIdInput=$_POST['tag_id']??null;$tagId=(is_string($tagIdInput)||is_int($tagIdInput))?filter_var($tagIdInput,FILTER_VALIDATE_INT):false;if(!$tagId||$tagId<1)keyword_bank_json(422,['success'=>false,'message'=>'شناسه کلمه معتبر نیست.']);
  $delete=$pdo->prepare('DELETE FROM user_keyword_bank WHERE id=:id AND user_id=:uid');$delete->execute(['id'=>$tagId,'uid'=>$userId]);keyword_bank_json(200,['success'=>true,'deleted'=>$delete->rowCount()===1]);
 }
 keyword_bank_json(400,['success'=>false,'message'=>'درخواست نامعتبر است.']);
}catch(Throwable $e){error_log('[Keyword bank API] '.$e->getMessage());keyword_bank_json(500,['success'=>false,'message'=>'خطا در اجرای عملیات.']);}
