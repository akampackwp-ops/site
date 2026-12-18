<?php
declare(strict_types=1);
if(!$pdo instanceof PDO||($currentUser['role']??'')!=='admin'){http_response_code(403);echo '<section class="panel"><p class="notice">دسترسی مجاز نیست.</p></section>';return;}
$pdo->exec("CREATE TABLE IF NOT EXISTS user_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,type VARCHAR(24) NOT NULL,message TEXT NOT NULL,status VARCHAR(20) NOT NULL DEFAULT 'new',created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,read_at DATETIME NULL,PRIMARY KEY(id),KEY idx_user_feedback_status(status,created_at),KEY idx_user_feedback_user(user_id,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS admin_notifications (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,type VARCHAR(40) NOT NULL,reference_id BIGINT UNSIGNED NOT NULL DEFAULT 0,title VARCHAR(220) NOT NULL,details TEXT NULL,is_read TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,read_at DATETIME NULL,PRIMARY KEY(id),KEY idx_admin_notifications_read(is_read,created_at),KEY idx_admin_notifications_type(type,is_read)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$csrfToken=$_POST['csrf_token']??null;$notificationIdInput=$_POST['notification_id']??null;
if(($_SERVER['REQUEST_METHOD']??'')==='POST'&&is_string($csrfToken)&&csrf_is_valid($csrfToken)){
 $id=(is_string($notificationIdInput)||is_int($notificationIdInput))?filter_var($notificationIdInput,FILTER_VALIDATE_INT):false;
 if($id){$q=$pdo->prepare('UPDATE admin_notifications SET is_read=1,read_at=NOW() WHERE id=:id AND is_read=0');$q->execute(['id'=>$id]);}
}
$q=$pdo->query("SELECT n.id,n.type,n.reference_id,n.title,n.details,n.is_read,n.created_at,f.message,f.type AS feedback_type,u.name,u.email,COALESCE(NULLIF(bp.company_name,''),u.name) AS company_name FROM admin_notifications n LEFT JOIN user_feedback f ON n.type='feedback' AND f.id=n.reference_id LEFT JOIN users u ON (n.type='feedback' AND u.id=f.user_id) OR (n.type='image_upload' AND u.id=n.reference_id) LEFT JOIN business_profiles bp ON bp.user_id=u.id ORDER BY n.created_at DESC,n.id DESC LIMIT 300");
$items=$q->fetchAll(PDO::FETCH_ASSOC);$labels=['suggestion'=>'پیشنهاد','feedback'=>'بازخورد','problem'=>'گزارش مشکل'];
?>
<section class="panel"><div class="feedback-inbox-heading"><h2>پیشنهادها و اعلان‌ها</h2></div>
<?php if(!$items): ?><p>هنوز موردی ثبت نشده است.</p><?php else: ?><div class="feedback-inbox-list">
<?php foreach($items as $item): ?><article class="feedback-inbox-item <?=!(int)$item['is_read']?'is-unread':''?>" data-notification-id="<?=(int)$item['id']?>">
<div class="feedback-inbox-meta"><time class="fa-datetime" datetime="<?=e((string)$item['created_at'])?>"><?=e((string)$item['created_at'])?></time></div>
<?php if($item['type']==='feedback'): ?><h3><?=e($labels[(string)$item['feedback_type']]??'پیام کاربر')?>  <?=!empty($item['company_name'])?' از '.e((string)$item['company_name']):''?></h3><p><?=e((string)$item['message'])?></p><?php else: ?><p><?=e((string)($item['details']??''))?></p><?php endif; ?>


<div class="feedback-item-actions"><?php if(!(int)$item['is_read']): ?><form method="post" class="feedback-read-form"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="notification_id" value="<?=(int)$item['id']?>"><button class="button-small" type="submit">خواندم</button></form><?php else: ?><span class="feedback-read-label">خوانده‌شده</span><?php endif; ?>
<?php if($item['type']==='feedback'): ?><button type="button" class="feedback-delete-button" data-delete-feedback="<?=(int)$item['id']?>" title="حذف پیام" aria-label="حذف پیام"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3m3 0-1 13H7L6 7m4 4v5m4-5v5"/></svg></button><?php endif; ?></div>
</article><?php endforeach; ?></div><?php endif; ?></section>
<script>
(function(){
 const token=<?=json_encode(csrf_token())?>;
 const dateFormat=new Intl.DateTimeFormat('fa-IR',{dateStyle:'short',timeStyle:'short'});
 document.querySelectorAll('.fa-datetime').forEach(el=>{const d=new Date(el.dateTime.replace(' ','T'));if(!Number.isNaN(d.getTime()))el.textContent=dateFormat.format(d);});
 document.querySelectorAll('.feedback-read-form').forEach(form=>form.addEventListener('submit',async e=>{e.preventDefault();const data=new FormData(form);try{const r=await fetch('modules/feedback/mark-read.php',{method:'POST',body:data,credentials:'same-origin'});const j=await r.json();if(!r.ok||!j.success)throw new Error();const card=form.closest('.feedback-inbox-item');card.classList.remove('is-unread');form.outerHTML='<span class="feedback-read-label">خوانده‌شده</span>';}catch(err){form.submit();}}));
 document.querySelectorAll('[data-delete-feedback]').forEach(button=>button.addEventListener('click',async()=>{if(!(await window.appConfirm('این پیام حذف شود؟')))return;button.disabled=true;const body=new FormData();body.append('csrf_token',token);body.append('notification_id',button.dataset.deleteFeedback);try{const r=await fetch('modules/feedback/delete.php',{method:'POST',body,credentials:'same-origin'});const j=await r.json();if(!r.ok||!j.success)throw new Error(j.message||'حذف انجام نشد.');button.closest('.feedback-inbox-item').remove();}catch(err){alert(err.message||'حذف انجام نشد.');button.disabled=false;}}));
})();
</script>