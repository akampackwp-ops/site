<?php
declare(strict_types=1);
require_once APP_ROOT . '/app/auth.php';
require_once APP_ROOT . '/app/security.php';
require_once APP_ROOT . '/app/tenant_settings.php';
$currentUser=auth_current_user($pdo);
if(!$currentUser){http_response_code(403);echo '<section class="panel"><p class="notice">دسترسی مجاز نیست.</p></section>';return;}
$isSeoAdmin=($currentUser['role']??'')==='admin';
$userId=$isSeoAdmin?filter_var($_GET['user_id']??null,FILTER_VALIDATE_INT):(int)$currentUser['id'];
if(!$userId||$userId<1){http_response_code(422);echo '<section class="panel"><p class="notice">شناسه کاربر معتبر نیست.</p></section>';return;}
$targetUserStmt=$pdo->prepare("SELECT id FROM users WHERE id=:id AND role='user' LIMIT 1");$targetUserStmt->execute(['id'=>$userId]);
if(!$targetUserStmt->fetchColumn()||(!$isSeoAdmin&&(int)$userId!==(int)$currentUser['id'])){http_response_code(403);echo '<section class="panel"><p class="notice">دسترسی مجاز نیست.</p></section>';return;}
$savedAnalysis=tenant_setting_get($pdo,$userId,'gsc_last_analysis');
$siteUrl='';$property='';$propertyType='url-prefix';$googleEmail='';$connected=false;$oauthReady=false;
$oauthNotice=(string)($_SESSION['gsc_oauth_notice']??'');unset($_SESSION['gsc_oauth_notice']);
$notice='';$noticeType='success';
try {
 $siteUrl=trim((string)tenant_setting_get($pdo,$userId,'seo_site_url'));if($siteUrl==='')$siteUrl=trim((string)tenant_setting_get($pdo,$userId,'wp_site_url'));
 $propertyType=(string)tenant_setting_get($pdo,$userId,'gsc_property_type','url-prefix');
 $siteHost=(string)(parse_url($siteUrl,PHP_URL_HOST)?:'');
 $property=$propertyType==='domain'?preg_replace('/^www\\./i','',$siteHost):$siteUrl;
 $googleEmail=(string)tenant_setting_get($pdo,$userId,'gsc_google_email');
 $connected=tenant_setting_get($pdo,$userId,'gsc_connected')==='1';
 $oauthConfig=require APP_ROOT.'/config/google-search-console.php';
 $oauthReady=($oauthConfig['client_id']??'')!==''&&($oauthConfig['client_secret']??'')!==''&&($oauthConfig['redirect_uri']??'')!=='';
} catch (Throwable $e) {
 error_log('[SEO Check page initialization] '.$e->getMessage());
 $notice='بارگذاری اطلاعات اتصال با خطا مواجه شد. فایل تنظیمات خصوصی یا کلیدهای رمزنگاری را بررسی کنید.';
 $noticeType='error';
}
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&($_POST['seo_action']??'')==='save_connection'){
 if(!csrf_is_valid($_POST['csrf_token']??null)){$notice='درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید.';$noticeType='error';}
 else{
  $newType=(string)($_POST['gsc_property_type']??'url-prefix');
  $newEmail=trim((string)($_POST['gsc_google_email']??''));
  $newSiteUrl=trim((string)($_POST['seo_site_url']??''));
  $siteParts=parse_url($newSiteUrl);
  $siteHost=(string)(is_array($siteParts)?($siteParts['host']??''):'');
  $newشناسه=$newType==='domain'?preg_replace('/^www\\./i','',$siteHost):$newSiteUrl;
  if(!in_array($newType,['domain','url-prefix'],true)){$notice='نوع مالکیت انتخاب‌شده معتبر نیست.';$noticeType='error';}
  elseif($newSiteUrl===''||$siteHost===''||!in_array(strtolower((string)($siteParts['scheme']??'')),['http','https'],true)){$notice='آدرس سایت معتبر نیست. آن را دقیقاً مانند گوگل کنسول وارد کنید؛ مثلاً https://www.example.com/';$noticeType='error';}
  elseif($newType==='url-prefix'&&(!filter_var($newشناسه,FILTER_VALIDATE_URL)||substr($newشناسه,-1)!=='/')){$notice='آدرس واردشده: '.$newSiteUrl.' — آدرس URL-prefix باید دقیقاً مطابق کنسول و با / انتهایی باشد؛ نمونه: https://www.example.com/';$noticeType='error';}
  elseif($newType==='domain'&&!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z]{2,}$/i',$newشناسه)){$notice='دامنه ثبت‌شده معتبر نیست؛ تنظیمات تولید را بررسی کنید.';$noticeType='error';}
  elseif($newEmail!==''&&!filter_var($newEmail,FILTER_VALIDATE_EMAIL)){$notice='ایمیل گوگل معتبر نیست.';$noticeType='error';}
  else{
   try{
    tenant_setting_set($pdo,$userId,'seo_site_url',$newSiteUrl);
    tenant_setting_set($pdo,$userId,'gsc_property',$newشناسه);
    tenant_setting_set($pdo,$userId,'gsc_property_type',$newType);
    tenant_setting_set($pdo,$userId,'gsc_google_email',$newEmail);
    $siteUrl=$newSiteUrl;$property=$newشناسه;$propertyType=$newType;$googleEmail=$newEmail;
    $notice='اطلاعات اتصال ذخیره شد. مرحله اتصال امن گوگل پس از تنظیم دسترسی برنامه فعال می‌شود.';
   }catch(Throwable $e){error_log('[SEO connection save] '.$e->getMessage());$notice='ذخیره اطلاعات انجام نشد. دوباره تلاش کنید.';$noticeType='error';}
  }
 }
}
?>
<section class="panel seo-checker-page">
 <div class="seo-checker-heading"><div><h2>بررسی سئو سایت</h2></div></div>
 <?php if($oauthNotice!==''):?><div class="seo-checker-notice <?=((strpos($oauthNotice,'موفقیت')!==false||strpos($oauthNotice,'با موفقیت')!==false)?'is-success':'is-error')?>"><?=e($oauthNotice)?></div><?php endif;?>
 <?php if($notice!==''):?><div class="seo-checker-notice <?=$noticeType==='error'?'is-error':'is-success'?>"><?=e($notice)?></div><?php endif;?>
 <div class="seo-checker-tabs" role="tablist" aria-label="بخش‌های گزارش سئو">
<button type="button" class="seo-checker-tab is-active" id="seo-tab-connections" role="tab" aria-selected="true" aria-controls="seo-connections-panel">اتصالات</button>
<button type="button" class="seo-checker-tab" id="seo-tab-reports" role="tab" aria-selected="false" aria-controls="seo-reports-panel">گزارش‌گیری</button></div>
<section id="seo-connections-panel" class="seo-checker-tab-panel" role="tabpanel" aria-labelledby="seo-tab-connections">
<div class="seo-connection-cards">
<section class="seo-connection-card seo-gsc-connection-card">
<div class="seo-connection-card-heading"><h3>گوگل کنسول</h3><span class="seo-connection-indicator <?= $connected?'is-active':'is-inactive' ?>" title="<?= $connected?'متصل':'متصل نیست' ?>"></span></div>
<div class="seo-checker-section"><form method="post" class="seo-checker-form"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="seo_action" value="save_connection">
<div class="seo-checker-form-field"><label for="seo_site_url">آدرس وب‌سایت در کنسول گوگل</label><input id="seo_site_url" name="seo_site_url" type="url" value="<?=e($siteUrl)?>" maxlength="500" placeholder="https://www.example.com/" required dir="ltr"></div>
<div class="seo-checker-form-row"><div class="seo-checker-form-field"><label for="gsc_property_type">نوع گزارش‌گیری</label><select id="gsc_property_type" name="gsc_property_type"><option value="domain" <?=$propertyType==='domain'?'selected':''?>> کل دامنه و زیردامنه‌ها</option><option value="url-prefix" <?=$propertyType==='url-prefix'?'selected':''?>> فقط دامنه اصلی</option></select></div>
<div class="seo-checker-form-field"><label for="gsc_google_email">ایمیل حساب گوگل</label><input id="gsc_google_email" name="gsc_google_email" type="email" value="<?=e($googleEmail)?>" maxlength="190" placeholder="name@gmail.com"></div></div></form></div></section>
<section class="seo-connection-card seo-ga4-connection-card"><div class="seo-connection-card-heading"><h3>گوگل آنالیتیکس</h3><span class="seo-connection-indicator <?= $connected?'is-active':'is-inactive' ?>" title="<?= $connected?'متصل':'متصل نیست' ?>"></span></div><label>انتخاب حساب در آنالیتیکس</label><div style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin:12px 0"><button type="button" id="ga4-load-properties">دریافت شناسه‌های آنالیتیکس</button><select id="ga4-property" style="min-width:220px;max-width:100%"><option value="">ابتدا فهرست شناسه ها را دریافت کنید</option></select><button type="button" id="ga4-load-report" disabled>دریافت گزارش آنالیتیکس</button></div></section></div>
<?php if(!$connected):?><div class="seo-checker-section seo-checker-connect-card"><div class="seo-checker-connect-mark">G</div><h3>اتصال امن سرویس‌های گوگل</h3><p>با حسابی وارد شوید که به گوگل کنسول و گوگل آنالیتیکس سایت دسترسی دارد. اتصال هر دو سرویس از همین حساب انجام می‌شود.</p><?php if($oauthReady):?><form method="post" action="gsc-oauth.php" class="seo-checker-google-connect-form"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="start"><button class="seo-checker-google-button" type="submit"><?= $connected?'اتصال مجدد / تکمیل دسترسی گوگل':'اتصال به گوگل' ?></button></form><?php else:?><small>تنظیمات اتصال گوگل هنوز توسط مدیر سیستم تکمیل نشده است.</small><?php endif;?></div><?php endif;?></section>
<section id="seo-reports-panel" class="seo-checker-tab-panel" role="tabpanel" aria-labelledby="seo-tab-reports" hidden><div class="seo-checker-section seo-checker-report">

<div class="seo-checker-report-toolbar"><span>گزارش ماهانه سایت را از گوگل آنالیتیکس و گوگل کنسول دریافت و ثبت کنید.</span><div><a class="button-small" href="index.php?module=seo-analysis-history">آرشیو گزارش‌های کامل</a><button type="button" id="seo-run-combined-report" <?= $connected?'':'disabled' ?>>ثبت گزارش ماهانه</button></div></div>
<div id="seo-report-progress" class="seo-report-progress" hidden aria-live="polite">
 <div class="seo-report-progress-head"><div><strong>آماده‌سازی گزارش‌های سایت</strong><small id="seo-report-progress-label">در حال شروع...</small></div><b id="seo-report-progress-percent">۰٪</b></div>
 <div class="seo-report-progress-track"><span id="seo-report-progress-fill"></span></div>
 <div class="seo-report-progress-steps">
  <div class="seo-report-progress-step" data-report-step="0"><i>1</i><span>گوگل آنالیتیکس</span><b>در انتظار</b></div>
  <div class="seo-report-progress-step" data-report-step="1"><i>2</i><span>گوگل کنسول</span><b>در انتظار</b></div>
  <div class="seo-report-progress-step" data-report-step="2"><i>3</i><span>تحلیل و راهکار </span><b>در انتظار</b></div>
 </div>
</div>
<div id="seo-report-results" hidden>

<p id="gsc-period" hidden class="seo-checker-period"></p>
<section class="seo-indexing-panel ga4-report-panel" style="margin:18px 0"><div id="ga4-data" hidden><div id="ga4-summary" class="seo-checker-metrics"></div><div id="ga4-tables" class="seo-checker-data-grid"></div></div></section>
<button type="button" id="gsc-load-report" hidden>دریافت گزارش گوگل کنسول</button>
<div id="gsc-report-data" hidden>

<div class="seo-checker-metrics"><div class="seo-metric-card is-good"><span class="seo-metric-symbol">◉</span><small>نمایش در گوگل</small><strong id="gsc-impressions">۰</strong><em id="gsc-impressions-status">تعداد دیده‌شدن سایت در گوگل</em></div><div class="seo-metric-card is-info"><span class="seo-metric-symbol">↗</span><small>کلیک از گوگل</small><strong id="gsc-clicks">۰</strong><em id="gsc-clicks-status">تعداد کلیک کاربران از گوگل به سایت</em></div><div class="seo-metric-card is-warning" id="gsc-ctr-card"><span class="seo-metric-symbol">％</span><small>درصد کلیک</small><strong id="gsc-ctr">۰٪</strong><em id="gsc-ctr-status">نمایش‌هایی که به کلیک منجر شدند</em></div><div class="seo-metric-card is-warning" id="gsc-position-card"><span class="seo-metric-symbol">⌖</span><small>رتبه سایت در گوگل</small><strong id="gsc-position">۰</strong><em id="gsc-position-status">عدد کمتر یعنی رتبه بهتر در گوگل</em></div></div>
<div class="seo-checker-data-grid">
<div><div id="gsc-pages"></div></div>
<div><div id="gsc-queries"></div></div>

</div>
</div>
<section class="seo-ai-panel" id="seo-ai-panel"><div id="gsc-ai-result" class="seo-ai-result" hidden></div><div id="gsc-action-plan" class="seo-action-plan" hidden></div></section>
</div><input type="hidden" id="gsc-csrf" value="<?=e(csrf_token())?>"><input type="hidden" id="seo-report-user-id" value="<?=e((string)$userId)?>">
</div>
</section>
<script>
document.addEventListener('DOMContentLoaded',function(){
 const connectionTab=document.getElementById('seo-tab-connections');
 const reportTab=document.getElementById('seo-tab-reports');
 const connectionPanel=document.getElementById('seo-connections-panel');
 const reportPanel=document.getElementById('seo-reports-panel');
 if(!connectionTab||!reportTab||!connectionPanel||!reportPanel)return;
 function showSeoTab(showReport){
  connectionTab.classList.toggle('is-active',!showReport);
  reportTab.classList.toggle('is-active',showReport);
  connectionTab.setAttribute('aria-selected',showReport?'false':'true');
  reportTab.setAttribute('aria-selected',showReport?'true':'false');
  connectionPanel.hidden=showReport;
  reportPanel.hidden=!showReport;
  connectionPanel.style.display=showReport?'none':'grid';
  reportPanel.style.display=showReport?'grid':'none';
 }
 connectionTab.addEventListener('click',function(){showSeoTab(false);});
 reportTab.addEventListener('click',function(){showSeoTab(true);});
 showSeoTab(false);
});
</script>
<script>
(function(){
 const tabs=[['seo-tab-connections','seo-connections-panel'],['seo-tab-reports','seo-reports-panel']];
 const activateTab=(activeId)=>{tabs.forEach(([tabId,panelId])=>{const active=tabId===activeId;const tab=document.getElementById(tabId);const panel=document.getElementById(panelId);if(tab){tab.classList.toggle('is-active',active);tab.setAttribute('aria-selected',active?'true':'false');}if(panel){panel.hidden=!active;panel.style.display=active?'':'none';}});};
 tabs.forEach(([tabId])=>document.getElementById(tabId)?.addEventListener('click',()=>activateTab(tabId)));
 activateTab('seo-tab-connections');
 const gscButton=document.getElementById('gsc-load-report');
 const ga4Button=document.getElementById('ga4-load-report');
 if(gscButton)gscButton.hidden=true;
 if(ga4Button)ga4Button.hidden=true;
 const combined=document.getElementById('seo-run-combined-report');
 const reportResults=document.getElementById('seo-report-results');
 if(combined)combined.addEventListener('click',async()=>{
  if(!gscButton||!ga4Button){return;}
  const ga4شناسه=document.getElementById('ga4-property');
  if(!ga4شناسه||!ga4شناسه.value){
   document.getElementById('seo-tab-connections')?.click();
   const ga4Message=document.getElementById('ga4-message');
   if(ga4Message)ga4Message.textContent='ابتدا در بخش اتصالات، شناسه آنالیتیکس سایت را انتخاب کنید.';
   return;
  }
  if(reportResults)reportResults.hidden=false;
  window.ga4ReportError='';
  combined.disabled=true;combined.textContent='در حال ثبت گزارش...';
  const progressBox=document.getElementById('seo-report-progress');
  const progressLabel=document.getElementById('seo-report-progress-label');
  const progressPercent=document.getElementById('seo-report-progress-percent');
  const progressFill=document.getElementById('seo-report-progress-fill');
  const reportSteps=[...document.querySelectorAll('.seo-report-progress-step')];
  const progressFa=value=>Number(value).toLocaleString('fa-IR')+'٪';
  const updateProgress=(index,state,detail)=>{
   const step=reportSteps[index];
   if(step){
    step.classList.remove('is-active','is-success','is-error');
    if(state)step.classList.add('is-'+state);
    const icon=step.querySelector('i'),label=step.querySelector('b');
    if(icon)icon.textContent=state==='success'?'✓':state==='error'?'!':String(index+1);
    if(label)label.textContent=detail||(state==='success'?'آماده شد':state==='error'?'ناموفق':'در حال دریافت');
   }
   const done=reportSteps.filter(el=>el.classList.contains('is-success')||el.classList.contains('is-error')).length;
   const percent=done===3?100:Math.min(99,Math.round(done/3*100));
   if(progressPercent)progressPercent.textContent=progressFa(percent);
   if(progressFill)progressFill.style.width=percent+'%';
   if(progressLabel)progressLabel.textContent=done===3?'دریافت گزارش‌ها و تحلیل هوشمند تمام شد':(detail||'در حال دریافت اطلاعات...');
  };
  const message=document.getElementById('gsc-report-message')||{set textContent(value){}};
  let gscOk=false,ga4Ok=false;
  if(progressBox){
   progressBox.hidden=false;progressBox.classList.remove('is-finished','has-errors');
   reportSteps.forEach((step,index)=>{
    step.classList.remove('is-active','is-success','is-error');
     const icon=step.querySelector('i'),label=step.querySelector('b');
    if(icon)icon.textContent=String(index+1);
    if(label)label.textContent='در انتظار';
   });
   if(progressPercent)progressPercent.textContent='۰٪';
   if(progressFill)progressFill.style.width='0%';
   if(progressLabel)progressLabel.textContent='در حال شروع...';
  }
  try{
   updateProgress(0,'active','در حال دریافت گوگل آنالیتیکس');
   if(typeof window.runGa4Report==='function')ga4Ok=await window.runGa4Report((done,total)=>{const percent=Math.round(done/total*33);if(progressPercent)progressPercent.textContent=progressFa(percent);if(progressFill)progressFill.style.width=percent+'%';if(progressLabel)progressLabel.textContent='در حال دریافت اطلاعات از گوگل آنالیتیکس ('+progressFa(Math.round(percent*3))+')';});
   else {ga4Button.click();ga4Ok=true;}
   updateProgress(0,ga4Ok?'success':'error',ga4Ok?'آماده شد':(window.ga4ReportError||'دریافت ناموفق'));
   updateProgress(1,'active','در حال دریافت گوگل کنسول');
   if(typeof window.runGscReport==='function')gscOk=await window.runGscReport();
   else {gscButton.click();gscOk=true;}
   updateProgress(1,gscOk?'success':'error',gscOk?'آماده شد':'دریافت ناموفق');
   updateProgress(2,'active','در حال تحلیل');
   let aiOk=false;
   try{
    const aiResponse=await fetch('modules/seo-check/analyze.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf_token:document.getElementById('gsc-csrf').value,analytics_snapshot:window.latestGa4Report,report_snapshot:{ga4:window.latestGa4Report,gsc:window.latestGscReport},user_id:document.getElementById('seo-report-user-id').value})});
    const aiRaw=await aiResponse.text();let aiData;try{aiData=JSON.parse(aiRaw);}catch(parseError){const clean=aiRaw.replace(/<br\s*\/?>\s*<\s*b\s*>/gi,' ').replace(/<[^>]*>/g,' ').replace(/\s+/g,' ').trim();throw new Error(clean?('پاسخ سرور معتبر نیست: '+clean.slice(0,500)):'پاسخ سرور خالی یا نامعتبر است.');}
    if(!aiResponse.ok)throw new Error(aiData.error||'تحلیل هوشمند ناموفق بود.');
    const aiResult=document.getElementById('gsc-ai-result');
    const actionBox=document.getElementById('gsc-action-plan');
    if(aiResult){const lines=String(aiData.analysis||'داده کافی برای جمع‌بندی وجود ندارد.').split(/\r?\n/).map(line=>line.trim());aiResult.replaceChildren();let paragraph=[];let list=null;let headingCount=0;const inline=(parent,value,allowBold=false)=>{const parts=String(value||'').split(/(\\*\\*[^*]+\\*\\*)/g);parts.forEach(part=>{if(allowBold&&part.startsWith('**')&&part.endsWith('**')){const strong=document.createElement('strong');strong.className='seo-ai-highlight';strong.textContent=part.slice(2,-2);parent.appendChild(strong);}else if(part)parent.appendChild(document.createTextNode(part.replace(/\\*\\*/g,'')));});};const flush=()=>{if(!paragraph.length)return;const p=document.createElement('p');inline(p,paragraph.join(' '));aiResult.appendChild(p);paragraph=[];};const closeList=()=>{list=null;};let skipAnalysisRemainder=false;for(const line of lines){if(skipAnalysisRemainder)continue;if(!line){flush();closeList();continue;}const match=line.match(/^#{1,6}\s+(.+)$/);const plainHeading=line.match(/^(نگاه کلی|نقاط قوت و فرصت‌ها|راهکارهای اجرایی|پیشنهادهای اجرایی)\s*(.*)$/);const bullet=line.match(/^(?:[-*•]|\d+[.)])\s+(.+)$/);if(match||plainHeading){flush();closeList();const heading=match?match[1].trim():plainHeading[1];const remainder=match?'':plainHeading[2];if(heading==='راهکارهای اجرایی'||heading==='پیشنهادهای اجرایی'){skipAnalysisRemainder=true;continue;}const h=document.createElement('h4');h.textContent=heading;aiResult.appendChild(h);headingCount++;if(remainder)paragraph.push(remainder);}else if(bullet&&headingCount>=3){flush();if(!list){list=document.createElement('ul');list.className='seo-ai-bullet-list';aiResult.appendChild(list);}const li=document.createElement('li');inline(li,bullet[1],true);list.appendChild(li);}else{closeList();paragraph.push(bullet&&headingCount<3?bullet[1]:line);}}flush();if(!headingCount){const h=document.createElement('h4');h.textContent='نگاه کلی';aiResult.prepend(h);}aiResult.hidden=false;}
    if(actionBox){
     const actions=Array.isArray(aiData.plan?.actions)?aiData.plan.actions.slice(0,4):[];
     actionBox.replaceChildren();
     const heading=document.createElement('h5');
     heading.textContent='پیشنهادهای اجرایی';
     actionBox.appendChild(heading);
     if(actions.length){
      const list=document.createElement('ul');
      actions.forEach((item,index)=>{
       const li=document.createElement('li');
       const number=document.createElement('span');
       number.className='seo-action-icon';
       number.textContent=['۱','۲','۳','۴','۵','۶'][index];
       const copy=document.createElement('span');
       copy.className='seo-action-copy';
       const small=document.createElement('small');
       const sentence=String(item.action||'').replace(/[«»“”"'\\x60]/g,'');
       const keyword=String(item.evidence?.keyword||'').trim();
       const keywordIndex=keyword?sentence.indexOf(keyword):-1;
       if(keywordIndex>=0){
        small.append(document.createTextNode(sentence.slice(0,keywordIndex)));
        const strong=document.createElement('strong');
        strong.className='seo-ai-highlight';
        strong.textContent=keyword;
        small.append(strong,document.createTextNode(sentence.slice(keywordIndex+keyword.length)));
       }else{
        small.textContent=sentence;
       }
       copy.appendChild(small);
       li.append(number,copy);
       list.appendChild(li);
      });
      actionBox.appendChild(list);
     }else{
      const empty=document.createElement('p');
      empty.textContent='در این بازه پیشنهاد اجرایی مشخصی از داده‌های موجود استخراج نشد.';
      actionBox.appendChild(empty);
     }
     actionBox.hidden=false;
    }
    aiOk=true;
   }catch(aiError){
    const aiResult=document.getElementById('gsc-ai-result');
    if(aiResult){aiResult.textContent=aiError.message||'تحلیل هوشمند ناموفق بود.';aiResult.hidden=false;}
   }
   updateProgress(2,aiOk?'success':'error',aiOk?'تحلیل کامل شد':'تحلیل ناموفق');

   if(message)message.textContent=(gscOk&&ga4Ok&&aiOk?'گزارش‌های گوگل کنسول و گوگل آنالیتیکس دریافت و تحلیل شدند.':gscOk&&ga4Ok?'گزارش‌ها دریافت شدند اما تحلیل هوشمند ناموفق بود.':gscOk||ga4Ok?'گزارش یکی از سرویس‌ها ثبت شد؛ سرویس دیگر با خطا مواجه شد.':'دریافت گزارش‌ها ناموفق بود؛ اتصال‌ها را بررسی کنید.')
   const allOk=gscOk&&ga4Ok&&aiOk;
   if(progressBox){
    progressBox.classList.add('is-finished');if(!allOk)progressBox.classList.add('has-errors');
   }
   let archiveSaved=false;
   let completionMessage=allOk?'گزارش‌ها و تحلیل هوشمند دریافت شدند.':'دریافت کامل گزارش‌ها و تحلیل هوشمند ناموفق بود.';
   if(allOk){
    try{
     const html=reportResults?reportResults.outerHTML:'';
     if(!html.includes('id="gsc-report-data"'))throw new Error('نسخه کامل گزارش برای آرشیو آماده نشد.');
     const saveResponse=await fetch('modules/seo-check/save-rendered.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf_token:document.getElementById('gsc-csrf').value,report_html:html,user_id:document.getElementById('seo-report-user-id').value})});
     const saveText=await saveResponse.text();let saveData={};try{saveData=JSON.parse(saveText);}catch(e){}
     if(!saveResponse.ok||!saveData.saved)throw new Error(saveData.error||'ذخیره نسخه کامل گزارش در آرشیو ناموفق بود.');
     archiveSaved=true;
     if(message)message.textContent='گزارش کامل دریافت و با همان ظاهر در آرشیو ذخیره شد.';
    }catch(saveError){
     completionMessage=saveError.message||'ذخیره گزارش در آرشیو ناموفق بود.';
     if(message)message.textContent=completionMessage;
    }
   }else{
    const details=[document.getElementById('ga4-message')?.textContent,document.getElementById('gsc-report-message')?.textContent,document.getElementById('gsc-ai-result')?.textContent].filter(Boolean).join(' — ');
    if(details)completionMessage+=' '+details;
   }
   if(new URLSearchParams(window.location.search).get('auto_report')==='1'){
    window.parent.postMessage({type:'seo-report-ready',success:allOk&&archiveSaved,message:completionMessage},window.location.origin);
   }
  }finally{combined.disabled=false;combined.textContent='ثبت مجدد گزارش ماهانه';}
 });
})();
</script>
<script>
(function(){
 const form=document.querySelector('.seo-checker-form');if(!form)return;
 const type=form.querySelector('[name="gsc_property_type"]'),email=form.querySelector('[name="gsc_google_email"]'),site=form.querySelector('[name="seo_site_url"]');let timer;
 async function save(){const data=new FormData(form);try{const r=await fetch(window.location.href,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body:data});const html=await r.text();if(!r.ok)throw new Error('ذخیره انجام نشد');const doc=new DOMParser().parseFromString(html,'text/html');const source=doc.querySelector('.seo-checker-notice');let target=document.querySelector('.seo-checker-notice');if(source){if(!target){target=document.createElement('div');target.className='seo-checker-notice';form.closest('.seo-checker-page').insertBefore(target,form.closest('.seo-checker-page').children[1]);}target.className=source.className;target.textContent=source.textContent;}else if(target){target.textContent='';}}catch(e){console.error(e);alert('ذخیره خودکار اطلاعات انجام نشد.');}}
 type.addEventListener('change',save);site.addEventListener('change',save);site.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(()=>{if(site.value.trim()===''||site.checkValidity())save();},800);});
 email.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(()=>{if(email.value.trim()===''||email.checkValidity())save();},700);});
 form.addEventListener('submit',e=>{e.preventDefault();save();});
})();
</script>
<script>
(function(){const b=document.getElementById('gsc-load-report');if(!b)return;
const msg=document.getElementById('gsc-report-message')||{set textContent(value){}},box=document.getElementById('gsc-report-data');
const period=document.getElementById('gsc-period');
const n=v=>Number(v||0).toLocaleString('fa-IR',{maximumFractionDigits:0});
const esc=v=>String(v||'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
function decodeEncodedText(value){return String(value||'').replace(/(?:%[0-9a-f۰-۹٠-٩]{2})+/gi,match=>{try{const normalized=match.replace(/[۰-۹]/g,d=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[٠-٩]/g,d=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)));return decodeURIComponent(normalized);}catch(e){return match;}});}
function renderAnalysis(value){const readable=decodeEncodedText(value).replace(/([0-9۰-۹٠-٩]+)[.٫]([0-9۰-۹٠-٩]+)/g,(match,a,b)=>{const digits=s=>s.replace(/[۰-۹]/g,d=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[٠-٩]/g,d=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)));const rounded=Math.round(Number(digits(a)+'.'+digits(b)));return rounded.toLocaleString('fa-IR');});return esc(readable).replace(/^(وضعیت کلی|نکته مهم|پیشنهاد)$/gm,'<strong class="seo-ai-section-title">$1</strong>');}
function formatPersianDate(value){const digits=String(value||'').replace(/[۰-۹]/g,d=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[٠-٩]/g,d=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)));const parts=digits.split(/[\/\-]/).map(Number);if(parts.length!==3||parts.some(v=>!Number.isFinite(v)))return String(value||'');const date=new Date(Date.UTC(parts[0],parts[1]-1,parts[2],12));if(Number.isNaN(date.getTime()))return String(value||'');return new Intl.DateTimeFormat('fa-IR-u-ca-persian',{day:'numeric',month:'long',year:'numeric',timeZone:'UTC'}).format(date);}
function decodedUrl(value){let result=String(value||'');for(let i=0;i<2&&/%[0-9a-f]{2}/i.test(result);i++){try{const decoded=decodeURIComponent(result);if(decoded===result)break;result=decoded;}catch(e){break;}}return result;}
function safeUrl(value){try{const u=new URL(String(value||''),window.location.origin);return /^https?:$/.test(u.protocol)?u.href:'';}catch(e){return '';}}
function pagePath(value){try{const u=new URL(String(value||''),window.location.origin);const path=decodedUrl(u.pathname).replace(/\/+$/,'');return path||u.hostname;}catch(e){return '';}}
window.toggleSeoRows=function(button){const wrap=button.closest('.seo-expandable-table');if(!wrap)return;const open=button.getAttribute('aria-expanded')==='true';wrap.querySelectorAll('[data-expand-row]').forEach(row=>row.hidden=open);button.setAttribute('aria-expanded',open?'false':'true');button.textContent=open?'+':'−';button.title=open?'نمایش ردیف‌های بیشتر':'بستن ردیف‌های اضافی';};
document.addEventListener('click',event=>{const button=event.target.closest('.seo-expand-rows');if(button)window.toggleSeoRows(button);});
function table(rows,label){if(!rows||!rows.length)return '<p class="seo-checker-muted">داده‌ای وجود ندارد.</p>';const first=label==='صفحه'?'صفحات برتر دیده شده در گوگل':'کلمات سرچ‌شده توسط کاربران';rows=rows.slice(0,35);const body=rows.map((r,index)=>{const value=r.keys&&r.keys[0]||'';const href=label==='صفحه'?safeUrl(value):'';const display=esc(href?(r.pageTitle||pagePath(value)):value);const link=href?'<a href="'+esc(href)+'" target="_blank" rel="noopener noreferrer" style="display:inline-flex;align-items:center;gap:6px;direction:rtl;text-decoration:none"><span dir="ltr">'+display+'</span></a>':display;return '<tr'+(index>=10?' data-expand-row hidden':'')+'><td dir="auto">'+link+'</td><td>'+n(r.clicks)+'</td><td>'+n(r.impressions)+'</td><td>'+n(Math.round(Number(r.ctr||0)*100))+'٪</td><td>'+n(r.position)+'</td></tr>';}).join('');return '<div class="seo-expandable-table"><div class="seo-checker-table-wrap"><table class="seo-checker-table"><thead><tr><th>'+first+'</th><th>تعداد بازدید</th><th>نمایش در گوگل</th><th>درصد کلیک</th><th> رتبه گوگل</th></tr></thead><tbody>'+body+'</tbody></table></div>'+(rows.length>10?'<button type="button" class="seo-expand-rows" aria-expanded="false">+</button>':'')+'</div>';}
async function runGscReport(){b.disabled=true;b.textContent='در حال دریافت...';msg.textContent='در حال دریافت اطلاعات از گوگل...';box.hidden=true;if(period)period.hidden=true;
try{const body=new URLSearchParams({csrf_token:document.getElementById('gsc-csrf').value,user_id:document.getElementById('seo-report-user-id').value});const res=await fetch('gsc-report.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body});const d=await res.json();if(!res.ok)throw new Error(d.error||'دریافت گزارش ناموفق بود.');latestReport=d;window.latestGscReport=d;
document.getElementById('gsc-clicks').textContent=n(d.totals.clicks);document.getElementById('gsc-impressions').textContent=n(d.totals.impressions);document.getElementById('gsc-ctr').textContent=n(Math.round(Number(d.totals.ctr||0)))+'٪';document.getElementById('gsc-position').textContent=n(d.totals.position);const ctr=Number(d.totals.ctr||0),position=Number(d.totals.position||0);const setMetric=(id,state,label)=>{const el=document.getElementById(id);el.classList.remove('is-good','is-warning','is-bad','is-info');el.classList.add(state);document.getElementById(id.replace('-card','-status')).textContent=label;};setMetric('gsc-ctr-card',ctr>=4?'is-good':ctr>=2?'is-warning':'is-bad','نمایش‌هایی که به کلیک منجر شدند');setMetric('gsc-position-card',position>0&&position<=10?'is-good':position<=20&&position>0?'is-warning':'is-bad','عدد کمتر یعنی رتبه بهتر در گوگل');const submittedPages=(d.sitemaps||[]).reduce((total,s)=>total+(s.contents||[]).reduce((sum,x)=>sum+Number(x.submitted||0),0),0);document.getElementById('gsc-period').innerHTML='<span class="seo-period-icon">◷</span><span class="seo-period-copy"><small>بازه زمانی این گزارش</small><strong>'+esc(formatPersianDate(d.period.start))+' <i>تا</i> '+esc(formatPersianDate(d.period.end))+'</strong></span>';
document.getElementById('gsc-pages').innerHTML=table(d.pages,'صفحه');document.getElementById('gsc-queries').innerHTML=table(d.queries,'عبارت');

box.hidden=false;if(period)period.hidden=false;msg.textContent='گزارش مستقیم گوگل با موفقیت دریافت و ذخیره شد.';return true;
}catch(e){msg.textContent=e.message||'خطا در دریافت گزارش.';return false;}finally{b.disabled=false;b.textContent='دریافت مجدد گزارش';}}
 b.addEventListener('click',runGscReport);window.runGscReport=runGscReport;

})();
(function(){
 const propertiesButton=document.getElementById('ga4-load-properties'),reportButton=document.getElementById('ga4-load-report'),select=document.getElementById('ga4-property'),message=document.getElementById('ga4-message')||{set textContent(value){}},dataBox=document.getElementById('ga4-data');
 if(!propertiesButton||!reportButton)return;
 const csrf=document.getElementById('gsc-csrf')?.value||'';
 const labels={totalUsers:'کل کاربران',activeUsers:'کاربران فعال',newUsers:'کاربران جدید',sessions:'تعداد ورود',engagementRate:'نرخ تعامل',bounceRate:'خروج سریع',screenPageViews:'بازدید صفحات',keyEvents:'رویدادهای کلیدی',userEngagementDuration:'مدت تعامل کاربران (ثانیه)',totalRevenue:'درآمد',sessionDefaultChannelGroup:'منابع ورودی بازدیدکنندگان',sessionSourceMedium:'لینک‌های خارجی به سایت',city:'شهرهای بازدیدکنندگان'};
 const groups={browsers:'مرورگرهای بازدیدکنندگان',operating_systems:'سیستم‌عامل‌های بازدیدکنندگان'};
 const osNames={'Windows':'ویندوز','Macintosh':'مک','macOS':'مک','Android':'اندروید','iOS':'آی‌او‌اس','Linux':'لینوکس','Chrome OS':'کروم‌اواس','(not set)':'نامشخص'};
 const cityNames={'Tehran':'تهران','Mashhad':'مشهد','Isfahan':'اصفهان','Shiraz':'شیراز','Tabriz':'تبریز','Karaj':'کرج','Qom':'قم','Ahvaz':'اهواز','Urmia':'ارومیه','Kerman':'کرمان','Yazd':'یزد','Rasht':'رشت','Sari':'ساری','Berlin':'برلین','Munich':'مونیخ','Hamburg':'هامبورگ','Frankfurt':'فرانکفورت','Paris':'پاریس','London':'لندن','New York':'نیویورک','Los Angeles':'لس‌آنجلس','Toronto':'تورنتو','Vancouver':'ونکوور','Istanbul':'استانبول','Dubai':'دبی','Abu Dhabi':'ابوظبی','Doha':'دوحه','Riyadh':'ریاض','Tokyo':'توکیو','Seoul':'سئول','Singapore':'سنگاپور','Barcelona':'بارسلونا','Madrid':'مادرید','Rome':'رم','Amsterdam':'آمستردام','Vienna':'وین','Zurich':'زوریخ','Stockholm':'استکهلم','Moscow':'مسکو','Baku':'باکو','Yerevan':'ایروان','Tbilisi':'تفلیس','(not set)':'نامشخص'};
 const channelNames={'Organic Search':'جستجوی طبیعی','Direct':'ورود مستقیم','Referral':'ورود از وبسایت‌ها','Organic Social':'شبکه‌های اجتماعی','Paid Search':'جستجوی پولی','Cross-network':'تبلیغات چندشبکه‌ای','Display':'تبلیغات نمایشی','Email':'ایمیل','Affiliates':'همکاری در فروش','Organic Shopping':'خرید طبیعی','Paid Social':'شبکه‌های اجتماعی پولی','Paid Video':'ویدئوی پولی','Organic Video':'ویدئوی طبیعی','SMS':'پیامک','Audio':'تبلیغات صوتی','Mobile Push Notifications':'اعلان‌های موبایل','Unassigned':'منبع نامشخص','(not set)':'منبع نامشخص','AI Assistant':'ابزارهای هوش مصنوعی'};
 const sourceMediumNames={'google / organic':'گوگل','(direct) / (none)':'ورود مستقیم','bing / organic':'بینگ','(not set)':'منبع نامشخص','ig / social':'اینستاگرام','alikave.ir / referral':'سایت alikave.ir','chatgpt.com / ai-assistant':'چت‌جی‌پی‌تی','t.co / referral':'ایکس','twitter / social':'ایکس','twitter.com / referral':'ایکس','x / social':'ایکس','x.com / referral':'ایکس'};
 const localizedValue=(key,value)=>key==='operatingSystem'?(osNames[value]||value):key==='city'?(cityNames[value]||value):key==='sessionDefaultChannelGroup'?(channelNames[value]||value):key==='sessionSourceMedium'?(sourceMediumNames[String(value||'').trim().toLowerCase()]||value):value;
 const n=v=>Number(v||0).toLocaleString('fa-IR',{maximumFractionDigits:2});
 const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
 let reportProgress=null,reportRequestCount=0;async function request(action,extra={}){const body=new URLSearchParams({csrf_token:csrf,user_id:document.getElementById('seo-report-user-id').value,action,...extra});const response=await fetch('ga4-report.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body});const result=await response.json();if(!response.ok)throw new Error(result.error||'دریافت اطلاعات آنالیتیکس ناموفق بود.');if(action==='report'&&reportProgress)reportProgress(++reportRequestCount,10);return result;}
 function renderProperties(result,fromCache=false){const props=Array.isArray(result.properties)?result.properties:[];const selected=String(result.selected_property||'');select.innerHTML='<option value="">انتخاب شناسه آنالیتیکس</option>'+props.map(p=>'<option value="'+esc(p.id)+'">'+esc(p.displayName)+' — '+esc(p.account)+' ('+esc(p.id)+')</option>').join('');if(selected&&props.some(p=>String(p.id)===selected))select.value=selected;reportButton.disabled=!select.value;message.textContent=props.length?(fromCache?'فهرست ذخیره‌شده بازیابی شد. شناسه سایت انتخاب شده است.':'تعداد '+n(props.length)+' شناسه پیدا شد.'):'در این حساب گوگل آنالیتیکس قابل دسترسی پیدا نشد.';}
 async function loadCachedProperties(){try{const result=await request('properties_cached');renderProperties(result,true);}catch(e){message.textContent='فهرست ذخیره‌شده در دسترس نیست؛ برای دریافت دوباره کلیک کنید.';}}
 propertiesButton.addEventListener('click',async()=>{propertiesButton.disabled=true;message.textContent='در حال به‌روزرسانی فهرست حساب‌ها و شناسه‌های GA4...';try{const result=await request('properties');renderProperties(result,false);}catch(e){message.textContent=e.message;}finally{propertiesButton.disabled=false;}});
 select.addEventListener('change',async()=>{reportButton.disabled=!select.value;if(!select.value)return;try{await request('save_selection',{property_id:select.value});}catch(e){message.textContent=e.message;reportButton.disabled=true;}});
 const autoReportMode=new URLSearchParams(window.location.search).get('auto_report')==='1';
 if(autoReportMode){
  (async()=>{
   const combinedButton=document.getElementById('seo-run-combined-report');
   if(!combinedButton||combinedButton.disabled){window.parent.postMessage({type:'seo-report-ready',success:false,message:'اتصال گوگل سرچ کنسول فعال نیست.'},window.location.origin);return;}
   await loadCachedProperties();
   if(!select.value){window.parent.postMessage({type:'seo-report-ready',success:false,message:'شناسه گوگل آنالیتیکس انتخاب نشده است؛ ابتدا آن را در بخش اتصالات انتخاب کنید.'},window.location.origin);return;}
   setTimeout(()=>combinedButton.click(),350);
  })();
 }else{loadCachedProperties();}
 async function runGa4Report(onProgress=null){reportProgress=typeof onProgress==='function'?onProgress:null;reportRequestCount=0;if(!select.value){message.textContent='ابتدا در تب اتصالات، شناسه آنالیتیکس را انتخاب کنید.';return false;}reportButton.disabled=true;message.textContent='در حال دریافت گزارش‌های GA4...';dataBox.hidden=true;try{const result=await request('report',{property_id:select.value});window.latestGa4Report=result;const summary=result.summary||{};const percentMetrics=['engagementRate','bounceRate'];const formatDate=value=>{const s=String(value||'');if(!/^\\d{8}$/.test(s))return s;const d=new Date(Date.UTC(Number(s.slice(0,4)),Number(s.slice(4,6))-1,Number(s.slice(6,8)),12));return new Intl.DateTimeFormat('fa-IR-u-ca-persian',{year:'numeric',month:'2-digit',day:'2-digit',timeZone:'UTC'}).format(d);};const formatMetric=(key,value)=>percentMetrics.includes(key)?Math.round(Number(value)*100).toLocaleString('fa-IR')+'٪':key==='date'?formatDate(value):n(value);document.getElementById('ga4-summary').innerHTML=Object.keys(labels).filter(k=>!['activeUsers','totalRevenue','keyEvents','engagementRate'].includes(k)&&summary[k]!==undefined).map(k=>'<div class="seo-metric-card is-info"><small>'+labels[k]+'</small><strong>'+formatMetric(k,summary[k])+'</strong></div>').join('');const sharedRowKeys=['channels','sources','browsers','cities'];const availableRowCounts=sharedRowKeys.filter(key=>result.reports&&result.reports[key]).map(key=>{let rows=result.reports[key].rows||[];if(key==='cities')rows=rows.filter(row=>{const city=String(row.city||'').trim();return city!==''&&!['(not set)','not set','unknown','نامشخص','undefined','null'].includes(city.toLowerCase());});return Math.min(6,rows.length);});const sharedRowLimit=availableRowCounts.length?Math.min(...availableRowCounts):6;const tables=document.getElementById('ga4-tables');tables.innerHTML=Object.entries(result.reports||{}).map(([key,group])=>{let rows=group.rows||[];if(key==='daily'||key==='events'||key==='landing_pages')return '';if(key==='cities')rows=rows.filter(row=>{const city=String(row.city||'').trim();return city!==''&&!['(not set)','not set','unknown','نامشخص','undefined','null'].includes(city.toLowerCase());}).sort((a,b)=>Number(b.totalUsers||0)-Number(a.totalUsers||0));if(!rows.length)return '<div>'+(groups[key]?'<h4>'+groups[key]+'</h4>':'')+'<p class="seo-checker-muted">'+(group.error?'خطا: '+esc(group.error):'داده‌ای برنگشت.')+'</p></div>';let cols=Object.keys(rows[0]).filter(col=>!['keyEvents','totalRevenue','pagePath','pageTitle','landingPage','engagedSessions'].includes(col)&&!(['cities','sources','channels'].includes(key)&&col==='sessions'));const tableClass=['channels','sources'].includes(key)?'ga4-half-table':['browsers','cities'].includes(key)?'ga4-half-table ga4-location-browser-table':'';if(key==='operating_systems'){const osRows=[...rows].sort((a,b)=>Number(b.totalUsers||0)-Number(a.totalUsers||0)).slice(0,4);const maxUsers=Math.max(1,...osRows.map(row=>Number(row.totalUsers||0)));const osColors=['#22a06b','#e6b422','#ed8b32','#df5555'];return '<div><div class="ga4-os-list">'+osRows.map((row,index)=>{const users=Number(row.totalUsers||0);const width=Math.max(0,Math.min(100,users/maxUsers*100));return '<div class="ga4-os-item"><div class="ga4-os-heading"><strong>'+esc(osNames[row.operatingSystem]||row.operatingSystem||'نامشخص')+'</strong><span>'+n(users)+' کاربر</span></div><div class="ga4-os-track"><span class="ga4-os-fill" style="width:'+width+'%;background:'+osColors[index]+'"></span></div></div>';}).join('')+'</div></div>';} if(key==='browsers')cols=['totalUsers'];if(key==='sources')cols=cols.filter(col=>col!=='sessions');const pageHeader=key==='landing_pages'?'<th>مسیرهای ورود بازدیدکنندگان</th>':key==='browsers'?'<th>مرورگرهای بازدیدکنندگان</th>':'';return '<div class="seo-expandable-table '+tableClass+'">'+(['landing_pages','sources','cities','channels','browsers'].includes(key)||!groups[key]?'':'<h4>'+groups[key]+'</h4>')+(['channels','landing_pages','sources','cities','browsers'].includes(key)?'':'<p class="seo-checker-muted">نمایش '+n(rows.length)+' ردیف از '+n(group.rowCount||rows.length)+' ردیف</p>')+'<div class="seo-checker-table-wrap"><table class="seo-checker-table"><thead><tr>'+pageHeader+cols.map(col=>'<th>'+esc(col==='totalUsers'?'تعداد کاربران':(labels[col]||col))+'</th>').join('')+'</tr></thead><tbody>'+rows.slice(0,35).map((row,rowIndex)=>'<tr'+(rowIndex<(['channels','sources','browsers','cities'].includes(key)?sharedRowLimit:100)?'':' data-expand-row hidden')+'>'+(key==='landing_pages'?(()=>{let href='';try{const base=new URL(data.site_url),target=new URL(row.landingPage||'/',base);if(/^https?:$/.test(target.protocol)&&target.origin===base.origin)href=target.href;}catch(e){}const title=esc(row.pageHeading||row.pageTitle||'بدون عنوان');return '<td dir="auto">'+(href?'<a href="'+esc(href)+'" target="_blank" rel="noopener noreferrer">'+title+'</a>':title)+'</td>';})():key==='browsers'?'<td dir="auto">'+esc(({'Chrome':'کروم','Safari':'سافاری','Samsung Internet':'سامسونگ اینترنت','Firefox':'فایرفاکس','Edge':'اج','Opera':'اپرا','Android Webview':'مرورگر داخلی اندروید','Safari (in-app)':'سافاری داخل برنامه','YaBrowser':'یاندکس','(not set)':'نامشخص'})[row.browser]||row.browser||'نامشخص')+'</td>':'')+cols.map(col=>'<td dir="auto">'+esc(typeof row[col]==='number'?formatMetric(col,row[col]):col==='date'?formatDate(row[col]):localizedValue(col,row[col]))+'</td>').join('')+'</tr>').join('')+'</tbody></table></div>'+((['channels','sources','browsers','cities'].includes(key)?Math.min(sharedRowLimit,rows.length):Math.min(100,rows.length))<Math.min(35,rows.length)?'<button type="button" class="seo-expand-rows" aria-expanded="false">+</button>':'')+'</div>';}).join('');const pairedTables=[...tables.querySelectorAll(':scope > .ga4-half-table:not(.ga4-location-browser-table)')];if(pairedTables.length===2){const pairWrap=document.createElement('div');pairWrap.className='ga4-two-column-tables';pairedTables[0].before(pairWrap);pairedTables.forEach(table=>pairWrap.appendChild(table));}const locationTables=[...tables.querySelectorAll(':scope > .ga4-location-browser-table')];if(locationTables.length===2){locationTables.sort((a,b)=>a.querySelector('h4')?.textContent.includes('مرورگر')?-1:1);const locationWrap=document.createElement('div');locationWrap.className='ga4-two-column-tables';locationTables[0].before(locationWrap);locationTables.forEach(table=>locationWrap.appendChild(table));}dataBox.hidden=false;message.textContent='گزارش GA4 با موفقیت دریافت و ذخیره شد.';return true;}catch(e){window.ga4ReportError=String(e&&e.message||'خطای نامشخص در دریافت آنالیتیکس');message.textContent=window.ga4ReportError;return false;}finally{reportProgress=null;reportButton.disabled=!select.value;}}
 reportButton.addEventListener('click',runGa4Report);window.runGa4Report=runGa4Report;
})();
</script>
</section>
