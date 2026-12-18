<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/bootstrap.php';
require_once dirname(__DIR__,2).'/app/security.php';
require_once dirname(__DIR__,2).'/app/auth.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function feedback_json(int $status,array $data):void{http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
try{
 if(!$pdo instanceof PDO)feedback_json(503,['success'=>false,'message'=>'اتصال دیتابیس برقرار نیست.']);
 auth_ensure_schema($pdo);$user=auth_current_user($pdo);
 if(!$user||($user['role']??'')==='admin')feedback_json(403,['success'=>false,'message'=>'دسترسی مجاز نیست.']);
 $csrfToken=$_POST['csrf_token']??null;
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!is_string($csrfToken)||!csrf_is_valid($csrfToken))feedback_json(403,['success'=>false,'message'=>'درخواست معتبر نیست.']);
 $typeInput=$_POST['type']??'suggestion';$messageInput=$_POST['message']??null;
 if(!is_string($typeInput)||!is_string($messageInput))feedback_json(422,['success'=>false,'message'=>'ساختار اطلاعات پیام معتبر نیست.']);
 $type=$typeInput;$message=trim($messageInput);
 if(!in_array($type,['suggestion','feedback','problem'],true)||$message===''||strlen($message)>20000||mb_strlen($message,'UTF-8')>5000)feedback_json(422,['success'=>false,'message'=>'نوع یا متن پیام معتبر نیست.']);
 $pdo->exec("CREATE TABLE IF NOT EXISTS user_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,type VARCHAR(24) NOT NULL,message TEXT NOT NULL,status VARCHAR(20) NOT NULL DEFAULT 'new',created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,read_at DATETIME NULL,PRIMARY KEY(id),KEY idx_user_feedback_status(status,created_at),KEY idx_user_feedback_user(user_id,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS admin_notifications (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,type VARCHAR(40) NOT NULL,reference_id BIGINT UNSIGNED NOT NULL DEFAULT 0,title VARCHAR(220) NOT NULL,details TEXT NULL,is_read TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,read_at DATETIME NULL,PRIMARY KEY(id),KEY idx_admin_notifications_read(is_read,created_at),KEY idx_admin_notifications_type(type,is_read)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->beginTransaction();
 $q=$pdo->prepare('INSERT INTO user_feedback(user_id,type,message) VALUES(:uid,:type,:message)');$q->execute(['uid'=>(int)$user['id'],'type'=>$type,'message'=>$message]);$id=(int)$pdo->lastInsertId();
 $name=trim((string)($user['name']??'کاربر'));
 try{$n=$pdo->prepare("SELECT company_name FROM business_profiles WHERE user_id=:uid LIMIT 1");$n->execute(['uid'=>(int)$user['id']]);$company=trim((string)$n->fetchColumn());if($company!=='')$name=$company;}catch(Throwable $ignored){}
 $labels=['suggestion'=>'پیشنهاد جدید','feedback'=>'بازخورد جدید','problem'=>'گزارش مشکل از '.$name];
 $n=$pdo->prepare('INSERT INTO admin_notifications(type,reference_id,title,details) VALUES(\'feedback\',:id,:title,:details)');$n->execute(['id'=>$id,'title'=>$labels[$type],'details'=>$type==='problem'?'':$name]);
 $pdo->commit();feedback_json(200,['success'=>true,'message'=>'پیام ثبت شد.']);
}catch(Throwable $e){if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();error_log('[User feedback] '.$e->getMessage());feedback_json(500,['success'=>false,'message'=>'ثبت پیام با خطا مواجه شد.']);}
