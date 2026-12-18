<?php
declare(strict_types=1);
$modulesForNav = require APP_ROOT . '/config/modules.php';
unset($modulesForNav['seo-analysis-history']);
$homeModule = (($currentUser['role'] ?? '') === 'admin') ? 'dashboard' : 'wordpress-publishing';
$activeNavModule = in_array(($requested ?? ''), ['user-management', 'content-operations', 'keyword-bank'], true) ? 'user-management' : ($requested ?? '');
$headerLevel = 0;
$accountDisplayName = (string)($currentUser['name'] ?? 'کاربر');
if (($currentUser['role'] ?? '') !== 'admin') {
 try {
  $companyStmt = $pdo->prepare('SELECT company_name FROM business_profiles WHERE user_id = :uid LIMIT 1');
  $companyStmt->execute(['uid' => (int)$currentUser['id']]);
  $companyName = trim((string)$companyStmt->fetchColumn());
  if ($companyName !== '') $accountDisplayName = $companyName;
 } catch (Throwable $e) { error_log('[Header company name] ' . $e->getMessage()); }
}
if (($currentUser['role'] ?? '') !== 'admin') {
 try {
  require_once APP_ROOT.'/app/tenant_settings.php';
  $uid=(int)$currentUser['id'];$siteUrl=rtrim(trim(tenant_setting_get($pdo,$uid,'wp_site_url')),'/');
  if($siteUrl!==''){
   $stmt=$pdo->prepare('SELECT site_topic,site_description,keywords,profile_details FROM wp_publishing_settings WHERE user_id=:uid AND site_key=:site LIMIT 1');
   $stmt->execute(['uid'=>$uid,'site'=>hash('sha256',$siteUrl)]);$saved=$stmt->fetch(PDO::FETCH_ASSOC)?:[];
   $details=json_decode((string)($saved['profile_details']??'{}'),true);if(!is_array($details))$details=[];
   $legacyManifestFile=APP_ROOT.'/user_uploads/user_'.$uid.'/knowledge_images/manifest.json';
   $manifestFile=app_user_json_path($uid,'uploads/knowledge_images/manifest.json');if(is_file($legacyManifestFile))$manifestFile=app_json_path_from_legacy($legacyManifestFile,$uid);
   $manifest=is_file($manifestFile)?json_decode((string)file_get_contents($manifestFile),true):[];$images=is_array($manifest)?count($manifest):0;
   $required=['brand_name','target_audience','brand_strengths','business_location','content_tone','content_preferences','content_avoid'];$filled=0;
   foreach($required as $field)if(trim((string)($details[$field]??''))!=='')$filled++;
   $base=trim((string)($saved['site_topic']??''))!==''&&trim((string)($saved['site_description']??''))!==''&&trim((string)($saved['keywords']??''))!=='';
   if($base&&$images>=10)$headerLevel=1;
   if($headerLevel>=1&&$images>=30&&$filled>=3)$headerLevel=2;
   if($headerLevel>=2&&$images>=50&&$filled===7&&trim((string)($details['contact_phone']??''))!=='')$headerLevel=3;
  }
 }catch(Throwable $e){$headerLevel=0;}
}
$levelLabels=['سطح ۰','سطح ۱','سطح ۲','سطح ۳'];
$feedbackUnreadCount=0;
if (($currentUser['role'] ?? '') === 'admin') { try { $pdo->exec("CREATE TABLE IF NOT EXISTS admin_notifications (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,type VARCHAR(40) NOT NULL,reference_id BIGINT UNSIGNED NOT NULL DEFAULT 0,title VARCHAR(220) NOT NULL,details TEXT NULL,is_read TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,read_at DATETIME NULL,PRIMARY KEY(id),KEY idx_admin_notifications_read(is_read,created_at),KEY idx_admin_notifications_type(type,is_read)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); $feedbackUnreadCount=(int)$pdo->query("SELECT COUNT(*) FROM admin_notifications WHERE is_read=0")->fetchColumn(); } catch(Throwable $e) { error_log('[Admin notifications] '.$e->getMessage()); } }
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle ?? 'Kaveh AI') ?></title>
    <link rel="stylesheet" href="assets/css/app.css?v=32">
    <script>
    (function(){
      function showAppError(value){
        let region=document.getElementById('app-toast-region');
        if(!region){
          region=document.createElement('div');
          region.id='app-toast-region';
          region.className='app-toast-region';
          region.setAttribute('role','status');
          region.setAttribute('aria-live','polite');
          (document.body||document.documentElement).appendChild(region);
        }
        const toast=document.createElement('div');
        toast.className='app-toast';
        toast.textContent=String(value||'خطایی رخ داد.');
        region.appendChild(toast);
        requestAnimationFrame(()=>toast.classList.add('is-visible'));
        setTimeout(()=>{toast.classList.remove('is-visible');setTimeout(()=>toast.remove(),220);},6500);
      }
      window.appAlert=showAppError;
      window.alert=showAppError;
      window.addEventListener('error',function(event){
        if(event.error||event.message)showAppError(event.message||'خطای غیرمنتظره در اجرای صفحه رخ داد.');
      });
      window.addEventListener('unhandledrejection',function(event){
        const reason=event.reason;
        showAppError(reason&&reason.message?reason.message:String(reason||'درخواست با خطا مواجه شد.'));
      });
    })();
    </script>
</head>
<body>
<header class="topbar">
    <a class="brand" href="index.php?module=<?= e($homeModule) ?>">Kaveh AI</a>
<nav class="main-nav" aria-label="ناوبری اصلی">
<?php if (($currentUser['role'] ?? '') === 'admin'): ?>
<?php foreach (['user-management'] as $key): ?><?php if(isset($modulesForNav[$key])): ?><a class="<?= ($activeNavModule === $key) ? 'active' : '' ?>" href="index.php?module=<?= rawurlencode($key) ?>"><?= e($modulesForNav[$key]['label']) ?><span class="nav-notification-badge" id="user-management-notification-count" hidden>0</span></a><?php endif; ?><?php endforeach; ?>
<?php foreach ($modulesForNav as $key=>$item): ?><?php if(!in_array($key,['not_found','dashboard','user-management','wordpress-publishing','instagram-connect','jobs','content-operations','keyword-bank','feedback-inbox','seo-check'],true)): ?><a class="<?= ($activeNavModule === $key) ? 'active' : '' ?>" href="index.php?module=<?= rawurlencode($key) ?>"><?= e($item['label']) ?></a><?php endif; ?><?php endforeach; ?>
<?php else: ?>
<a class="<?= (($requested ?? '') === 'wordpress-publishing') ? 'active' : '' ?>" href="index.php?module=wordpress-publishing">تنظیمات تولید</a>
<a class="<?= (($requested ?? '') === 'jobs') ? 'active' : '' ?>" href="index.php?module=jobs">مقالات ارسالی</a>
<a class="<?= (($requested ?? '') === 'seo-check') ? 'active' : '' ?>" href="index.php?module=seo-check">بررسی سئو</a>
<a href="#" class="user-feedback-trigger" id="user-feedback-trigger" title="پیشنهاد و بازخورد" aria-label="پیشنهاد و بازخورد">پیشنهاد و بازخورد</a>
<?php endif; ?>
</nav>
    <div class="topbar-actions">

        <div class="account-dropdown">
            <button type="button" class="account-name-button" id="account-menu-button" aria-expanded="false" aria-controls="account-menu"><?= e($accountDisplayName) ?><?php if (($currentUser['role'] ?? '') === 'admin'): ?><span class="account-notification-indicator" id="admin-notification-indicator" <?= $feedbackUnreadCount>0?'':'hidden' ?>><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg><b class="nav-notification-badge" id="admin-notification-count"><?= (int)$feedbackUnreadCount ?></b></span><?php endif; ?></button>
            <div class="account-menu" id="account-menu" hidden><?php if (($currentUser['role'] ?? '') === 'admin'): ?><a href="index.php?module=feedback-inbox">پیام کاربران</a><a href="index.php?module=dashboard">داشبورد</a><?php endif; ?><button type="button" id="edit-account-button">ویرایش پروفایل</button><form method="post" action="logout.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><button type="submit">خروج</button></form></div>
        </div>
    </div>
</header>
<?php if (($currentUser['role'] ?? '') !== 'admin' && in_array(($requested ?? ''), ['wordpress-publishing', 'instagram-connect', 'jobs'], true)): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const button = document.getElementById('activate-content-operation');
    if (!button) return;
    const endpoint = 'modules/user-management/operations_api.php';
    const token = <?= json_encode(csrf_token()) ?>;
    function setActive(active) {
        button.classList.toggle('is-active', active);
        button.classList.toggle('is-inactive', !active);
        button.setAttribute('aria-pressed', String(active));
        if (button.dataset.logoReady !== undefined) button.disabled = !active && button.dataset.logoReady !== '1';
        button.textContent = active ? 'عملیات فعال است' : 'فعال‌سازی عملیات';
    }
    async function sendAction(action) {
        const body = new FormData();
        body.append('csrf_token', token);
        body.append('action', action);
        const response = await fetch(endpoint, {method:'POST', body, credentials:'same-origin', cache:'no-store'});
        const data = await response.json();
        if (!response.ok || !data.success) throw data;
        return data;
    }
    sendAction('status').then(data => setActive(Boolean(data.active))).catch(() => setActive(false));
    button.addEventListener('click', async function () {
        if (button.disabled) return;
        const wasActive = button.classList.contains('is-active');
        button.disabled = true;
        button.textContent = wasActive ? 'در حال غیرفعال‌سازی…' : 'در حال بررسی و فعال‌سازی…';
        try {
            const data = await sendAction(wasActive ? 'deactivate' : 'activate');
            setActive(!wasActive);
            if (!wasActive) {
                if (data.message) window.alert(data.message);
                const keywordData = new FormData();
                keywordData.append('csrf_token', token);
                keywordData.append('user_id', <?= json_encode((int)$currentUser['id']) ?>);
                try {
                    const keywordResponse = await fetch('modules/user-management/keyword-bank_generate.php', {method:'POST', body:keywordData, credentials:'same-origin', cache:'no-store'});
                    const keywordResult = await keywordResponse.json();
                    if (!keywordResponse.ok || !keywordResult.success) throw new Error(keywordResult.message || 'ساخت کلمات کلیدی ناموفق بود.');
                    window.alert('کلمات کلیدی اولیه ساخته شدند. پس از بررسی و تأیید مدیر، برنامه محتوایی ایجاد می‌شود.');
                } catch (keywordError) {
                    window.alert('عملیات فعال شد، اما ساخت خودکار کلمات کلیدی انجام نشد: ' + (keywordError.message || 'خطای نامشخص'));
                }
            }
        } catch (error) {
            setActive(false);
            const issues = Array.isArray(error.issues) && error.issues.length ? error.issues : [error.message || 'فعال‌سازی انجام نشد.'];
            window.alert(issues.join('\n'));
        } finally {
            button.disabled = false;
        }
    });
});
</script>
<?php endif; ?>
<div class="account-modal" id="account-modal" hidden>
 <div class="account-modal-backdrop" data-close-account></div>
 <section class="account-modal-card" role="dialog" aria-modal="true" aria-labelledby="account-modal-title">
  <button type="button" class="account-modal-close" data-close-account aria-label="بستن">×</button><h2 id="account-modal-title">ویرایش پروفایل</h2>
  <form id="account-profile-form">
   <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
   <label for="account-company-name">نام شرکت</label><input id="account-company-name" name="company_name" maxlength="120" required value="<?= e($accountDisplayName) ?>">
   <label for="account-email">ایمیل</label><input id="account-email" name="email" type="email" maxlength="190" required value="<?= e($currentUser['email'] ?? '') ?>">
   <div class="account-password-divider">تغییر رمز عبور <small>در صورت نیاز، این بخش را تکمیل کنید.</small></div>
   <label for="account-current-password">رمز عبور فعلی</label><input id="account-current-password" name="current_password" type="password" autocomplete="current-password">
   <label for="account-new-password">رمز عبور جدید</label><input id="account-new-password" name="new_password" type="password" minlength="8" autocomplete="new-password" placeholder="حداقل ۸ کاراکتر">
   <label for="account-confirm-password">تکرار رمز عبور جدید</label><input id="account-confirm-password" name="confirm_password" type="password" autocomplete="new-password">
   <div id="account-profile-message" role="status" hidden></div><button type="submit" class="button account-save-button">ذخیره تغییرات</button>
  </form>
 </section>
</div>
<script>
(function(){const mb=document.getElementById('account-menu-button'),menu=document.getElementById('account-menu'),modal=document.getElementById('account-modal'),edit=document.getElementById('edit-account-button'),form=document.getElementById('account-profile-form'),msg=document.getElementById('account-profile-message');if(!mb||!menu||!modal||!form)return;
mb.addEventListener('click',()=>{menu.hidden=!menu.hidden;mb.setAttribute('aria-expanded',String(!menu.hidden));});
document.addEventListener('click',e=>{if(!e.target.closest('.account-dropdown')){menu.hidden=true;mb.setAttribute('aria-expanded','false');}});
edit.addEventListener('click',()=>{menu.hidden=true;modal.hidden=false;document.getElementById('account-company-name').focus();});
modal.querySelectorAll('[data-close-account]').forEach(x=>x.addEventListener('click',()=>modal.hidden=true));
form.addEventListener('submit',async e=>{e.preventDefault();const b=form.querySelector('[type=submit]');b.disabled=true;b.textContent='در حال ذخیره…';msg.hidden=true;try{const r=await fetch('profile_update.php',{method:'POST',body:new FormData(form),credentials:'same-origin'});const d=await r.json();if(!r.ok||!d.success)throw new Error(d.message||'ذخیره ناموفق بود.');msg.hidden=false;msg.className='account-profile-success';msg.textContent=d.message;setTimeout(()=>location.reload(),700);}catch(err){msg.hidden=false;msg.className='account-profile-error';msg.textContent=err.message;}finally{b.disabled=false;b.textContent='ذخیره تغییرات';}});
})();
</script>
<?php if (($currentUser['role'] ?? '') !== 'admin'): ?><div class="user-feedback-modal" id="user-feedback-modal" hidden><div class="user-feedback-backdrop" data-feedback-close></div><section class="user-feedback-dialog" role="dialog" aria-modal="true" aria-labelledby="user-feedback-title"><button type="button" class="user-feedback-close" data-feedback-close aria-label="بستن">×</button><h3 id="user-feedback-title">پیشنهاد و بازخورد</h3><form id="user-feedback-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><label for="user-feedback-type">نوع پیام</label><select id="user-feedback-type" name="type"><option value="suggestion">پیشنهاد</option><option value="feedback">بازخورد</option><option value="problem">گزارش مشکل</option></select><label for="user-feedback-message">متن پیام</label><textarea id="user-feedback-message" name="message" rows="5" maxlength="5000" required placeholder="پیام شما..."></textarea><div id="user-feedback-status" role="status" hidden></div><button type="submit" class="button">ثبت پیام</button></form></section></div><script>(function(){const trigger=document.getElementById('user-feedback-trigger'),modal=document.getElementById('user-feedback-modal'),form=document.getElementById('user-feedback-form'),status=document.getElementById('user-feedback-status');if(!trigger||!modal||!form)return;trigger.addEventListener('click',e=>{e.preventDefault();modal.hidden=false;form.querySelector('textarea').focus();});modal.querySelectorAll('[data-feedback-close]').forEach(x=>x.addEventListener('click',()=>modal.hidden=true));form.addEventListener('submit',async e=>{e.preventDefault();const b=form.querySelector('[type=submit]');b.disabled=true;status.hidden=true;try{const r=await fetch('modules/feedback/submit.php',{method:'POST',body:new FormData(form),credentials:'same-origin'});const d=await r.json();if(!r.ok||!d.success)throw new Error(d.message||'ثبت پیام انجام نشد.');status.hidden=false;status.className='user-feedback-success';status.textContent='پیام شما ثبت شد.';form.reset();setTimeout(()=>modal.hidden=true,900);}catch(err){status.hidden=false;status.className='user-feedback-error';status.textContent=err.message;}finally{b.disabled=false;}});})();</script><?php endif; ?>
<main class="content">
        
<?php if (($currentUser['role'] ?? '') === 'admin'): ?>
<script>
(function(){
 const badge=document.getElementById('admin-notification-count');
 const indicator=document.getElementById('admin-notification-indicator');
 async function refresh(){
  try{
   const response=await fetch('modules/feedback/poll.php',{credentials:'same-origin',cache:'no-store'});
   const data=await response.json();if(!response.ok||!data.success)return;
   const count=Number(data.unread_count)||0;
   if(badge)badge.textContent=count>99?'99+':String(count);
   if(indicator)indicator.hidden=count===0;
   const pendingCount=Number(data.pending_keyword_users_count)||0;
   const menuBadge=document.getElementById('user-management-notification-count');
   if(menuBadge){menuBadge.textContent=pendingCount>99?'99+':String(pendingCount);menuBadge.hidden=pendingCount===0;}
   const keywordCounts=data.keyword_unread_by_user||{};
   document.querySelectorAll('[data-keyword-user-link]').forEach(link=>{
    const userId=link.dataset.keywordUserLink;
    const unread=Number(keywordCounts[userId])||0;
    let itemBadge=link.querySelector('.keyword-user-notification-badge');
    if(unread>0){
     if(!itemBadge){itemBadge=document.createElement('span');itemBadge.className='nav-notification-badge keyword-user-notification-badge';link.appendChild(itemBadge);}
     itemBadge.textContent=unread>99?'99+':String(unread);
    }else if(itemBadge){itemBadge.remove();}
   });
  }catch(e){}
 }
 refresh();
 window.setInterval(refresh,12000);
})();
</script>
<?php endif; ?>
