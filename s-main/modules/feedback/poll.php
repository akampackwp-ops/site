<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/bootstrap.php';
require_once dirname(__DIR__,2).'/app/security.php';
require_once dirname(__DIR__,2).'/app/auth.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
function notification_json(int $status,array $data):void{http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
try{
 if(!$pdo instanceof PDO)notification_json(503,['success'=>false]);
 auth_ensure_schema($pdo);$user=auth_current_user($pdo);
 if(!$user||($user['role']??'')!=='admin')notification_json(403,['success'=>false]);
 $tableExists=static function(PDO $db,string $table):bool{$q=$db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=:name LIMIT 1');$q->execute(['name'=>$table]);return (bool)$q->fetchColumn();};
 if(!$tableExists($pdo,'admin_notifications'))notification_json(200,['success'=>true,'unread_count'=>0,'pending_keyword_users_count'=>0,'keyword_unread_by_user'=>[],'items'=>[]]);
 $hasOperations=$tableExists($pdo,'content_operations');
 $hasFeedback=$tableExists($pdo,'user_feedback');
 $hasBusinessProfiles=$tableExists($pdo,'business_profiles');
 $hasKeywordFlag=false;
 if($hasOperations){$operationColumns=$pdo->query('SHOW COLUMNS FROM content_operations')->fetchAll(PDO::FETCH_COLUMN);$hasKeywordFlag=in_array('keyword_tags_activated',$operationColumns,true);}
 $pendingKeywordUsers=0;$keywordCounts=[];
 if($hasOperations&&$hasKeywordFlag){
  $pendingKeywordUsers=(int)$pdo->query("SELECT COUNT(*) FROM users u LEFT JOIN content_operations co ON co.user_id=u.id WHERE u.role='user' AND co.status='active' AND COALESCE(co.keyword_tags_activated,0)=0")->fetchColumn();
  $keywordRows=$pdo->query("SELECT u.id FROM users u LEFT JOIN content_operations co ON co.user_id=u.id WHERE u.role='user' AND co.status='active' AND COALESCE(co.keyword_tags_activated,0)=0")->fetchAll(PDO::FETCH_COLUMN);
  foreach($keywordRows as $pendingUserId)$keywordCounts[(string)(int)$pendingUserId]=1;
 }
 $unread=(int)$pdo->query("SELECT COUNT(*) FROM admin_notifications WHERE is_read=0")->fetchColumn();
 $feedbackJoin=$hasFeedback?"LEFT JOIN user_feedback f ON n.type='feedback' AND f.id=n.reference_id":"";
 $businessJoin=$hasBusinessProfiles?"LEFT JOIN business_profiles bp ON bp.user_id=u.id":"";
 $sender=$hasBusinessProfiles?"COALESCE(NULLIF(bp.company_name,''),u.name,'')":"COALESCE(u.name,'')";
 $preview=$hasFeedback?"CASE WHEN n.type='feedback' THEN f.message ELSE n.details END":"n.details";
 $userJoin=$hasFeedback?"LEFT JOIN users u ON (n.type='feedback' AND u.id=f.user_id) OR (n.type IN ('image_upload','operation_activation','keyword_bank') AND u.id=n.reference_id)":"LEFT JOIN users u ON (n.type IN ('image_upload','operation_activation','keyword_bank') AND u.id=n.reference_id)";
 $q=$pdo->query("SELECT n.id,n.type,n.title,n.details,n.is_read,n.created_at,$sender AS sender,$preview AS preview FROM admin_notifications n $feedbackJoin $userJoin $businessJoin ORDER BY n.created_at DESC,n.id DESC LIMIT 12");
 notification_json(200,['success'=>true,'unread_count'=>$unread,'pending_keyword_users_count'=>$pendingKeywordUsers,'keyword_unread_by_user'=>$keywordCounts,'items'=>$q->fetchAll(PDO::FETCH_ASSOC)]);
}catch(Throwable $e){error_log('[Notification poll] '.$e->getMessage());notification_json(500,['success'=>false]);}
