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
  if($action==='save_publish_schedule'){
   $savedSchedule=content_studio_slot_settings_save($_POST);
   $notice='ساعت انتشار روزانه روی '.$savedSchedule['publish_time'].' به وقت تهران تنظیم شد؛ صف‌های قبلی بدون تغییر می‌مانند.';
  }elseif($action==='start_batch'){
   if(function_exists('set_time_limit'))@set_time_limit(180);
   $started=content_studio_batch_start();$github=$started['github']??[];$notice=!empty($started['adopted_legacy'])?'چرخه قبلی با پنج سفارش موجود بازیابی شد؛ سفارش‌های ارسال‌نشده در صف محلی باقی ماندند.':(($started['already_started']??false)?'چرخه پنج‌تایی از قبل فعال است؛ وضعیت سفارش‌های محلی بررسی شد.':'پنج سفارش مستقل در صف محلی ثبت شد؛ برای ارسال به GitHub از صفحه گیت‌هاب استفاده کنید.');
   if(!empty($github['pending']))$notice.=' تعداد سفارش‌های منتظر ارسال: '.count(array_unique($github['pending'])).'.';
  }elseif($action==='replace_slot'){
   $slot=filter_var($_POST['slot']??null,FILTER_VALIDATE_INT);$file=$_POST['article_file']??'';
   if($slot===false||!is_int($slot)||($file!==''&&!is_string($file)))throw new InvalidArgumentException('اطلاعات جایگزینی جایگاه معتبر نیست.');
   if(function_exists('set_time_limit'))@set_time_limit(180);
   $replaced=content_studio_batch_replace_slot($slot,$file===''?null:$file);$github=$replaced['github']??[];
   $notice='مقاله جایگاه '.$slot.' حذف و سفارش جدید با شناسه مستقل ساخته شد.';
   if(!empty($github['pending']))$notice.=' سفارش جایگزین در صف محلی است؛ ارسال آن از صفحه گیت‌هاب انجام می‌شود.';
  }elseif($action==='delete_article'){
   $file=$_POST['article_file']??'';if(!is_string($file))throw new InvalidArgumentException('شناسه مقاله معتبر نیست.');$deleted=content_studio_article_delete($file);$notice='مقاله از بانک محلی حذف شد و سابقه جلوگیری از دریافت مجدد آن حفظ شد: '.$deleted['title'];
  }elseif(in_array($action,['feedback_like','feedback_dislike','edit_title','archive_article','restore_article'],true)){
   $file=$_POST['article_file']??'';$note=$_POST['feedback_note']??'';$title=$_POST['title']??'';
   if(!is_string($file)||!is_string($note)||!is_string($title))throw new InvalidArgumentException('اطلاعات بازخورد معتبر نیست.');
   $feedbackAction=['feedback_like'=>'like','feedback_dislike'=>'dislike','edit_title'=>'edit_title','archive_article'=>'archive','restore_article'=>'restore'][$action];
   content_studio_article_feedback_action($file,$feedbackAction,trim($note),$title);
   $notice=['like'=>'بازخورد مثبت ثبت شد و در حافظه مشترک قرار گرفت.','dislike'=>'بازخورد منفی ثبت شد و برای سفارش‌های بعدی لحاظ می‌شود.','edit_title'=>'عنوان مقاله و حافظه موضوعات به‌روزرسانی شد.','archive'=>'مقاله بایگانی شد؛ سابقه و بازخورد آن حفظ شده است.','restore'=>'مقاله از بایگانی خارج شد.'][$feedbackAction];
  }elseif($action==='update_social_title'){
   $file=$_POST['article_file']??'';$socialTitle=$_POST['social_title']??'';
   if(!is_string($file)||!is_string($socialTitle)||preg_match('//u',$socialTitle)!==1||content_studio_text_length(trim($socialTitle))>120)throw new InvalidArgumentException('تیتر ژورنالیستی سوشال باید متن معتبر و حداکثر ۱۲۰ نویسه باشد.');
   $socialTitle=trim($socialTitle);
   $titleLock=content_studio_queue_control_lock();
   try{
    if(content_studio_article_is_deleted($file))throw new InvalidArgumentException('این مقاله حذف شده و عنوان آن قابل ویرایش نیست.');
    $titlePath=content_studio_article_path($file);$titleArticle=content_studio_json_read($titlePath);
    if(!empty($titleArticle['feedback']['archived']))throw new InvalidArgumentException('مقاله بایگانی‌شده قابل ویرایش نیست.');
    $titleState=is_array($titleArticle['state']??null)?$titleArticle['state']:[];
    $titleBase=substr($file,0,-5);
    foreach(['website','social']as$titleQueueType){
     $titleQueuePath=content_studio_storage_root().'/queue/'.$titleBase.'-'.$titleQueueType.'.json';$titleQueueStat=@lstat($titleQueuePath);
     if($titleQueueStat===false)continue;
     if(is_link($titleQueuePath)||(($titleQueueStat['mode']??0)&0170000)!==0100000)throw new RuntimeException('فایل صف مقاله معتبر نیست؛ ویرایش عنوان متوقف شد.');
     $titleQueue=content_studio_json_read($titleQueuePath);
     if(in_array(($titleQueue['status']??''),['queued','processing','failed','partial_failed','needs_review','published'],true))throw new InvalidArgumentException('پس از ورود محتوا به صف انتشار، عنوان سوشال قابل ویرایش نیست.');
    }
    if(trim((string)($titleState['social_schedule_at']??''))!==''||is_array($titleState['social_destination_queue']??null))throw new InvalidArgumentException('پس از زمان‌بندی یا تحویل به سایت مقصد، عنوان سوشال قابل ویرایش نیست.');
    $titleArticle['social_title']=$socialTitle;
    content_studio_json_write($titlePath,$titleArticle);
   }finally{content_studio_queue_control_unlock($titleLock);}
   header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>true,'social_title'=>$socialTitle],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;
  }elseif($action==='upload_image'){
   cms_require_permission('media.manage');$file=$_POST['article_file']??'';$slot=$_POST['image_slot']??'';
   if(!is_string($file)||!is_string($slot)||!in_array($slot,['website_image','social_image'],true))throw new InvalidArgumentException('اطلاعات تصویر معتبر نیست.');
   $queueLock=content_studio_queue_control_lock();
   try{
    $path=content_studio_article_path($file);$article=content_studio_json_read($path);$alt=(string)($article['title']??'');if(!empty($article['feedback']['archived']))throw new InvalidArgumentException('برای مقاله بایگانی‌شده نمی‌توان تصویر بارگذاری یا جایگزین کرد.');if($slot==='website_image'&&(is_array($article['state']['cms_draft']??null)||!empty($article['state']['website_schedule_at'])))throw new InvalidArgumentException('تصویر وب‌سایت پس از ساخت پیش‌نویس یا ورود به صف قابل‌جایگزینی نیست.');if($slot==='social_image'&&!empty($article['state']['social_schedule_at']))throw new InvalidArgumentException('تصویر شبکه اجتماعی پس از ورود به صف قابل‌جایگزینی نیست.');$upload=$_FILES['image']??null;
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
   $completed=content_studio_batch_finalize((int)$actor['id']);$notice='پنج مقاله در CMS و صف انتشار وب‌سایت ثبت شدند و محتوای سوشال به صف مستقل سایت مقصد تحویل شد؛ پنج سفارش جدید نیز در صف محلی ثبت شدند. برای ارسال آن‌ها به GitHub از صفحه گیت‌هاب استفاده کنید.';
   if(!empty($completed['github']['pending']))$notice.=' تعداد سفارش‌های منتظر ارسال: '.count(array_unique($completed['github']['pending'])).'.';
  }elseif($action==='retry_website_queue'){
   $queueFile=$_POST['queue_file']??'';if(!is_string($queueFile))throw new InvalidArgumentException('شناسه صف معتبر نیست.');$retried=content_studio_queue_website_retry(cms_auth_db(),$queueFile);$notice=!empty($retried['reconciled'])?'انتشار قبلی در CMS تأیید شد و صف با نتیجه منتشرشده همگام شد.':'انتشار وب‌سایت پس از بررسی وضعیت CMS دوباره در صف قرار گرفت.';
  }elseif($action==='cancel_queue'){
   $queueFile=$_POST['queue_file']??'';if(!is_string($queueFile)||!str_ends_with($queueFile,'-website.json'))throw new InvalidArgumentException('شناسه صف وب‌سایت معتبر نیست.');$cancelled=content_studio_queue_cancel($queueFile);$notice='زمان‌بندی لغو شد: '.$cancelled['title'];
  }else throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
 }catch(Throwable $e){error_log('Content Studio operation failed: '.get_class($e).' / '.$e->getMessage());if(($action??'')==='update_social_title'){http_response_code($e instanceof InvalidArgumentException?422:500);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false,'message'=>$e instanceof InvalidArgumentException||get_class($e)==='RuntimeException'?$e->getMessage():'ذخیره عنوان انجام نشد.'],JSON_UNESCAPED_UNICODE);exit;}$error=$e instanceof InvalidArgumentException||get_class($e)==='RuntimeException'?$e->getMessage():'عملیات انجام نشد. مجوزها و گزارش خطای سرور را بررسی کنید.';}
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
$contentStudioOrderCounts=['received'=>count($slotArticles),'completed'=>0];
foreach($slotArticles as $countedArticle){if(!empty($countedArticle['state']['completed_at']))$contentStudioOrderCounts['completed']++;}
if(isset($deliverySync)&&$importedCount===0&&($syncFailures??[])===[]&&($syncErrors??[])===[]&&($deliverySync['batch_status']??'')==='active'&&count($slotArticles)<5&&($deliverySync['remote_order_count']??0)>0){
 $error='GitHub سفارش‌ها را پیدا کرد، اما هنوز تحویلی به پنج سفارش محلی متصل نشد. سفارش محلی: '.(int)($deliverySync['local_order_count']??0).'، سفارش GitHub: '.(int)($deliverySync['remote_order_count']??0).'، موارد نادیده‌گرفته‌شده: '.count($deliverySync['ignored']??[]).'. شناسه‌های چرخه و مسیرهای فایل را بررسی می‌کنیم.';
}
if($batchOrderIds!==[])usort($slotArticles,static fn(array $a,array $b):int=>array_search((string)($a['order_id']??''),$batchOrderIds,true)<=>array_search((string)($b['order_id']??''),$batchOrderIds,true));
$displaySlotCount=in_array(($slotStatus['status']??'idle'),['creating','publishing','active','finalizing'],true)||(($slotStatus['status']??'idle')==='idle'&&count($legacyOrderIds)===5)?5:count($slotArticles);
$batchReady=count($slotArticles)===5;$batchGithubReady=empty($slotStatus['github_failed']);$batchSocialReady=content_studio_social_enabled_channels()!==[];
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
<section class="cs-order-counts" aria-label="وضعیت سفارش‌های استودیو محتوا"><div><span>تحویل دریافت‌شده</span><strong><?=cms_escape((string)$contentStudioOrderCounts['received'])?></strong></div><div><span>تکمیل‌شده</span><strong><?=cms_escape((string)$contentStudioOrderCounts['completed'])?></strong></div></section>
<?php if($retryableWebsiteQueues!==[]):?><section class="cs-queue-recovery"><h2>انتشارهای وب‌سایت نیازمند بررسی</h2><?php foreach($retryableWebsiteQueues as $queueItem):?><form method="post" class="cs-queue-recovery-item"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="retry_website_queue"><input type="hidden" name="queue_file" value="<?=cms_escape((string)$queueItem['_file'])?>"><span><?=cms_escape((string)($queueItem['title']??$queueItem['_file']))?></span><small><?=cms_escape((string)$queueItem['status'])?> · تلاش <?=cms_escape((string)($queueItem['retry_count']??0))?> از ۳</small><button class="cs-secondary" type="submit">بررسی و بازیابی انتشار</button></form><?php endforeach;?></section><?php endif;?>
<?php if(($slotStatus['status']??'idle')==='idle'):?><form method="post" class="cs-batch-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="start_batch"><button class="cs-primary" type="submit"><?=!$legacyBatchDetected?'ساخت ۵ سفارش':'ادامه چرخه سفارش‌های موجود'?></button><small>پنج سفارش در فضای خصوصی سایت ثبت می‌شوند؛ ارسال به GitHub فقط از صفحه گیت‌هاب انجام می‌شود.</small></form><?php elseif(in_array(($slotStatus['status']??''),['creating','publishing'],true)):?><form method="post" class="cs-batch-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="start_batch"><button class="cs-primary" type="submit">ادامه ساخت سفارش‌ها</button></form><?php elseif(($slotStatus['status']??'')==='active'&&!$batchGithubReady):?><p class="cs-hint">سفارش‌های ارسال‌نشده در صف محلی هستند؛ برای ارسال یک‌باره آن‌ها به <a href="<?=cms_escape(CMS_BASE_PATH.'/admin/github.php')?>">صفحه گیت‌هاب</a> بروید.</p><?php elseif(($slotStatus['status']??'')==='active'):?><?php elseif(($slotStatus['status']??'')==='finalizing'):?><form method="post" class="cs-batch-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="finalize_batch"><button class="cs-primary" type="submit">ادامه ثبت نهایی</button></form><?php endif;?>
<section class="cs-slot-section"><div class="cs-slot-section-head"><div><p class="eyebrow">جایگاه‌های تولید محتوا</p></div><?php if(($slotStatus['status']??'')==='active'):?><form method="post" class="cs-finalize-form cs-finalize-slot-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="finalize_batch"><button class="cs-primary" type="submit" <?=(!$batchReady||!$batchSocialReady)?'disabled':''?>>ثبت نهایی</button></form><?php else:?><span class="cs-slot-count"><?=cms_escape((string)count($slotArticles))?> از <?=cms_escape((string)$slotSettings['capacity'])?> مقاله تحویل‌شده</span><?php endif;?></div>
<div class="cs-slot-list"><?php for($slot=1;$slot<=$displaySlotCount;$slot++):$slotOrderId=$batchOrderIds[$slot-1]??'';$article=$batchOrderIds!==[]?($slotArticlesByOrderId[$slotOrderId]??null):($slotArticles[$slot-1]??null);$file=is_array($article)?(string)($article['_file']??''):'';$state=is_array($article)?($article['state']??[]):[];?>
<article class="cs-slot-card">
<header class="cs-slot-head"><div class="cs-slot-number"><?=(string)$slot?></div><?php if(($slotStatus['status']??'')==='active'&&$slotOrderId!==''):?><form method="post" class="cs-slot-replace-form" onsubmit="return confirm('این مقاله و سفارش فعلی از چرخه خارج می‌شود و یک سفارش کاملاً جدید برای همین جایگاه ساخته خواهد شد. ادامه می‌دهید؟')"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="replace_slot"><input type="hidden" name="slot" value="<?=$slot?>"><?php if($file!==''):?><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><?php endif;?><button class="cs-slot-delete" type="submit" title="حذف مقاله و سفارش مجدد" aria-label="حذف مقاله و سفارش مجدد"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 7h16M9 7V4h6v3m3 0-.8 13H6.8L6 7m4 3v7m4-7v7"/></svg></button></form><?php endif;?></header>
<?php if(is_array($article)):
$promptTitle=trim((string)($article['title']??''));
$promptVisualParts=[];
foreach(array_slice(is_array($article['sections']??null)?$article['sections']:[],0,8) as $promptSection){
 $promptHeading=trim((string)($promptSection['heading']??''));
 if($promptHeading!=='')$promptVisualParts[]='- '.$promptHeading;
}
$promptVisualContext=implode("\n",$promptVisualParts);
$socialData=is_array($article['social']??null)?$article['social']:[];
$socialTitle=trim((string)($article['social_title']??''));
$socialPreview=$socialData;
if(!isset($socialPreview['hashtags'])){foreach($socialData as $socialEntry){if(is_array($socialEntry)&&isset($socialEntry['hashtags'])){$socialPreview=$socialEntry;break;}}}
$socialHashtags=is_array($socialPreview['hashtags']??null)?$socialPreview['hashtags']:[];
$socialArticleUrl='';
try{$socialArticleUrl=content_studio_article_public_url($article);}catch(Throwable){}
$socialArticleUrlDisplay=$socialArticleUrl!==''?rawurldecode($socialArticleUrl):'';
$socialPromptContext=$socialTitle;
$websiteImagePrompt="GOOGLE FLOW IMAGE GENERATION PROMPT — WEBSITE ARTICLE HERO\nCreate the actual image; do not summarize, explain, outline, or rewrite the article.\nArticle subject: ".$promptTitle."\nKey themes that the image must accurately reflect:\n".$promptVisualContext."\nVisual direction: First identify the single most important idea in the article, then translate it into one believable, specific photographic scene that communicates that idea instantly. Show a clear main subject in a meaningful real-world setting; use accurate materials, proportions, equipment and context relevant to the subject. Prefer an informative editorial photograph over a generic stock photo. Choose a camera angle that makes the subject unmistakable, with deliberate foreground/background separation, natural realistic lighting, fine material texture and restrained professional color grading. Do not invent product features, labels, measurements, statistics or technical details.\nFormat and framing: wide 16:9 landscape website hero image, subject placed near the center with generous clean negative space and safe margins for responsive cropping. One coherent scene only; no collage, split panels, infographic, diagrams, icons, captions, typography, letters, logos or watermark. Photorealistic, premium industrial/editorial photography, crisp but natural detail.";
$socialImagePrompt="GOOGLE FLOW IMAGE GENERATION PROMPT — SOCIAL MEDIA IMAGE\nGenerate a finished image, not a summary or a text treatment of the article.\nArticle subject: ".$promptTitle."\nSocial post angle: ".$socialPromptContext."\nArticle themes for factual context:\n".$promptVisualContext."\nVisual direction: Create a distinct, attention-stopping visual concept for this social post. Select one strong visual metaphor or one compelling real-world moment that expresses the article's central benefit, problem or decision. Make the main subject immediately recognizable on a phone screen; use a closer, more dynamic camera composition than a website hero, clear subject-background contrast, intentional depth, realistic lighting and polished editorial advertising photography. The scene must be specifically relevant to this article rather than a generic business or warehouse image. Keep all objects and technical details plausible; do not add unsupported claims or fabricated product features.\nFormat and framing: vertical 4:5 portrait social-feed image, strong focal point, uncluttered background, visually balanced safe margins. Create one coherent photograph, not a collage, infographic, chart or poster layout. No text, headline, letters, numbers, logo, watermark or UI elements; Persian copy will be added separately by the publisher.";
?>
<div class="cs-slot-content">
<section class="cs-slot-channel"><div class="cs-slot-channel-head"><span class="cs-channel-mark">W</span><strong>محتوای وب‌سایت</strong></div><div class="cs-slot-title"><small>عنوان مقاله</small><span><?=cms_escape($promptTitle)?></span></div>
<div class="cs-slot-action-row"><span class="cs-view-text-control"><button type="button" class="cs-icon-action cs-view-text-trigger" data-cs-view-text="article">مشاهده متن مقاله</button><div class="cs-view-text-source" data-cs-view-source="article" hidden><?php foreach(($article['sections']??[]) as $section):?><section><h3><?=cms_escape((string)($section['heading']??''))?></h3><p><?=nl2br(cms_escape((string)($section['body']??'')))?></p></section><?php endforeach;?></div></span><span class="cs-prompt-control"><button type="button" class="cs-icon-action cs-prompt-trigger" data-cs-copy-prompt draggable="true" aria-label="کپی یا کشیدن پرامپت تصویر مقاله">پرامپت تصویر مقاله</button><textarea hidden readonly spellcheck="false" aria-label="متن پرامپت تصویر مقاله" data-cs-prompt-text><?=cms_escape($websiteImagePrompt)?></textarea></span></div>
<?php if(is_array($state['website_image']??null)):?><p class="cs-image-ready">تصویر وب‌سایت بارگذاری شده است.</p><?php endif;?>
<form method="post" enctype="multipart/form-data" class="cs-image-upload cs-website-image-upload" data-cs-auto-image-upload><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="upload_image"><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><input type="hidden" name="image_slot" value="website_image"><label class="cs-image-dropzone" tabindex="0" role="button" aria-label="انتخاب یا رهاکردن تصویر مقاله وب‌سایت"><?php if(is_array($state['website_image']??null)&&is_string($state['website_image']['url']??null)&&$state['website_image']['url']!==''):?><img src="<?=cms_escape($state['website_image']['url'])?>" alt="<?=cms_escape((string)($article['title']??''))?>" class="cs-website-image-preview"><?php endif;?><span class="cs-image-dropzone-plus" aria-hidden="true">+</span><small><?=is_array($state['website_image']??null)?'برای تغییر تصویر کلیک کنید یا تصویر جدید را اینجا رها کنید.':'برای افزودن تصویر کلیک کنید یا تصویر را اینجا رها کنید.'?></small><input type="file" name="image" accept="image/jpeg,image/png,image/webp" required></label><small class="cs-image-upload-status" data-cs-image-status aria-live="polite"></small></form>
</section>
<section class="cs-slot-channel cs-slot-social"><div class="cs-slot-channel-head"><span class="cs-channel-mark social">S</span><strong>محتوای شبکه اجتماعی</strong></div><label class="cs-slot-title cs-social-title-field"><small>تیتر ژورنالیستی سوشال</small><input type="text" maxlength="120" value="<?=cms_escape((string)($article['social_title']??''))?>" data-cs-social-title data-article-file="<?=cms_escape($file)?>" data-cs-csrf="<?=cms_escape($csrf)?>" aria-label="تیتر ژورنالیستی سوشال" placeholder="تیتر ژورنالیستی را وارد کنید"></label><small class="cs-social-title-help">یک تیتر مستقل و کوتاه؛ CMS لینک مقاله را اضافه می‌کند و چهار هشتگ فقط در اینستاگرام نمایش داده می‌شود.</small><div class="cs-slot-action-row"><span class="cs-view-text-control"><button type="button" class="cs-icon-action cs-view-text-trigger" data-cs-view-text="social">پیش‌نمایش متن انتشار</button><div class="cs-view-text-source" data-cs-view-source="social" hidden><article class="cs-social-preview-text"><?php foreach(['اینستاگرام'=>'instagram','تلگرام'=>'telegram','بله'=>'bale','ایتا'=>'eitaa','روبیکا'=>'rubika'] as $socialLabel=>$socialPlatform):?><section><strong><?=cms_escape($socialLabel)?></strong><p><?=cms_escape($socialTitle)?></p><p>مشاهده در سایت:</p><?php if($socialArticleUrl!==''):?><p><a href="<?=cms_escape($socialArticleUrl)?>" target="_blank" rel="noopener noreferrer"><?=cms_escape($socialArticleUrlDisplay)?></a></p><?php else:?><p>پیوند پس از تأیید نشانی سایت و نامک مقاله ساخته می‌شود.</p><?php endif;?><?php if($socialPlatform==='instagram'&&$socialHashtags!==[]):?><p class="cs-social-preview-hashtags"><?=cms_escape(implode(' ',array_map(static fn($tag):string=>str_starts_with((string)$tag,'#')?(string)$tag:'#'.(string)$tag,$socialHashtags)))?></p><?php endif;?></section><?php endforeach;?></article></div></span><span class="cs-prompt-control"><button type="button" class="cs-icon-action cs-prompt-trigger" data-cs-copy-prompt draggable="true" aria-label="کپی یا کشیدن پرامپت تصویر سوشال">پرامپت تصویر سوشال</button><textarea hidden readonly spellcheck="false" aria-label="متن پرامپت تصویر سوشال" data-cs-prompt-text><?=cms_escape($socialImagePrompt)?></textarea></span></div>
<?php if(is_array($state['social_image']??null)):?><p class="cs-image-ready">تصویر شبکه اجتماعی بارگذاری شده است.</p><?php endif;?>
<?php $socialDestinationQueue=is_array($state['social_destination_queue']??null)?$state['social_destination_queue']:[];if($socialDestinationQueue!==[]):?><p class="cs-image-ready">تحویل به سایت مقصد: <?=cms_escape((string)($socialDestinationQueue['status']??'queued'))?> · زمان صف: <?=cms_escape((string)($socialDestinationQueue['schedule_at']??''))?></p><small>مدیریت ارسال، لغو و تلاش مجدد این پست در بخش «شبکه‌های اجتماعی» سایت مقصد انجام می‌شود.</small><?php endif;?>
<form method="post" enctype="multipart/form-data" class="cs-image-upload cs-social-image-upload" data-cs-auto-image-upload><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="upload_image"><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><input type="hidden" name="image_slot" value="social_image"><label class="cs-image-dropzone" tabindex="0" role="button" aria-label="انتخاب یا رهاکردن تصویر شبکه اجتماعی"><?php if(is_array($state['social_image']??null)&&is_string($state['social_image']['url']??null)&&$state['social_image']['url']!==''):?><img src="<?=cms_escape($state['social_image']['url'])?>" alt="<?=cms_escape((string)($article['title']??''))?>" class="cs-social-image-preview"><?php endif;?><span class="cs-image-dropzone-plus" aria-hidden="true">+</span><small><?=is_array($state['social_image']??null)?'برای تغییر تصویر کلیک کنید یا تصویر جدید را اینجا رها کنید.':'برای افزودن تصویر کلیک کنید یا تصویر را اینجا رها کنید.'?></small><input type="file" name="image" accept="image/jpeg,image/png,image/webp" required></label><small class="cs-image-upload-status" data-cs-image-status aria-live="polite"></small></form>
</section></div>

<?php else:?><div class="cs-slot-empty"><strong>سفارش در انتظار تحویل</strong><small>پس از تحویل مقاله از ChatGPT، این جایگاه به فرم بارگذاری تصاویر تبدیل می‌شود.</small></div><?php endif;?>
</article><?php endfor;?></div></section>
</div>



</main><?php require dirname(__DIR__,2).'/admin/layout-end.php';?></body></html>
