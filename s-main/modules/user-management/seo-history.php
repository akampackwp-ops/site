<?php
declare(strict_types=1);
if (!$pdo instanceof PDO) { echo '<section class="panel"><p class="notice">اتصال دیتابیس برقرار نیست.</p></section>'; return; }
require_once APP_ROOT . '/app/auth.php';
require_once APP_ROOT . '/app/security.php';
require_once APP_ROOT . '/app/seo_report_html.php';
auth_ensure_schema($pdo);
$current=auth_current_user($pdo);
if(!$current){http_response_code(403);echo '<section class="panel"><p class="notice">ابتدا وارد حساب کاربری شوید.</p></section>';return;}
$isAdmin=($current['role']??'')==='admin';
$userId=$isAdmin?filter_var($_GET['user_id']??null,FILTER_VALIDATE_INT):(int)$current['id'];
if(!$userId){echo '<section class="panel"><p class="notice">شناسه کاربر معتبر نیست.</p></section>';return;}
$userStmt=$pdo->prepare("SELECT id,name,email FROM users WHERE id=:id AND role='user' LIMIT 1");
$userStmt->execute(['id'=>$userId]);$customer=$userStmt->fetch(PDO::FETCH_ASSOC);
if(!$customer||(!$isAdmin&&(int)$customer['id']!==(int)$current['id'])){http_response_code(403);echo '<section class="panel"><p class="notice">دسترسی مجاز نیست.</p></section>';return;}
$pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (setting_key VARCHAR(100) NOT NULL PRIMARY KEY,setting_value MEDIUMTEXT NOT NULL,updated_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS user_content_preferences (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,preference_key VARCHAR(100) NOT NULL,preference_value MEDIUMTEXT NOT NULL DEFAULT '',updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_user_content_preference(user_id,preference_key),KEY idx_user_content_preferences_key(preference_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$legacyStatsSetting=$pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key='use_seo_stats_in_content' LIMIT 1");$legacyStatsSetting->execute();$legacyStatsDefault=(string)$legacyStatsSetting->fetchColumn()==='1'?'1':'0';
$initStats=$pdo->prepare("INSERT IGNORE INTO user_content_preferences(user_id,preference_key,preference_value) VALUES(:uid,'use_seo_stats_in_content',:value)");$initStats->execute(['uid'=>$userId,'value'=>$legacyStatsDefault]);
$statsPreference=$pdo->prepare("SELECT preference_value FROM user_content_preferences WHERE user_id=:uid AND preference_key='use_seo_stats_in_content' LIMIT 1");$statsPreference->execute(['uid'=>$userId]);$useSeoStats=(string)$statsPreference->fetchColumn()==='1';
$statsMessage='';$statsError='';
if(($_SERVER['REQUEST_METHOD']??'')==='POST'&&($_POST['action']??'')==='toggle_seo_stats'){
 $token=isset($_POST['csrf_token'])&&is_string($_POST['csrf_token'])?$_POST['csrf_token']:null;
 if(!csrf_is_valid($token)){$statsError='درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید.';}
 else{$requested=(string)($_POST['enabled']??'0')==='1'?'1':'0';$saveStats=$pdo->prepare("INSERT INTO user_content_preferences(user_id,preference_key,preference_value) VALUES(:uid,'use_seo_stats_in_content',:value) ON DUPLICATE KEY UPDATE preference_value=VALUES(preference_value),updated_at=NOW()");$saveStats->execute(['uid'=>$userId,'value'=>$requested]);$useSeoStats=$requested==='1';$statsMessage=$useSeoStats?'استفاده از آمار گوگل برای این کاربر فعال شد.':'استفاده از آمار گوگل برای این کاربر غیرفعال شد.';}
}
$history=[];$totalHistory=0;$page=max(1,(int)($_GET['page']??1));$perPage=5;$offset=($page-1)*$perPage;$historyError='';$dateFrom=(string)($_GET['date_from']??'');$dateTo=(string)($_GET['date_to']??'');$datePattern='/^\d{4}-\d{2}-\d{2}$/';if($dateFrom!==''&&!preg_match($datePattern,$dateFrom))$dateFrom='';if($dateTo!==''&&!preg_match($datePattern,$dateTo))$dateTo='';if($dateFrom!==''&&$dateTo!==''&&$dateFrom>$dateTo){$tmp=$dateFrom;$dateFrom=$dateTo;$dateTo=$tmp;}$filterSql='';$filterParams=['uid'=>$userId];if($dateFrom!==''){$filterSql.=' AND DATE(created_at)>=:date_from';$filterParams['date_from']=$dateFrom;}if($dateTo!==''){$filterSql.=' AND DATE(created_at)<=:date_to';$filterParams['date_to']=$dateTo;}
try{
 $pdo->exec("CREATE TABLE IF NOT EXISTS user_seo_analysis_history (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,site_url VARCHAR(500) NOT NULL DEFAULT '',
  period_start DATE NULL,period_end DATE NULL,report_data LONGTEXT NOT NULL,analysis_text LONGTEXT NOT NULL,
  model VARCHAR(100) NOT NULL DEFAULT '',created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY(id),KEY idx_user_seo_history(user_id,created_at),
  CONSTRAINT fk_user_seo_history_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 // Permanently remove all but the five newest reports for this user, including legacy records.
 $cleanup=$pdo->prepare('DELETE FROM user_seo_analysis_history WHERE user_id=:uid AND id NOT IN (SELECT id FROM (SELECT id FROM user_seo_analysis_history WHERE user_id=:keep_uid ORDER BY created_at DESC,id DESC LIMIT 5) AS retained_reports)');
 $cleanup->execute(['uid'=>$userId,'keep_uid'=>$userId]);
 $count=$pdo->prepare('SELECT COUNT(*) FROM user_seo_analysis_history WHERE user_id=:uid'.$filterSql);
 $count->execute($filterParams);$totalHistory=(int)$count->fetchColumn();
 $pagesTotal=max(1,(int)ceil($totalHistory/$perPage));$page=min($page,$pagesTotal);$offset=($page-1)*$perPage;
 $stmt=$pdo->prepare('SELECT * FROM user_seo_analysis_history WHERE user_id=:uid'.$filterSql.' ORDER BY created_at DESC,id DESC LIMIT :limit OFFSET :offset');
 foreach($filterParams as $key=>$value){$stmt->bindValue(':'.$key,$value,$key==='uid'?PDO::PARAM_INT:PDO::PARAM_STR);}$stmt->bindValue(':limit',$perPage,PDO::PARAM_INT);$stmt->bindValue(':offset',$offset,PDO::PARAM_INT);$stmt->execute();$history=$stmt->fetchAll(PDO::FETCH_ASSOC);
}catch(Throwable $e){error_log('[Admin SEO history] '.$e->getMessage());$historyError='بارگذاری آرشیو با خطا مواجه شد. لطفاً بعداً دوباره تلاش کنید.';}
if(!$historyError && ($_GET['export']??'')==='csv'){
 try{
  $exportStmt=$pdo->prepare('SELECT created_at,site_url,period_start,period_end,report_data,analysis_text,model FROM user_seo_analysis_history WHERE user_id=:uid'.$filterSql.' ORDER BY created_at DESC,id DESC');
  foreach($filterParams as $key=>$value){$exportStmt->bindValue(':'.$key,$value,$key==='uid'?PDO::PARAM_INT:PDO::PARAM_STR);}
  $exportStmt->execute();
  if(ob_get_length())ob_end_clean();
  header('Content-Type: text/csv; charset=UTF-8');
  header('Content-Disposition: attachment; filename="seo-analysis-history-'.$userId.'.csv"');
  header('Cache-Control: no-store, no-cache, must-revalidate');
  echo "\\xEF\\xBB\\xBF";
  $out=fopen('php://output','w');
  fputcsv($out,['تاریخ ثبت','آدرس سایت','شروع بازه','پایان بازه','تعداد بازدید','نمایش در گوگل','نرخ کلیک','جایگاه در گوگل','تحلیل هوشمند','مدل']);
  while($row=$exportStmt->fetch(PDO::FETCH_ASSOC)){
   $data=json_decode((string)$row['report_data'],true);$totals=is_array($data)?($data['totals']??[]):[];
   $cells=[$row['created_at'],$row['site_url'],$row['period_start'],$row['period_end'],$totals['clicks']??'',$totals['impressions']??'',$totals['ctr']??'',$totals['position']??'',$row['analysis_text'],$row['model']];
   foreach($cells as &$cell){$cell=(string)$cell;if($cell!=='' && preg_match('/^[=+@\\-\\t\\r]/',$cell))$cell="'".$cell;}unset($cell);
   fputcsv($out,$cells);
  }
  fclose($out);exit;
 }catch(Throwable $e){error_log('[Admin SEO export] '.$e->getMessage());http_response_code(500);exit('خطا در تهیه خروجی آرشیو.');}
}
?>
<section class="panel">
 <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
  <div><h2>آرشیو تحلیل‌های سئو</h2><p><?= $isAdmin?e((string)$customer['name']).' — '.e((string)$customer['email']):'گزارش‌های کامل سایت شما' ?></p></div>
  <a class="button-small" href="index.php?module=<?= $isAdmin?'user-management':'seo-check' ?>"><?= $isAdmin?'بازگشت به مدیریت کاربران':'بازگشت به بررسی سئو' ?></a>
 </div>
 <?php if($statsMessage!==''):?><div class="success"><?=e($statsMessage)?></div><?php endif;?>
 <?php if($statsError!==''):?><div class="notice"><?=e($statsError)?></div><?php endif;?>
 <div class="seo-stats-control" style="display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;padding:14px 16px;margin:14px 0;border:1px solid var(--border-color,#ddd);border-radius:12px">
  <div><strong>استفاده از آمار در تحلیل محتوا</strong><p style="margin:5px 0 0">در حالت خاموش، آمار گوگل در انتخاب تیترها و تولید محتوای این کاربر دخالت داده نمی‌شود.</p></div>
  <form class="wp-media-usage-control seo-stats-switch-control" method="post" style="margin:0">
   <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
   <input type="hidden" name="action" value="toggle_seo_stats">
   <input type="hidden" name="enabled" value="<?=$useSeoStats?'1':'0'?>">
   <label class="wp-media-switch" title="فعال یا غیرفعال‌کردن استفاده از آمار گوگل برای این کاربر">
    <input type="checkbox" <?=$useSeoStats?'checked':''?> onchange="this.form.querySelector('[name=enabled]').value=this.checked?'1':'0';this.form.submit();">
    <span class="wp-media-switch-track"></span>
   </label>
   <strong><?=$useSeoStats?'فعال':'فعلاً غیرفعال'?></strong>
  </form>
 </div>
 <?php if($historyError!==''):?><p class="notice"><?=e($historyError)?></p><?php elseif(!$history):?><p class="notice">هنوز تحلیلی برای این کاربر ثبت نشده است. تحلیل‌های بعدی به‌صورت خودکار در این آرشیو ذخیره می‌شوند.</p><?php else:?>
 <?php foreach($history as $item):$report=json_decode((string)$item['report_data'],true);$safeArchivedHtml=!empty($item['report_html'])?seo_report_sanitize_html((string)$item['report_html']):null;$totals=is_array($report)?($report['totals']??[]):[];$pages=is_array($report)?($report['pages']??[]):[];$queries=is_array($report)?($report['queries']??[]):[];$ctrValue=is_numeric($totals['ctr']??null)?(float)$totals['ctr']*100:null;$reportEnd=(string)($item['period_end']??'');$reportLabel='گزارش';if(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$reportEnd,$dateParts)&&function_exists('app_gregorian_to_jalali')){[$jy,$jm,$jd]=app_gregorian_to_jalali((int)$dateParts[1],(int)$dateParts[2],(int)$dateParts[3]);$monthNames=[1=>'فروردین',2=>'اردیبهشت',3=>'خرداد',4=>'تیر',5=>'مرداد',6=>'شهریور',7=>'مهر',8=>'آبان',9=>'آذر',10=>'دی',11=>'بهمن',12=>'اسفند'];$reportLabel='گزارش '.app_persian_digits((string)$jd).' '.($monthNames[$jm]??'');}?>
 <details style="margin:14px 0;padding:14px;border:1px solid var(--border-color,#ddd);border-radius:12px">
  <summary style="cursor:pointer;font-weight:700"><?=e($reportLabel)?></summary>
  <div class="seo-history-export-toolbar" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
   <button type="button" class="seo-history-export-pdf">دریافت PDF</button>
   <button type="button" class="seo-history-export-png">دریافت PNG کامل</button>
  </div>
  <div class="seo-history-export-target" style="margin-top:14px">
   <?php if(is_string($safeArchivedHtml)): ?>
   <div class="seo-checker-page seo-history-report-shell">
    <section id="seo-reports-panel" class="seo-checker-tab-panel" role="tabpanel" aria-labelledby="seo-tab-reports">
     <div class="seo-checker-section seo-checker-report">
      <?= $safeArchivedHtml ?>
     </div>
    </section>
   </div>
   <?php else: ?>
   <div class="seo-checker-metrics">
    <div class="seo-metric-card is-info"><small>تعداد بازدید</small><strong><?=e((string)($totals['clicks']??'۰'))?></strong></div>
    <div class="seo-metric-card is-info"><small>نمایش در گوگل</small><strong><?=e((string)($totals['impressions']??'۰'))?></strong></div>
    <div class="seo-metric-card is-warning"><small>نرخ کلیک</small><strong><?=e((string)round((float)($totals['ctr']??0)))?>٪</strong></div>
    <div class="seo-metric-card is-warning"><small>جایگاه در گوگل</small><strong><?=e((string)($totals['position']??'۰'))?></strong></div>
   </div>
   <p class="seo-checker-period">بازه گزارش: <?=e((string)($report['period']['start']??$item['period_start']??''))?> تا <?=e((string)($report['period']['end']??$item['period_end']??''))?></p>
   <div class="seo-checker-data-grid">
    <div><h4>صفحات برتر سایت</h4><p class="seo-checker-table-guide">صفحه‌هایی که در نتایج گوگل نمایش داده شده‌اند.</p>
     <div class="seo-checker-table-wrap"><table class="seo-checker-table"><thead><tr><th>آدرس صفحه</th><th>کلیک</th><th>نمایش</th><th>نرخ کلیک</th><th>رتبه</th></tr></thead><tbody>
     <?php foreach(array_slice($pages,0,10) as $row):$rowKey=(string)($row['keys'][0]??$row['key']??'');?><tr><td dir="auto"><?=e($rowKey)?></td><td><?=e((string)($row['clicks']??0))?></td><td><?=e((string)($row['impressions']??0))?></td><td><?=e((string)round((float)($row['ctr']??0)*(isset($row['keys'])?100:1),0))?>٪</td><td><?=e((string)($row['position']??0))?></td></tr><?php endforeach;?>
     </tbody></table></div>
    </div>
    <div><h4>عبارت‌هایی که کاربران جست‌وجو کرده‌اند</h4><p class="seo-checker-table-guide">عبارت‌هایی که سایت با آن‌ها در گوگل دیده شده است.</p>
     <div class="seo-checker-table-wrap"><table class="seo-checker-table"><thead><tr><th>عبارت جست‌وجو</th><th>کلیک</th><th>نمایش</th><th>نرخ کلیک</th><th>رتبه</th></tr></thead><tbody>
     <?php foreach(array_slice($queries,0,10) as $row):$rowKey=(string)($row['keys'][0]??$row['key']??'');?><tr><td dir="auto"><?=e($rowKey)?></td><td><?=e((string)($row['clicks']??0))?></td><td><?=e((string)($row['impressions']??0))?></td><td><?=e((string)round((float)($row['ctr']??0)*(isset($row['keys'])?100:1),2))?>٪</td><td><?=e((string)($row['position']??0))?></td></tr><?php endforeach;?>
     </tbody></table></div>
    </div>
    <div><h4>نقشه‌های سایت (Sitemap)</h4><p class="seo-checker-table-guide">وضعیت نقشه‌های سایت ثبت‌شده در گوگل.</p>
     <?php $sitemaps=$report['sitemaps']??[];if($sitemaps):?><ul class="seo-checker-sitemap-list"><?php foreach($sitemaps as $sm):?><li><b dir="auto"><?=e((string)($sm['path']??''))?></b><span><?=!empty($sm['isPending'])?'در انتظار':((int)($sm['errors']??0)>0?'دارای '.(int)$sm['errors'].' خطا':'ثبت‌شده')?></span></li><?php endforeach;?></ul><?php else:?><p class="seo-checker-muted">Sitemap ثبت‌شده‌ای پیدا نشد.</p><?php endif;?>
    </div>
   </div>
   <section class="seo-ai-panel"><h4 class="seo-ai-heading">تحلیل هوشمند</h4><div class="seo-ai-result" style="white-space:pre-wrap"><?=e((string)($report['analysis']??$item['analysis_text']))?></div>
    <?php $actions=$report['plan']['actions']??$report['opportunity_actions']??[];?><div class="seo-action-plan"><div class="seo-action-title"><span>✦</span><div><h5>پیشنهادهای اجرایی</h5><small>اقدام‌های پیشنهادی بر اساس همین گزارش</small></div></div>
     <?php if($actions):?><ul><?php foreach(array_slice($actions,0,3) as $i=>$action):?><li><span class="seo-action-icon"><?=['✦','↗','✓'][$i]?></span><span class="seo-action-copy"><strong>اقدام <?=$i+1?></strong><small><?=e((string)($action['action']??''))?></small></span></li><?php endforeach;?></ul><?php else:?><p>برای این گزارش اقدام پیشنهادی ثبت نشده است.</p><?php endif;?>
    </div>
   </section>
   <?php endif; ?>

  </div>
 </details>
 <?php endforeach;?>
 <?php $pagesTotal=max(1,(int)ceil($totalHistory/$perPage));if($pagesTotal>1):?>
 <nav class="seo-history-pagination" aria-label="صفحه‌های آرشیو" style="display:flex;justify-content:center;align-items:center;gap:8px;flex-wrap:wrap;margin-top:18px">
  <?php if($page>1):?><a class="button-small" href="index.php?module=seo-analysis-history&amp;user_id=<?=$userId?>&amp;date_from=<?=rawurlencode($dateFrom)?>&amp;date_to=<?=rawurlencode($dateTo)?>&amp;page=<?=$page-1?>">قبلی</a><?php endif;?>
  <span>صفحه <?=e((string)$page)?> از <?=e((string)$pagesTotal)?></span>
  <?php if($page<$pagesTotal):?><a class="button-small" href="index.php?module=seo-analysis-history&amp;user_id=<?=$userId?>&amp;date_from=<?=rawurlencode($dateFrom)?>&amp;date_to=<?=rawurlencode($dateTo)?>&amp;page=<?=$page+1?>">بعدی</a><?php endif;?>
 </nav>
 <?php endif;?>
 <?php endif;?>
<script>
(function(){
 if(window.__seoHistoryExpandReady)return;
 window.__seoHistoryExpandReady=true;
 document.addEventListener('click',function(event){
  const button=event.target.closest('.seo-expand-rows');
  if(!button)return;
  const wrap=button.closest('.seo-expandable-table');
  if(!wrap)return;
  const expanded=button.getAttribute('aria-expanded')==='true';
  wrap.querySelectorAll('[data-expand-row]').forEach(function(row){row.hidden=expanded;});
  button.setAttribute('aria-expanded',expanded?'false':'true');
  button.textContent=expanded?'+':'−';
  button.title=expanded?'نمایش ردیف‌های بیشتر':'بستن ردیف‌های اضافی';
 });
})();
</script>
<script>
(function(){
 if(window.__seoHistoryExportReady)return;
 window.__seoHistoryExportReady=true;
 const loadScript=function(src,targetDocument){return new Promise(function(resolve,reject){const s=targetDocument.createElement('script');s.src=src;s.onload=resolve;s.onerror=()=>reject(new Error('بارگذاری ابزار خروجی ناموفق بود؛ اتصال اینترنت را بررسی کنید.'));targetDocument.head.appendChild(s);});};
 const prepareFullImage=async function(target){
  const frame=document.createElement('iframe');
  frame.style.cssText='position:fixed;left:-20000px;top:0;width:842px;height:1000px;border:0;background:#fff';
  document.body.appendChild(frame);
  const doc=frame.contentDocument;
  doc.open();
  doc.write('<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="'+new URL('assets/css/app.css',location.href).href+'"><style>html,body{width:842px!important;min-width:842px!important;margin:0!important;padding:0!important;background:#fff!important;color:#222!important;font-family:Vazirmatn,Tahoma,Arial,sans-serif}body{overflow:visible!important}.seo-history-export-target{width:842px!important;max-width:none!important;margin:0!important;padding:24px!important;box-sizing:border-box!important}.seo-checker-table-wrap{overflow:visible!important}.seo-checker-table{width:100%;border-collapse:collapse}.seo-expand-rows,.seo-history-export-toolbar{display:none!important}a{color:inherit!important;text-decoration:none!important}*,*:before,*:after{box-sizing:border-box!important}</style></head><body></body></html>');
  doc.close();
  await new Promise(function(resolve){if(doc.readyState==='complete')resolve();else frame.onload=resolve;});
  const styleLink=doc.querySelector('link[rel="stylesheet"]');
  if(styleLink&&!styleLink.sheet)await Promise.race([new Promise(resolve=>{styleLink.addEventListener('load',resolve,{once:true});styleLink.addEventListener('error',resolve,{once:true});}),new Promise(resolve=>setTimeout(resolve,8000))]);
  const clone=target.cloneNode(true);
  clone.querySelectorAll('.seo-expand-rows,.seo-history-export-toolbar').forEach(el=>el.remove());
  clone.style.cssText+=';display:block!important;width:842px!important;max-width:none!important;margin:0!important;padding:24px!important;box-sizing:border-box!important;font-family:Vazirmatn,Tahoma,Arial,sans-serif!important';
  doc.body.appendChild(clone);
  await new Promise(resolve=>setTimeout(resolve,500));
  if(doc.fonts&&doc.fonts.ready)await doc.fonts.ready;
  const images=Array.from(doc.images);
  await Promise.all(images.map(img=>img.complete?Promise.resolve():new Promise(resolve=>{img.onload=resolve;img.onerror=resolve;})));
  return {frame:frame,doc:doc,target:clone};
 };
 const preparePages=async function(target){
  const frame=document.createElement('iframe');
  frame.style.cssText='position:fixed;left:-20000px;top:0;width:794px;height:1123px;border:0;background:#fff';
  document.body.appendChild(frame);
  const doc=frame.contentDocument;
  doc.open();
  doc.write('<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="'+new URL('assets/css/app.css',location.href).href+'"><style>@page{size:A4;margin:14mm 12mm}html,body{background:#fff!important;color:#222!important;font-family:Tahoma,Arial,sans-serif}body{margin:0!important;padding:0!important}.seo-history-export-target{width:100%;margin:0!important}.seo-metric-card,.seo-action-plan li{break-inside:avoid;page-break-inside:avoid}.seo-checker-report h4,.seo-ai-heading,.seo-action-title{break-after:avoid;page-break-after:avoid}p{orphans:3;widows:3}.seo-checker-table{width:100%;border-collapse:collapse}.seo-checker-table thead{display:table-header-group}.seo-checker-table tr{break-inside:avoid;page-break-inside:avoid}.seo-checker-table-wrap{overflow:visible!important}.seo-expand-rows,.seo-history-export-toolbar{display:none!important}a{color:inherit!important;text-decoration:none!important}.pagedjs_page{background:#fff!important;box-shadow:none!important;margin:0 auto 12px!important}.pagedjs_page_content{overflow:visible!important}</style></head><body></body></html>');
  doc.close();
  await new Promise(function(resolve){if(doc.readyState==='complete')resolve();else frame.onload=resolve;});
  await loadScript('https://unpkg.com/pagedjs/dist/paged.polyfill.js',doc);
  const clone=target.cloneNode(true);
  clone.querySelectorAll('.seo-expand-rows,.seo-history-export-toolbar').forEach(el=>el.remove());
  const renderTo=doc.createElement('div');doc.body.innerHTML='';doc.body.appendChild(renderTo);
  if(!frame.contentWindow.Paged||!frame.contentWindow.Paged.Previewer)throw new Error('ابزار صفحه‌بندی A4 بارگذاری نشد.');
  await new frame.contentWindow.Paged.Previewer().preview(clone,[],renderTo);
  await new Promise(resolve=>setTimeout(resolve,350));
  return {frame:frame,doc:doc,pages:Array.from(doc.querySelectorAll('.pagedjs_page'))};
 };
 document.addEventListener('click',async function(event){
  const pdf=event.target.closest('.seo-history-export-pdf');
  const png=event.target.closest('.seo-history-export-png');
  if(!pdf&&!png)return;
  const button=pdf||png;const detail=button.closest('details');const target=detail&&detail.querySelector('.seo-history-export-target');
  if(!target)return;
  const original=button.textContent;button.disabled=true;button.textContent='در حال آماده‌سازی...';
  let prepared=null;let outputWindow=null;
  try{
   if(pdf){outputWindow=window.open('','_blank');if(!outputWindow)throw new Error('پنجره خروجی مسدود شد؛ اجازه بازشدن پنجره را بدهید.');outputWindow.document.write('<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><body style="font-family:Tahoma;text-align:center;padding:40px">در حال آماده‌سازی فایل PDF...</body></html>');}
   if(pdf){
    const clone=target.cloneNode(true);
    clone.querySelectorAll('.seo-expand-rows,.seo-history-export-toolbar').forEach(el=>el.remove());
    const cssUrl=new URL('assets/css/app.css',location.href).href;
    const printCss='<style>*{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important}html,body{background:#fff!important}@page{size:A4 portrait;margin:5mm}html,body{width:200mm!important;min-width:200mm!important;margin:0!important;padding:0!important;background:#fff!important;color:#222!important;font-family:Vazirmatn,Tahoma,Arial,sans-serif;font-size:10.5px!important;overflow:visible!important}body{direction:rtl}.seo-history-export-target,.seo-history-report-shell,.seo-checker-page,.seo-checker-report{display:block!important;width:200mm!important;min-width:200mm!important;max-width:200mm!important;margin:0!important;padding:0!important;overflow:visible!important}.seo-checker-data-grid{display:grid!important;grid-template-columns:repeat(2,minmax(0,1fr))!important;column-gap:8px!important;row-gap:12px!important;width:200mm!important;min-width:200mm!important;max-width:200mm!important}.seo-checker-data-grid>div{grid-column:auto!important;min-width:0!important;max-width:100%!important;break-inside:avoid;page-break-inside:avoid}.seo-checker-metrics{display:grid!important;width:100%!important;grid-template-columns:repeat(5,minmax(0,1fr))!important;gap:6px!important}.seo-checker-table-wrap{width:100%!important;max-width:100%!important;min-width:0!important;overflow:visible!important;padding:3px!important}.seo-checker-table{display:table!important;width:100%!important;min-width:0!important;max-width:100%!important;table-layout:auto!important;border-collapse:collapse!important}.seo-checker-table tr{display:table-row!important}.seo-checker-table th,.seo-checker-table td{box-sizing:border-box!important;width:auto!important;padding:6px 5px!important;white-space:normal!important;overflow-wrap:anywhere!important;word-break:break-word!important;font-size:9.5px!important;line-height:1.7!important}.seo-checker-table thead{display:table-header-group}.seo-checker-table tr,.seo-metric-card,.seo-action-plan li{break-inside:avoid;page-break-inside:avoid}.seo-checker-report h4,.seo-ai-heading,.seo-action-title{break-after:avoid;page-break-after:avoid}p{orphans:3;widows:3}.seo-expand-rows,.seo-history-export-toolbar{display:none!important}a{color:inherit!important;text-decoration:none!important}img{max-width:100%!important;height:auto!important}*{box-sizing:border-box!important}</style>';
    const popupDoc=outputWindow.document;
    const loaded=new Promise(resolve=>outputWindow.addEventListener('load',resolve,{once:true}));
    popupDoc.open();popupDoc.write('<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="'+cssUrl+'">'+printCss+'</head><body>'+clone.outerHTML+'</body></html>');popupDoc.close();
    await Promise.race([loaded,new Promise(resolve=>setTimeout(resolve,4000))]);
    const printDoc=outputWindow.document;
    const styleLink=printDoc.querySelector('link[rel="stylesheet"]');
    if(styleLink&&!styleLink.sheet)await Promise.race([new Promise(resolve=>{styleLink.addEventListener('load',resolve,{once:true});styleLink.addEventListener('error',resolve,{once:true});}),new Promise(resolve=>setTimeout(resolve,7000))]);
    if(printDoc.fonts&&printDoc.fonts.ready)await Promise.race([printDoc.fonts.ready,new Promise(resolve=>setTimeout(resolve,5000))]);
    await Promise.all(Array.from(printDoc.images).map(img=>img.complete?Promise.resolve():new Promise(resolve=>{img.onload=resolve;img.onerror=resolve;})));
    await new Promise(resolve=>setTimeout(resolve,900));
    outputWindow.focus();outputWindow.print();
   }else{
    prepared=await prepareFullImage(target);
    await loadScript('https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js',document);
    const captureWidth=Math.max(842,prepared.target.scrollWidth);const canvas=await window.html2canvas(prepared.target,{scale:4,backgroundColor:'#ffffff',useCORS:true,logging:false,width:captureWidth,windowWidth:captureWidth,height:prepared.target.scrollHeight,windowHeight:prepared.target.scrollHeight,scrollX:0,scrollY:0});
    const link=document.createElement('a');link.download='seo-report-full.png';link.href=canvas.toDataURL('image/png');link.click();
   }
  }catch(error){if(outputWindow&&!outputWindow.closed)outputWindow.close();alert(error.message||'تهیه خروجی ناموفق بود.');}
  finally{if(prepared&&prepared.frame)prepared.frame.remove();button.disabled=false;button.textContent=original;}
 });
})();
</script>
</section>
