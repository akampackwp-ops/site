<?php
declare(strict_types=1);
ini_set('display_errors','0');
require_once dirname(__DIR__,2).'/app/bootstrap.php';
require_once dirname(__DIR__,2).'/app/helpers.php';
require_once dirname(__DIR__,2).'/app/security.php';
require_once dirname(__DIR__,2).'/app/auth.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function title_feedback_json(int $status,array $data): never {http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
try{
 if(!$pdo instanceof PDO)title_feedback_json(500,['success'=>false,'message'=>'دیتابیس در دسترس نیست.']);
 auth_ensure_schema($pdo);$me=auth_current_user($pdo);
 if(!$me||($me['role']??'')!=='admin')title_feedback_json(403,['success'=>false,'message'=>'دسترسی مدیر لازم است.']);
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');title_feedback_json(405,['success'=>false,'message'=>'فقط درخواست POST مجاز است.']);}
 $csrfToken = $_POST['csrf_token'] ?? null;
 if(!is_string($csrfToken)||!csrf_is_valid($csrfToken))title_feedback_json(403,['success'=>false,'message'=>'نشست منقضی شده است.']);
 $uidInput=$_POST['user_id']??null;$topicIdInput=$_POST['topic_id']??null;$actionInput=$_POST['action']??'';
 $uid=(is_string($uidInput)||is_int($uidInput))?filter_var($uidInput,FILTER_VALIDATE_INT):false;$topicId=(is_string($topicIdInput)||is_int($topicIdInput))?filter_var($topicIdInput,FILTER_VALIDATE_INT):false;
 if(!is_string($actionInput))title_feedback_json(422,['success'=>false,'message'=>'نوع عملیات معتبر نیست.']);$action=$actionInput;
 if(!$uid||!$topicId||$uid<1||$topicId<1)title_feedback_json(422,['success'=>false,'message'=>'شناسه نامعتبر است.']);
 $pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_model_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,topic_id BIGINT UNSIGNED NOT NULL,model_name VARCHAR(120) NOT NULL,slot VARCHAR(16) NOT NULL,feedback_type VARCHAR(16) NOT NULL,score SMALLINT NOT NULL DEFAULT 0,original_text TEXT NULL,edited_text TEXT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_model_title_feedback(user_id,topic_id,slot,feedback_type),KEY idx_model_title_feedback(user_id,model_name,slot,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $q=$pdo->prepare("SELECT id,operation_id,created_at,queue_status,article_title_model,social_title_model FROM content_operation_topics WHERE id=:id AND user_id=:uid LIMIT 1");$q->execute(['id'=>$topicId,'uid'=>$uid]);$topic=$q->fetch(PDO::FETCH_ASSOC);$model='';
 if($topic){$m=$pdo->prepare("SELECT model FROM ai_usage_logs WHERE operation_id=:oid AND user_id=:uid AND created_at<=:created ORDER BY id DESC LIMIT 1");$m->execute(['oid'=>(int)$topic['operation_id'],'uid'=>$uid,'created'=>(string)$topic['created_at']]);$model=(string)$m->fetchColumn();}
 $allowed=['gpt-5-mini','gpt-4.1-mini','gpt-5.6-luna','gpt-4o-mini','gpt-6-luna'];
 if($action==='edit'){
  $slot=is_string($_POST['slot']??null)?$_POST['slot']:'';$old=is_string($_POST['original_text']??null)?trim($_POST['original_text']):'';$edited=is_string($_POST['edited_text']??null)?trim($_POST['edited_text']):'';if($topic&&in_array($slot,['article','social'],true)){$slotModel=trim((string)($topic[$slot==='article'?'article_title_model':'social_title_model']??''));if($slotModel!=='')$model=$slotModel;}
  if(!$topic||!in_array($slot,['article','social'],true)||$old===''||$edited===''||!in_array($model,$allowed,true)||mb_strlen($old,'UTF-8')>5000||mb_strlen($edited,'UTF-8')>5000||!preg_match('//u',$old)||!preg_match('//u',$edited))title_feedback_json(422,['success'=>false,'message'=>'مدل یا متن ویرایش معتبر نیست؛ حداکثر طول هر متن ۵۰۰۰ نویسه است.']);
  $s=$pdo->prepare("INSERT INTO content_operation_model_feedback(user_id,operation_id,topic_id,model_name,slot,feedback_type,score,original_text,edited_text) VALUES(:uid,:oid,:topic,:model,:slot,'edit',0,:old,:edited) ON DUPLICATE KEY UPDATE model_name=VALUES(model_name),original_text=VALUES(original_text),edited_text=VALUES(edited_text),created_at=NOW()");
  $s->execute(['uid'=>$uid,'oid'=>(int)$topic['operation_id'],'topic'=>$topicId,'model'=>$model,'slot'=>$slot,'old'=>$old,'edited'=>$edited]);
  $pdo->prepare("DELETE FROM content_operation_model_feedback WHERE user_id=:uid AND topic_id=:topic AND slot=:slot AND feedback_type='positive'")->execute(['uid'=>$uid,'topic'=>$topicId,'slot'=>$slot]);$outputTable=$pdo->query("SHOW TABLES LIKE 'content_operation_output_feedback'")->fetchColumn();if($outputTable){$hash=hash('sha256',$old);$pdo->prepare("DELETE FROM content_operation_output_feedback WHERE user_id=:uid AND topic_id=:topic AND slot=:slot AND feedback_type='positive' AND output_hash=:hash")->execute(['uid'=>$uid,'topic'=>$topicId,'slot'=>$slot,'hash'=>$hash]);}title_feedback_json(200,['success'=>true]);
 }
 if($action==='negative'){
  $slot=is_string($_POST['slot']??null)?$_POST['slot']:'';$postedModel=is_string($_POST['model']??null)?trim($_POST['model']):'';$old=is_string($_POST['original_text']??null)?trim($_POST['original_text']):'';
  if(!$topic||!in_array($slot,['article','social'],true)||!in_array($postedModel,$allowed,true)||$old===''||mb_strlen($old,'UTF-8')>5000||!preg_match('//u',$old))title_feedback_json(422,['success'=>false,'message'=>'بازخورد منفی معتبر نیست یا متن بیش از ۵۰۰۰ نویسه است.']);
  $slotModel=trim((string)($topic[$slot==='article'?'article_title_model':'social_title_model']??''));
  if($slotModel!==''&&$slotModel!==$postedModel)title_feedback_json(409,['success'=>false,'message'=>'مدل ارسالی با مدل ثبت‌شده این عنوان مطابقت ندارد.']);
  $s=$pdo->prepare("SELECT id FROM content_operations WHERE id=:oid AND user_id=:uid AND status='active' LIMIT 1");$s->execute(['oid'=>(int)$topic['operation_id'],'uid'=>$uid]);$oid=(int)$s->fetchColumn();if(!$oid)title_feedback_json(404,['success'=>false,'message'=>'عملیات فعال این موضوع پیدا نشد.']);
  $s=$pdo->prepare("INSERT IGNORE INTO content_operation_model_feedback(user_id,operation_id,topic_id,model_name,slot,feedback_type,score,original_text) VALUES(:uid,:oid,:topic,:model,:slot,'negative',-1,:old)");$s->execute(['uid'=>$uid,'oid'=>$oid,'topic'=>$topicId,'model'=>$postedModel,'slot'=>$slot,'old'=>$old]);title_feedback_json(200,['success'=>true]);
 }
 if($action==='finalize'){
  if(!$topic||(string)$topic['queue_status']!=='final'||$model==='')title_feedback_json(409,['success'=>false,'message'=>'موضوع هنوز وارد صف نهایی نشده یا مدل آن مشخص نیست.']);
  $s=$pdo->prepare("INSERT IGNORE INTO content_operation_model_feedback(user_id,operation_id,topic_id,model_name,slot,feedback_type,score,original_text) SELECT :uid,:oid,:topic,:model,:slot,'positive',1,:title WHERE NOT EXISTS(SELECT 1 FROM content_operation_model_feedback WHERE user_id=:u2 AND topic_id=:t2 AND slot=:s2 AND feedback_type='edit')");
  foreach(['article'=>'title','social'=>'social_title'] as $slot=>$column){$t=$pdo->prepare("SELECT $column FROM content_operation_topics WHERE id=:topic AND user_id=:uid");$t->execute(['topic'=>$topicId,'uid'=>$uid]);$title=(string)$t->fetchColumn();$s->execute(['uid'=>$uid,'oid'=>(int)$topic['operation_id'],'topic'=>$topicId,'model'=>$model,'slot'=>$slot,'title'=>$title,'u2'=>$uid,'t2'=>$topicId,'s2'=>$slot]);}
  title_feedback_json(200,['success'=>true]);
 }
 title_feedback_json(400,['success'=>false,'message'=>'عملیات ناشناخته است.']);
}catch(Throwable $e){error_log('[Title model feedback] '.$e->getMessage());title_feedback_json(500,['success'=>false,'message'=>'ثبت بازخورد مدل ناموفق بود.']);}
