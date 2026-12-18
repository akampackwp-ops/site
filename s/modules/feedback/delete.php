<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/bootstrap.php';
require_once dirname(__DIR__,2).'/app/security.php';
require_once dirname(__DIR__,2).'/app/auth.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
function delete_json(int $status,array $data):void{http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE);exit;}
try{
 if(!$pdo instanceof PDO)delete_json(503,['success'=>false,'message'=>'خطای دیتابیس']);
 auth_ensure_schema($pdo);$user=auth_current_user($pdo);
 if(!$user||($user['role']??'')!=='admin')delete_json(403,['success'=>false,'message'=>'دسترسی غیرمجاز']);
 $csrfToken=$_POST['csrf_token']??null;
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!is_string($csrfToken)||!csrf_is_valid($csrfToken))delete_json(403,['success'=>false,'message'=>'درخواست نامعتبر']);
 $notificationIdInput=$_POST['notification_id']??null;$id=(is_string($notificationIdInput)||is_int($notificationIdInput))?filter_var($notificationIdInput,FILTER_VALIDATE_INT):false;if(!$id)delete_json(422,['success'=>false,'message'=>'شناسه نامعتبر']);
 $q=$pdo->prepare("SELECT reference_id FROM admin_notifications WHERE id=:id AND type='feedback' LIMIT 1");$q->execute(['id'=>$id]);$feedbackId=(int)$q->fetchColumn();
 if(!$feedbackId)delete_json(404,['success'=>false,'message'=>'پیام پیدا نشد']);
 $pdo->beginTransaction();
 $q=$pdo->prepare('DELETE FROM user_feedback WHERE id=:id');$q->execute(['id'=>$feedbackId]);
 $q=$pdo->prepare("DELETE FROM admin_notifications WHERE id=:id AND type='feedback'");$q->execute(['id'=>$id]);
 $pdo->commit();delete_json(200,['success'=>true]);
}catch(Throwable $e){if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();error_log('[Feedback delete] '.$e->getMessage());delete_json(500,['success'=>false,'message'=>'حذف پیام انجام نشد.']);}
