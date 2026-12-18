<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/bootstrap.php';
require_once dirname(__DIR__,2).'/app/security.php';
require_once dirname(__DIR__,2).'/app/auth.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
function mark_json(int $status,array $data):void{http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE);exit;}
try{
 if(!$pdo instanceof PDO)mark_json(503,['success'=>false,'message'=>'خطای دیتابیس']);
 auth_ensure_schema($pdo);$user=auth_current_user($pdo);
 if(!$user||($user['role']??'')!=='admin')mark_json(403,['success'=>false,'message'=>'دسترسی غیرمجاز']);
 $csrfToken=$_POST['csrf_token']??null;
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!is_string($csrfToken)||!csrf_is_valid($csrfToken))mark_json(403,['success'=>false,'message'=>'درخواست نامعتبر']);
 $notificationIdInput=$_POST['notification_id']??null;$id=(is_string($notificationIdInput)||is_int($notificationIdInput))?filter_var($notificationIdInput,FILTER_VALIDATE_INT):false;if(!$id)mark_json(422,['success'=>false,'message'=>'شناسه نامعتبر']);
 $q=$pdo->prepare('UPDATE admin_notifications SET is_read=1,read_at=NOW() WHERE id=:id');$q->execute(['id'=>$id]);
 mark_json(200,['success'=>true]);
}catch(Throwable $e){error_log('[Notification mark read] '.$e->getMessage());mark_json(500,['success'=>false,'message'=>'خطا در ثبت وضعیت']);}
