<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/assets.php';
require_once dirname(__DIR__,2).'/app/authorization.php';
require_once dirname(__DIR__,2).'/app/content_repository.php';
require_once dirname(__DIR__,2).'/app/media_repository.php';
require_once __DIR__.'/lib.php';

cms_admin_security_headers();
if(!in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD','POST'],true)){header('Allow: GET, HEAD, POST');http_response_code(405);exit('روش درخواست مجاز نیست.');}
$actor=cms_require_permission('content.manage');content_studio_storage_bootstrap();
$activeTab=$_POST['tab']??$_GET['tab']??'orders';if(!in_array($activeTab,['orders','settings'],true))$activeTab='orders';
$notice='';$error='';
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
 if(!cms_csrf_valid($_POST['csrf']??null)){http_response_code(403);exit('درخواست معتبر نیست.');}
 try{
  $action=$_POST['action']??'';
  if($action==='replace_slot'&&session_status()===PHP_SESSION_ACTIVE)session_write_close();
  if($action==='sync_deliveries'){
   content_studio_config();
   if(function_exists('set_time_limit'))@set_time_limit(180);
   try{
    $deliverySync=content_studio_sync();
   }catch(Throwable $syncError){
    $safeMessage=trim((string)$syncError->getMessage());
    $safeMessage=preg_replace('/(?:github_pat_[A-Za-z0-9_]+|gh[pousr]_[A-Za-z0-9_]+)/i','[REDACTED]',$safeMessage)??'خطای نامشخص';
    $safeMessage=substr($safeMessage,0,500);
    error_log('Content Studio synchronization failed: '.get_class($syncError).' / '.$safeMessage);
    $error='همگام‌سازی GitHub ناموفق بود ('.get_class($syncError).'): '.$safeMessage;
    $deliverySync=['imported'=>[],'downloaded_deliveries'=>[],'failures'=>[],'sync_errors'=>[['message'=>$safeMessage]],'local_order_statuses'=>[],'local_order_count'=>0,'remote_order_count'=>0];
   }
   $importedCount=count($deliverySync['imported']??[]);$downloadedCount=count($deliverySync['downloaded_deliveries']??[]);
   $syncFailures=is_array($deliverySync['failures']??null)?$deliverySync['failures']:[];
   $syncErrors=is_array($deliverySync['sync_errors']??null)?$deliverySync['sync_errors']:[];
   $issues=array_slice(array_merge($syncFailures,$syncErrors),0,5);
   if($issues!==[]){
    $details=[];foreach($issues as$issue){$file=(string)($issue['order_id']??$issue['file']??'نامشخص');$details[]=$file.': '.substr((string)($issue['message']??'خطای نامشخص'),0,260);}
    $error='دانلود '.$downloadedCount.' تحویل؛ ورود '.$importedCount.' مقاله. وضعیت محلی: '.json_encode($deliverySync['local_order_statuses']??[],JSON_UNESCAPED_UNICODE).'. '.count($syncFailures).' خطای ورود و '.count($syncErrors).' خطای خواندن/تطبیق: '.implode(' | ',$details);
   }elseif($importedCount===0){
    $error='هیچ مقاله‌ای وارد نشد؛ دانلود تحویل‌ها: '.$downloadedCount.'، سفارش محلی: '.(int)($deliverySync['local_order_count']??0).'، سفارش GitHub: '.(int)($deliverySync['remote_order_count']??0).'، وضعیت سفارش‌های محلی: '.json_encode($deliverySync['local_order_statuses']??[],JSON_UNESCAPED_UNICODE).'.';
   }else{
    $notice='همگام‌سازی صریح GitHub انجام شد؛ '.$importedCount.' مقاله وارد استودیو محتوا شد.';
   }
  }elseif($action==='save_publish_schedule'){
   $savedSchedule=content_studio_slot_settings_save($_POST);
   $notice='ساعت انتشار روزانه روی '.$savedSchedule['publish_time'].' به وقت تهران تنظیم شد؛ صف‌های قبلی بدون تغییر می‌مانند.';
  }elseif($action==='start_batch'){
   if(function_exists('set_time_limit'))@set_time_limit(180);
   $started=content_studio_batch_start();$github=$started['github']??[];$notice=!empty($started['adopted_legacy'])?'چرخه قبلی با پنج سفارش موجود بازیابی شد و وضعیت ارسال آن‌ها به GitHub بررسی شد.':(($started['already_started']??false)?'چرخه پنج‌تایی از قبل فعال است؛ سفارش‌های ارسال‌نشده دوباره بررسی شدند.':'پنج سفارش مستقل ساخته شد و ارسال آن‌ها به GitHub آغاز شد.');
   if(!empty($github['failed'])||!empty($github['pending']))$notice.=' ارسال '.count(array_unique(array_merge($github['failed']??[],$github['pending']??[]))).' سفارش هنوز در GitHub تأیید نشده است؛ تلاش مجدد از همین دکمه ممکن است.';
  }elseif($action==='replace_slot'){
   $slot=filter_var($_POST['slot']??null,FILTER_VALIDATE_INT);$file=$_POST['article_file']??'';
   if($slot===false||!is_int($slot)||($file!==''&&!is_string($file)))throw new InvalidArgumentException('اطلاعات جایگزینی جایگاه معتبر نیست.');
   if(function_exists('set_time_limit'))@set_time_limit(180);
   $replaced=content_studio_batch_replace_slot($slot,$file===''?null:$file);$github=$replaced['github']??[];
   $notice='مقاله جایگاه '.$slot.' حذف و سفارش جدید با شناسه مستقل ساخته شد.';
   if(!empty($github['failed'])||!empty($github['pending']))$notice.=' ارسال سفارش جایگزین هنوز در GitHub تأیید نشده است؛ از دکمه تلاش مجدد استفاده کنید.';
  }elseif($action==='delete_article'){
   $file=$_POST['article_file']??'';if(!is_string($file))throw new InvalidArgumentException('شناسه مقاله معتبر نیست.');$deleted=content_studio_article_delete($file);$notice='مقاله از بانک محلی حذف شد و سابقه جلوگیری از دریافت مجدد آن حفظ شد: '.$deleted['title'];
  }elseif(in_array($action,['feedback_like','feedback_dislike','edit_title','archive_article','restore_article'],true)){
   $file=$_POST['article_file']??'';$note=$_POST['feedback_note']??'';$title=$_POST['title']??'';
   if(!is_string($file)||!is_string($note)||!is_string($title))throw new InvalidArgumentException('اطلاعات بازخورد معتبر نیست.');
   $feedbackAction=['feedback_like'=>'like','feedback_dislike'=>'dislike','edit_title'=>'edit_title','archive_article'=>'archive','restore_article'=>'restore'][$action];
   content_studio_article_feedback_action($file,$feedbackAction,trim($note),$title);
   $notice=['like'=>'بازخورد مثبت ثبت شد و در حافظه مشترک قرار گرفت.','dislike'=>'بازخورد منفی ثبت شد و برای سفارش‌های بعدی لحاظ می‌شود.','edit_title'=>'عنوان مقاله و حافظه موضوعات به‌روزرسانی شد.','archive'=>'مقاله بایگانی شد؛ سابقه و بازخورد آن حفظ شده است.','restore'=>'مقاله از بایگانی خارج شد.'][$feedbackAction];
  }elseif($action==='upload_image'){
   cms_require_permission('media.manage');$file=$_POST['article_file']??'';$slot=$_POST['image_slot']??'';$alt=$_POST['alt_text']??'';
   if(!is_string($file)||!is_string($slot)||!in_array($slot,['website_image','social_image'],true)||!is_string($alt))throw new InvalidArgumentException('اطلاعات تصویر معتبر نیست.');
   $queueLock=content_studio_queue_control_lock();
   try{
    $path=content_studio_article_path($file);$article=content_studio_json_read($path);if(!empty($article['feedback']['archived']))throw new InvalidArgumentException('برای مقاله بایگانی‌شده نمی‌توان تصویر بارگذاری یا جایگزین کرد.');if($slot==='website_image'&&(is_array($article['state']['cms_draft']??null)||!empty($article['state']['website_schedule_at'])))throw new InvalidArgumentException('تصویر وب‌سایت پس از ساخت پیش‌نویس یا ورود به صف قابل‌جایگزینی نیست.');if($slot==='social_image'&&!empty($article['state']['social_schedule_at']))throw new InvalidArgumentException('تصویر شبکه اجتماعی پس از ورود به صف قابل‌جایگزینی نیست.');$upload=$_FILES['image']??null;
    if(!is_array($upload)||($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new InvalidArgumentException('تصویر به‌درستی دریافت نشد.');
    $media=cms_media_repository_create(cms_auth_db(),(int)$actor['id'],$upload,$alt);
    $article['state'][$slot]=['public_id'=>$media['public_id'],'url'=>CMS_BASE_PATH.'/media.php?id='.rawurlencode($media['public_id']),'alt_text'=>$alt,'mime_type'=>$media['mime_type'],'saved_at'=>gmdate(DATE_ATOM)];
    try{content_studio_json_write($path,$article);}catch(Throwable $writeError){
     $keepMedia=false;
     try{$latest=content_studio_json_read($path);$latestMedia=$latest['state'][$slot]['public_id']??null;$keepMedia=is_string($latestMedia)&&hash_equals((string)$media['public_id'],$latestMedia);}catch(Throwable $verifyError){error_log('Content Studio media compensation deferred because article reference could not be verified: '.$verifyError->getMessage());$keepMedia=true;}
     if(!$keepMedia){try{if(!cms_media_repository_delete(cms_auth_db(),(int)$actor['id'],(string)$media['public_id']))error_log('Content Studio orphan media cleanup did not find the uploaded media record: '.$media['public_id']);}catch(Throwable $cleanupError){error_log('Content Studio orphan media cleanup failed: '.$cleanupError->getMessage());}}
     throw $writeError;
    }
    $notice=$slot==='website_image'?'تصویر وب‌سایت ذخیره شد.':'تصویر شبکه اجتماعی ذخیره شد.';
   }finally{content_studio_queue_control_unlock($queueLock);}
  }elseif($action==='create_draft'){
   $file=$_POST['article_file']??'';if(!is_string($file))throw new InvalidArgumentException('شناسه مقاله معتبر نیست.');
   $article=content_studio_json_read(content_studio_article_path($file));$created=content_studio_create_cms_draft(cms_auth_db(),(int)$actor['id'],$article,$file);
   $notice='پیش‌نویس مقاله در بخش مقالات CMS ساخته شد: '.$created['public_id'];
  }elseif($action==='finalize_batch'){
   if(function_exists('set_time_limit'))@set_time_limit(180);
   $completed=content_studio_batch_finalize((int)$actor['id']);$notice='پنج مقاله در CMS و صف انتشار وب‌سایت ثبت شدند و محتوای سوشال به صف مستقل سایت مقصد تحویل شد؛ پنج سفارش جدید نیز برای ارسال به GitHub در صف قرار گرفتند.';
   if(!empty($completed['github']['failed'])||!empty($completed['github']['pending']))$notice.=' ارسال '.count(array_unique(array_merge($completed['github']['failed']??[],$completed['github']['pending']??[]))).' سفارش هنوز در GitHub تأیید نشده است و از همان دکمه قابل تلاش مجدد است.';
  }elseif($action==='retry_website_queue'){
   $queueFile=$_POST['queue_file']??'';if(!is_string($queueFile))throw new InvalidArgumentException('شناسه صف معتبر نیست.');$retried=content_studio_queue_website_retry(cms_auth_db(),$queueFile);$notice=!empty($retried['reconciled'])?'انتشار قبلی در CMS تأیید شد و صف با نتیجه منتشرشده همگام شد.':'انتشار وب‌سایت پس از بررسی وضعیت CMS دوباره در صف قرار گرفت.';
  }elseif($action==='cancel_queue'){
   $queueFile=$_POST['queue_file']??'';if(!is_string($queueFile)||!str_ends_with($queueFile,'-website.json'))throw new InvalidArgumentException('شناسه صف وب‌سایت معتبر نیست.');$cancelled=content_studio_queue_cancel($queueFile);$notice='زمان‌بندی لغو شد: '.$cancelled['title'];
  }else throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
 }catch(Throwable $e){error_log('Content Studio operation failed: '.get_class($e).' / '.$e->getMessage());$error=$e instanceof InvalidArgumentException||get_class($e)==='RuntimeException'?$e->getMessage():'عملیات انجام نشد. مجوزها و گزارش خطای سرور را بررسی کنید.';}
}
content_studio_config();
$slotSettings=content_studio_slot_settings();$slotStatus=content_studio_batch_state_read();
$allArticles=content_studio_articles();
$allActiveArticles=array_values(array_filter($allArticles,static fn(array $article):bool=>empty($article['state']['completed_at'])&&empty($article['feedback']['archived'])&&empty($article['feedback']['deleted'])));
$batchOrderIds=is_array($slotStatus['order_ids']??null)?$slotStatus['order_ids']:[];
$legacyOrders=($slotStatus['status']??'idle')==='idle'?array_values(array_filter(cms_order_chatgpt_local_orders('content_studio'),static fn(array $order):bool=>!in_array(($order['status']??''),['cancelled','rejected','completed','superseded'],true))):[];
$legacyOrderIds=[];foreach($legacyOrders as $legacyOrder){$legacyId=$legacyOrder['order_id']??null;if(is_string($legacyId)&&preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/D',$legacyId)===1)$legacyOrderIds[$legacyId]=true;}
$legacyBatchDetected=$batchOrderIds===[]&&($allActiveArticles!==[]||$legacyOrderIds!==[]);
$slotArticles=$batchOrderIds!==[]?array_values(array_filter($allArticles,static fn(array $article):bool=>in_array((string)($article['order_id']??''),$batchOrderIds,true)&&empty($article['feedback']['archived'])&&empty($article['feedback']['deleted']))):$allActiveArticles;
$slotArticlesByOrderId=[];foreach($slotArticles as $slotArticle){$slotOrderId=(string)($slotArticle['order_id']??'');if($slotOrderId!=='')$slotArticlesByOrderId[$slotOrderId]=$slotArticle;}
if(isset($deliverySync)&&$importedCount===0&&($syncFailures??[])===[]&&($syncErrors??[])===[]&&($deliverySync['batch_status']??'')==='active'&&count($slotArticles)<5&&($deliverySync['remote_order_count']??0)>0){
 $error='GitHub سفارش‌ها را پیدا کرد، اما هنوز تحویلی به پنج سفارش محلی متصل نشد. سفارش محلی: '.(int)($deliverySync['local_order_count']??0).'، سفارش GitHub: '.(int)($deliverySync['remote_order_count']??0).'، موارد نادیده‌گرفته‌شده: '.count($deliverySync['ignored']??[]).'. شناسه‌های چرخه و مسیرهای فایل را بررسی می‌کنیم.';
}
if($batchOrderIds!==[])usort($slotArticles,static fn(array $a,array $b):int=>array_search((string)($a['order_id']??''),$batchOrderIds,true)<=>array_search((string)($b['order_id']??''),$batchOrderIds,true));
$displaySlotCount=in_array(($slotStatus['status']??'idle'),['creating','publishing','active','finalizing'],true)||(($slotStatus['status']??'idle')==='idle'&&count($legacyOrderIds)===5)?5:count($slotArticles);
$batchReady=count($slotArticles)===5;$batchGithubReady=empty($slotStatus['github_failed']);$batchSocialReady=content_studio_social_enabled_channels()!==[];
$contentStudioOrders=cms_order_chatgpt_local_orders('content_studio');
if($batchOrderIds!==[])$contentStudioOrders=array_values(array_filter($contentStudioOrders,static fn(array $order):bool=>in_array((string)($order['order_id']??''),$batchOrderIds,true)));
$contentStudioOrderCounts=['total'=>count($contentStudioOrders),'pending'=>0,'received'=>0,'completed'=>0,'failed'=>0];
foreach($contentStudioOrders as $contentStudioOrder){
 $orderState=(string)($contentStudioOrder['status']??'pending');$queueState=(string)($contentStudioOrder['queue_status']??'');
 if(in_array($orderState,['completed','superseded','cancelled','rejected'],true)||$queueState==='completed'){$contentStudioOrderCounts['completed']++;continue;}
 if($orderState==='delivery_received'){$contentStudioOrderCounts['received']++;continue;}
 if(in_array($orderState,['failed','send_failed'],true)||$queueState==='failed'){$contentStudioOrderCounts['failed']++;continue;}
 $contentStudioOrderCounts['pending']++;
}
$websiteQueueItems=[];$retryableWebsiteQueues=[];
try{
 $websiteQueueItems=content_studio_queue_items();
 $retryableWebsiteQueues=array_values(array_filter($websiteQueueItems,static fn(array $item):bool=>in_array(($item['status']??''),['failed','needs_review'],true)&&is_int($item['retry_count']??0)&&($item['retry_count']??0)<3&&is_string($item['_file']??null)));
}catch(Throwable $queueReadError){$error=$error!==''?$error:'خواندن صف انتشار وب‌سایت ممکن نشد؛ برای جلوگیری از بازیابی اشتباه، بررسی دستی لازم است.';error_log('Content Studio website queue listing failed: '.get_class($queueReadError));}

if($batchReady)foreach($slotArticles as $batchArticle)if(!is_array($batchArticle['state']['website_image']??null)||!is_array($batchArticle['state']['social_image']??null)){$batchReady=false;break;}
$csrf=cms_csrf_token();$asset=CMS_BASE_PATH.'/admin/module.php?module=content_studio&module_asset=';
?><!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>استودیو محتوا</title>
<link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/assets/typography.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/style-panel1.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/admin-common.css'))?>"><link rel="stylesheet" href="<?=cms_escape($asset.'style.css')?>">
<script src="<?=cms_escape($asset.'script.js')?>" defer></script></head><body>
<?php $adminUser=$actor;$activeSection='module-content_studio';$adminTitle='استودیو محتوا';require dirname(__DIR__,2).'/admin/layout-start.php';?>
<main class="content-studio">
<?php if($notice!==''):?><div class="cs-notice success" role="status"><?=cms_escape($notice)?></div><?php endif;?><?php if($error!==''):?><div class="cs-notice error" role="alert"><?=cms_escape($error)?></div><?php endif;?>
<nav class="github-tabs" aria-label="بخش‌های استودیو محتوا">
<a href="?module=content_studio&amp;tab=orders" class="<?= $activeTab==='orders'?'active':'' ?>"<?= $activeTab==='orders'?' aria-current="page"':'' ?>>سفارش‌ها</a>
<a href="?module=content_studio&amp;tab=settings" class="<?= $activeTab==='settings'?'active':'' ?>"<?= $activeTab==='settings'?' aria-current="page"':'' ?>>تنظیمات</a>
</nav>
<div class="cs-tab-content" data-cs-tab-panel="settings"<?= $activeTab==='settings'?'':' hidden' ?>>
<section class="cs-panel"><div class="cs-panel-head"><div><p class="eyebrow">تنظیمات استودیو محتوا</p><h2>زمان‌بندی انتشار</h2></div></div>
<form method="post" class="cs-publish-schedule"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="settings"><input type="hidden" name="action" value="save_publish_schedule"><div><strong>زمان‌بندی انتشار روزانه</strong><small>هر مقاله وب‌سایت و پست اجتماعی هم‌زمان در ساعت انتخاب‌شده منتشر می‌شوند. منطقه زمانی: تهران.</small></div><label>ساعت انتشار<input type="time" name="publish_time" value="<?=cms_escape((string)$slotSettings['publish_time'])?>" required></label><button class="cs-secondary" type="submit">ذخیره زمان‌بندی</button></form>
</section>
</div>
<div class="cs-tab-content" data-cs-tab-panel="orders"<?= $activeTab==='orders'?'':' hidden' ?>>
<div class="cs-order-counts" aria-label="آمار سفارش‌های چرخه فعلی">
 <div><strong><?=cms_escape((string)$contentStudioOrderCounts['total'])?></strong><span>کل سفارش‌ها</span></div>
 <div><strong><?=cms_escape((string)$contentStudioOrderCounts['pending'])?></strong><span>در انتظار انجام</span></div>
 <div><strong><?=cms_escape((string)$contentStudioOrderCounts['received'])?></strong><span>تحویل دریافت‌شده</span></div>
 <div><strong><?=cms_escape((string)$contentStudioOrderCounts['completed'])?></strong><span>تکمیل‌شده</span></div>
 <div><strong><?=cms_escape((string)$contentStudioOrderCounts['failed'])?></strong><span>دارای خطا</span></div>
</div>
<form method="post" class="cs-batch-action cs-sync-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="sync_deliveries"><button class="cs-secondary" type="submit">دریافت مقاله‌های تحویل‌شده از GitHub</button><small>دریافت و ثبت تحویل‌ها فقط با اقدام صریح مدیر انجام می‌شود.</small></form>
<?php if($retryableWebsiteQueues!==[]):?><section class="cs-queue-recovery"><h2>انتشارهای وب‌سایت نیازمند بررسی</h2><?php foreach($retryableWebsiteQueues as $queueItem):?><form method="post" class="cs-queue-recovery-item"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="retry_website_queue"><input type="hidden" name="queue_file" value="<?=cms_escape((string)$queueItem['_file'])?>"><span><?=cms_escape((string)($queueItem['title']??$queueItem['_file']))?></span><small><?=cms_escape((string)$queueItem['status'])?> · تلاش <?=cms_escape((string)($queueItem['retry_count']??0))?> از ۳</small><button class="cs-secondary" type="submit">بررسی و بازیابی انتشار</button></form><?php endforeach;?></section><?php endif;?>
<?php if(($slotStatus['status']??'idle')==='idle'):?><form method="post" class="cs-batch-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="start_batch"><button class="cs-primary" type="submit"><?=!$legacyBatchDetected?'شروع ساخت ۵ مقاله':'ادامه چرخه سفارش‌های موجود'?></button><small>پنج سفارش مستقل ساخته یا چرخه قدیمی امن بازیابی می‌شود و سفارش‌ها مستقیماً برای GitHub ارسال می‌شوند.</small></form><?php elseif(in_array(($slotStatus['status']??''),['creating','publishing'],true)):?><form method="post" class="cs-batch-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="start_batch"><button class="cs-primary" type="submit">ادامه ساخت و ارسال سفارش‌ها</button></form><?php elseif(($slotStatus['status']??'')==='active'&&!$batchGithubReady):?><form method="post" class="cs-batch-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="start_batch"><button class="cs-secondary" type="submit">تلاش مجدد ارسال سفارش‌ها به GitHub</button></form><?php elseif(($slotStatus['status']??'')==='active'):?><?php elseif(($slotStatus['status']??'')==='finalizing'):?><form method="post" class="cs-batch-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="finalize_batch"><button class="cs-primary" type="submit">ادامه ثبت نهایی</button></form><?php endif;?>
<section class="cs-slot-section"><div class="cs-slot-section-head"><div><p class="eyebrow">جایگاه‌های تولید محتوا</p></div><?php if(($slotStatus['status']??'')==='active'):?><form method="post" class="cs-finalize-form cs-finalize-slot-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="finalize_batch"><button class="cs-primary" type="submit" <?=(!$batchReady||!$batchSocialReady)?'disabled':''?>>ثبت نهایی</button></form><?php else:?><span class="cs-slot-count"><?=cms_escape((string)count($slotArticles))?> از <?=cms_escape((string)$slotSettings['capacity'])?> مقاله تحویل‌شده</span><?php endif;?></div>
<div class="cs-slot-list"><?php for($slot=1;$slot<=$displaySlotCount;$slot++):$slotOrderId=$batchOrderIds[$slot-1]??'';$article=$batchOrderIds!==[]?($slotArticlesByOrderId[$slotOrderId]??null):($slotArticles[$slot-1]??null);$file=is_array($article)?(string)($article['_file']??''):'';$state=is_array($article)?($article['state']??[]):[];?>
<article class="cs-slot-card">
<header class="cs-slot-head"><div class="cs-slot-number"><?=str_pad((string)$slot,2,'0',STR_PAD_LEFT)?></div><div class="cs-slot-heading"><strong><?=is_array($article)?cms_escape((string)($article['title']??'مقاله تحویل‌شده')):'جایگاه مقاله '.$slot?></strong><small><?=is_array($article)?'مقاله تحویل شده؛ تصاویر را بارگذاری کنید تا ثبت نهایی پنج‌تایی فعال شود.':'سفارش مستقل در انتظار تحویل ChatGPT است.'?></small></div><span class="cs-slot-state"><?=is_array($article)?(!empty($state['completed_at'])?'ثبت در CMS':'در انتظار ثبت نهایی'):'در انتظار تحویل'?></span><?php if(($slotStatus['status']??'')==='active'&&$slotOrderId!==''):?><form method="post" class="cs-slot-replace-form" onsubmit="return confirm('این مقاله و سفارش فعلی از چرخه خارج می‌شود و یک سفارش کاملاً جدید برای همین جایگاه ساخته خواهد شد. ادامه می‌دهید؟')"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="replace_slot"><input type="hidden" name="slot" value="<?=$slot?>"><?php if($file!==''):?><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><?php endif;?><button class="cs-slot-delete" type="submit" title="حذف مقاله و سفارش مجدد" aria-label="حذف مقاله و سفارش مجدد">🗑</button></form><?php endif;?></header>
<?php if(is_array($article)):?>
<div class="cs-slot-content">
<section class="cs-slot-channel"><div class="cs-slot-channel-head"><span class="cs-channel-mark">W</span><strong>محتوای وب‌سایت</strong></div><div class="cs-slot-title"><small>عنوان مقاله</small><span><?=cms_escape((string)($article['title']??''))?></span></div>
<details class="cs-slot-tools"><summary class="cs-icon-action">مشاهده متن مقاله</summary><div><?php foreach(($article['sections']??[]) as $section):?><h4><?=cms_escape((string)($section['heading']??''))?></h4><p><?=nl2br(cms_escape((string)($section['body']??'')))?></p><?php endforeach;?></div></details>
<?php if(is_array($state['website_image']??null)):?><p class="cs-image-ready">تصویر وب‌سایت بارگذاری شده است.</p><?php endif;?>
<form method="post" enctype="multipart/form-data" class="cs-image-upload"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="upload_image"><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><input type="hidden" name="image_slot" value="website_image"><label>تصویر مقاله وب‌سایت<input type="file" name="image" accept="image/jpeg,image/png,image/webp" required></label><label>متن جایگزین تصویر<input name="alt_text" maxlength="500" value="<?=cms_escape((string)($article['title']??''))?>"></label><button class="cs-secondary" type="submit">بارگذاری تصویر سایت</button></form>
</section>
<section class="cs-slot-channel cs-slot-social"><div class="cs-slot-channel-head"><span class="cs-channel-mark social">S</span><strong>محتوای شبکه اجتماعی</strong></div><details class="cs-slot-tools"><summary class="cs-icon-action">مشاهده متن سوشال</summary><pre><?=cms_escape((string)json_encode($article['social']??[],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT))?></pre></details>
<?php if(is_array($state['social_image']??null)):?><p class="cs-image-ready">تصویر شبکه اجتماعی بارگذاری شده است.</p><?php endif;?>
<?php $socialDestinationQueue=is_array($state['social_destination_queue']??null)?$state['social_destination_queue']:[];if($socialDestinationQueue!==[]):?><p class="cs-image-ready">تحویل به سایت مقصد: <?=cms_escape((string)($socialDestinationQueue['status']??'queued'))?> · زمان صف: <?=cms_escape((string)($socialDestinationQueue['schedule_at']??''))?></p><small>مدیریت ارسال، لغو و تلاش مجدد این پست در بخش «شبکه‌های اجتماعی» سایت مقصد انجام می‌شود.</small><?php endif;?>
<form method="post" enctype="multipart/form-data" class="cs-image-upload"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="upload_image"><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><input type="hidden" name="image_slot" value="social_image"><label>تصویر شبکه اجتماعی<input type="file" name="image" accept="image/jpeg,image/png,image/webp" required></label><label>متن جایگزین تصویر<input name="alt_text" maxlength="500" value="<?=cms_escape((string)($article['title']??''))?>"></label><button class="cs-secondary" type="submit">بارگذاری تصویر سوشال</button></form>
</section></div>
<p class="cs-image-ready">این مقاله پس از آماده‌شدن هر پنج مقاله، همراه با بقیه در مرحله ثبت نهایی وارد CMS و صف‌های انتشار می‌شود.</p>
<?php else:?><div class="cs-slot-empty"><strong>سفارش در انتظار تحویل</strong><small>پس از تحویل مقاله از ChatGPT، این جایگاه به فرم بارگذاری تصاویر تبدیل می‌شود.</small></div><?php endif;?>
</article><?php endfor;?></div></section>
</div>



</main><?php require dirname(__DIR__,2).'/admin/layout-end.php';?></body></html>
