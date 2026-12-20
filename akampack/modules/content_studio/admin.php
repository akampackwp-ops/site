<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/assets.php';
require_once dirname(__DIR__,2).'/app/authorization.php';
require_once dirname(__DIR__,2).'/app/content_repository.php';
require_once dirname(__DIR__,2).'/app/media_repository.php';
require_once __DIR__.'/lib.php';
require_once __DIR__.'/publisher.php';

cms_admin_security_headers();
if(!in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD','POST'],true)){header('Allow: GET, HEAD, POST');http_response_code(405);exit('روش درخواست مجاز نیست.');}
$actor=cms_require_permission('content.manage');content_studio_storage_bootstrap();
$activeTab=$_POST['tab']??$_GET['tab']??'orders';if(!in_array($activeTab,['orders','connections','social'],true))$activeTab='orders';
$notice='';$error='';
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
 if(!cms_csrf_valid($_POST['csrf']??null)){http_response_code(403);exit('درخواست معتبر نیست.');}
 try{
  $action=$_POST['action']??'';
  if($action==='save_social_connections'&&isset($_POST['test_platform'])){
   cms_require_permission('settings.manage');$platform=$_POST['test_platform'];if(!is_string($platform))throw new InvalidArgumentException('شبکه انتخاب‌شده معتبر نیست.');
   content_studio_social_test_connection($platform);$notice='پیام آزمایشی با موفقیت ارسال شد؛ دریافت آن را در کانال بررسی کنید.';
  }elseif($action==='save_social_connections'){
   cms_require_permission('settings.manage');$channels=$_POST['channels']??[];if(!is_array($channels))throw new InvalidArgumentException('تنظیمات شبکه‌ها معتبر نیست.');
   content_studio_social_connections_save($channels);$notice='تنظیمات اتصال شبکه‌های اجتماعی به‌صورت امن ذخیره شد.';
  }elseif($action==='refresh_instagram_accounts'){
   cms_require_permission('settings.manage');$accounts=content_studio_social_refresh_instagram_accounts();$notice='حساب‌های فعال اینستاگرام دریافت شد: '.count($accounts).' حساب.';
  }elseif($action==='refresh_shared_indexes'){
   if(function_exists('set_time_limit'))@set_time_limit(180);
   $indexes=content_studio_publish_shared_indexes();
   $notice='مراجع مشترک به‌روز شد؛ موضوعات: '.(int)($indexes['topics']??0).'، محتوای منتشرشده: '.(int)($indexes['content']??0).'، دسته‌بندی‌های CMS: '.(int)($indexes['categories']??0).'، سوابق مقاله: '.(int)($indexes['registry_articles']??0).'، بازخوردها: '.(int)($indexes['feedback_items']??0).'.';if(empty($indexes['categories_available']))$notice.=' هشدار: سامانه دسته‌بندی CMS در دسترس نیست؛ مقاله بدون دسته‌بندی ساخته خواهد شد.';if(empty($indexes['registry_initialized']))$notice.=' هشدار: Registry هنوز از داده واقعی CMS مقداردهی نشده است.';if(!empty($indexes['content_inventory_truncated']))$notice.=' هشدار: فهرست URLهای سایت ناقص است؛ لینک‌سازی داخلی کامل نیست.';if(!empty($indexes['social_posts_truncated']))$notice.=' هشدار: بخشی از سابقه کپشن‌ها در متن سفارش مدل نمایش داده نمی‌شود؛ کنترل نهایی با آرشیو کامل محلی انجام می‌شود.';if(!empty($indexes['registry_truncated'])&&!empty($indexes['articles_truncated']))$notice.=' هشدار: فهرست نمایشی مقاله‌های Registry کوتاه شده است؛ برای کنترل موضوعات از topic-index استفاده می‌شود.';
  }elseif($action==='start_batch'){
   if(function_exists('set_time_limit'))@set_time_limit(180);
   $started=content_studio_batch_start();$github=$started['github']??[];$notice=!empty($started['adopted_legacy'])?'چرخه قبلی با پنج سفارش موجود بازیابی شد و وضعیت ارسال آن‌ها به GitHub بررسی شد.':(($started['already_started']??false)?'چرخه پنج‌تایی از قبل فعال است؛ سفارش‌های ارسال‌نشده دوباره بررسی شدند.':'پنج سفارش مستقل ساخته شد و ارسال آن‌ها به GitHub آغاز شد.');
   if(!empty($github['failed'])||!empty($github['pending']))$notice.=' ارسال '.count(array_unique(array_merge($github['failed']??[],$github['pending']??[]))).' سفارش هنوز در GitHub تأیید نشده است؛ تلاش مجدد از همین دکمه ممکن است.';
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
   $completed=content_studio_batch_finalize((int)$actor['id']);$notice='پنج مقاله در CMS و صف‌های وب‌سایت و سوشال ثبت شدند؛ پنج سفارش جدید نیز ساخته و برای ارسال به GitHub در صف قرار گرفتند.';
   if(!empty($completed['github']['failed'])||!empty($completed['github']['pending']))$notice.=' ارسال '.count(array_unique(array_merge($completed['github']['failed']??[],$completed['github']['pending']??[]))).' سفارش هنوز در GitHub تأیید نشده است و از همان دکمه قابل تلاش مجدد است.';
  }elseif($action==='retry_social_queue'){
   $queueFile=$_POST['queue_file']??'';if(!is_string($queueFile))throw new InvalidArgumentException('شناسه صف معتبر نیست.');$retried=content_studio_queue_retry($queueFile);$notice='ارسال مجدد برای '.implode('، ',$retried['channels']).' در صف قرار گرفت.';
  }elseif($action==='retry_website_queue'){
   $queueFile=$_POST['queue_file']??'';if(!is_string($queueFile))throw new InvalidArgumentException('شناسه صف معتبر نیست.');$retried=content_studio_queue_website_retry(cms_auth_db(),$queueFile);$notice=!empty($retried['reconciled'])?'انتشار قبلی در CMS تأیید شد و صف با نتیجه منتشرشده همگام شد.':'انتشار وب‌سایت پس از بررسی وضعیت CMS دوباره در صف قرار گرفت.';
  }elseif($action==='cancel_queue'){
   $queueFile=$_POST['queue_file']??'';if(!is_string($queueFile))throw new InvalidArgumentException('شناسه صف معتبر نیست.');$cancelled=content_studio_queue_cancel($queueFile);$notice='زمان‌بندی لغو شد: '.$cancelled['title'];
  }else throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
 }catch(Throwable $e){error_log('Content Studio operation failed: '.get_class($e).' / '.$e->getMessage());$error=$e instanceof InvalidArgumentException||get_class($e)==='RuntimeException'?$e->getMessage():'عملیات انجام نشد. مجوزها و گزارش خطای سرور را بررسی کنید.';}
}
content_studio_config();$slotSettings=content_studio_slot_settings();$slotStatus=content_studio_batch_state_read();$socialConnections=content_studio_social_connections_summary();
$allArticles=content_studio_articles();
$allActiveArticles=array_values(array_filter($allArticles,static fn(array $article):bool=>empty($article['state']['completed_at'])&&empty($article['feedback']['archived'])&&empty($article['feedback']['deleted'])));
$batchOrderIds=is_array($slotStatus['order_ids']??null)?$slotStatus['order_ids']:[];
$legacyOrders=($slotStatus['status']??'idle')==='idle'?array_values(array_filter(cms_order_chatgpt_local_orders('content_studio'),static fn(array $order):bool=>!in_array(($order['status']??''),['cancelled','rejected','completed','superseded'],true))):[];
$legacyOrderIds=[];foreach($legacyOrders as $legacyOrder){$legacyId=$legacyOrder['order_id']??null;if(is_string($legacyId)&&preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/D',$legacyId)===1)$legacyOrderIds[$legacyId]=true;}
$legacyBatchDetected=$batchOrderIds===[]&&($allActiveArticles!==[]||$legacyOrderIds!==[]);
$slotArticles=$batchOrderIds!==[]?array_values(array_filter($allArticles,static fn(array $article):bool=>in_array((string)($article['order_id']??''),$batchOrderIds,true)&&empty($article['feedback']['archived'])&&empty($article['feedback']['deleted']))):$allActiveArticles;
if($batchOrderIds!==[])usort($slotArticles,static fn(array $a,array $b):int=>array_search((string)($a['order_id']??''),$batchOrderIds,true)<=>array_search((string)($b['order_id']??''),$batchOrderIds,true));
$displaySlotCount=in_array(($slotStatus['status']??'idle'),['creating','publishing','active','finalizing'],true)||(($slotStatus['status']??'idle')==='idle'&&count($legacyOrderIds)===5)?5:count($slotArticles);
$batchReady=count($slotArticles)===5;$batchGithubReady=empty($slotStatus['github_failed']);$batchSocialReady=content_studio_social_enabled_channels()!==[];
if($batchReady)foreach($slotArticles as $batchArticle)if(!is_array($batchArticle['state']['website_image']??null)||!is_array($batchArticle['state']['social_image']??null)){$batchReady=false;break;}
$csrf=cms_csrf_token();$asset=CMS_BASE_PATH.'/admin/modules.php?module=content_studio&module_asset=';
?><!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>استودیو محتوا</title>
<link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/assets/typography.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/style-panel1.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/admin-common.css'))?>"><link rel="stylesheet" href="<?=cms_escape($asset.'style.css')?>">
<script src="<?=cms_escape($asset.'script.js')?>" defer></script></head><body>
<?php $adminUser=$actor;$activeSection='module-content_studio';$adminTitle='استودیو محتوا';require dirname(__DIR__,2).'/admin/layout-start.php';?>
<main class="content-studio">
<header class="cs-head"><div><p class="eyebrow">مدیریت سفارش و محتوای هوشمند</p><h1>استودیو محتوا</h1><p>با شروع ساخت، پنج سفارش مستقل به GitHub ارسال می‌شوند؛ پس از آماده‌شدن هر پنج مقاله، آن‌ها را یکجا ثبت نهایی و چرخه بعدی را آغاز کنید.</p></div></header>
<?php if($notice!==''):?><div class="cs-notice success" role="status"><?=cms_escape($notice)?></div><?php endif;?><?php if($error!==''):?><div class="cs-notice error" role="alert"><?=cms_escape($error)?></div><?php endif;?>
<nav class="cs-tabs" aria-label="بخش‌های استودیو محتوا">
<a href="?module=content_studio&amp;tab=orders" class="cs-tab<?= $activeTab==='orders'?' is-active':'' ?>"<?= $activeTab==='orders'?' aria-current="page"':'' ?>>سفارش‌ها</a>
<a href="?module=content_studio&amp;tab=social" class="cs-tab<?= $activeTab==='social'?' is-active':'' ?>"<?= $activeTab==='social'?' aria-current="page"':'' ?>>ارسال سوشال</a>
<a href="?module=content_studio&amp;tab=connections" class="cs-tab<?= $activeTab==='connections'?' is-active':'' ?>"<?= $activeTab==='connections'?' aria-current="page"':'' ?>>اتصالات</a>
</nav>
<div class="cs-tab-content" data-cs-tab-panel="connections"<?= $activeTab==='connections'?'':' hidden' ?>>
<section class="cs-panel"><div class="cs-panel-head"><div><p class="eyebrow">اتصال شبکه‌ها</p><h2>حساب‌های انتشار</h2><p>اتصال اینستاگرام از طریق سرویس Chirpie و اتصال تلگرام، ایتا، بله و روبیکا از طریق API همان سرویس انجام می‌شود. کلیدها با AES-256-GCM در فضای خصوصی رمزنگاری می‌شوند. ابتدا اتصال را ذخیره کنید؛ سپس برای پیام‌رسان‌ها پیام آزمایشی بفرستید و برای اینستاگرام حساب‌های فعال Chirpie را دریافت کنید. ارسال واقعی از طریق worker اختصاصی همین ماژول انجام می‌شود.</p></div></div>
<form method="post" class="cs-social-connections"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="connections"><input type="hidden" name="action" value="save_social_connections">
<div class="cs-social-grid"><?php foreach(content_studio_social_platforms() as $platform=>$meta):$saved=$socialConnections[$platform]??[];$instagram=$platform==='instagram';?>
<div class="cs-social-card"><div class="cs-social-card-head"><strong><?=cms_escape($meta['label'])?></strong><label class="cs-toggle"><input type="checkbox" name="channels[<?=cms_escape($platform)?>][enabled]" value="1" <?=!empty($saved['enabled'])?'checked':''?>><span>فعال</span></label><small><?=!empty($saved['configured'])?'اطلاعات اتصال ذخیره شده':'هنوز متصل نشده'?></small></div>
<label><?= $instagram?'شناسه حساب اینستاگرام':'شناسه یا آیدی کانال' ?><?php if($instagram&&!empty($saved['accounts'])):?><select name="channels[<?=cms_escape($platform)?>][account_id]"><option value="">انتخاب حساب اینستاگرام</option><?php foreach($saved['accounts'] as $account):?><option value="<?=cms_escape((string)$account['id'])?>" <?=((string)($saved['target']??''))===(string)$account['id']?'selected':''?>><?=cms_escape((string)($account['username']??$account['display_name']??$account['id']))?> · <?=cms_escape((string)$account['id'])?></option><?php endforeach;?></select><?php else:?><input name="channels[<?=cms_escape($platform)?>][<?= $instagram?'account_id':'channel_id' ?>]" dir="ltr" maxlength="512" value="<?=cms_escape((string)($saved['target']??''))?>" placeholder="<?= $instagram?'شناسه حساب از Chirpie':'شناسه کانال یا Chat ID' ?>"><?php endif;?></label>
<label><?= $instagram?'کلید API سرویس Chirpie':'توکن ربات / سرویس' ?><input type="password" name="channels[<?=cms_escape($platform)?>][<?= $instagram?'api_key':'token' ?>]" dir="ltr" maxlength="4096" autocomplete="new-password" placeholder="<?=!empty($saved['configured'])?'کلید ذخیره شده؛ برای حفظ آن خالی بگذارید':'کلید اتصال را وارد کنید'?>"></label><?php if(!$instagram):?><button class="cs-secondary cs-test-connection" type="submit" name="test_platform" value="<?=cms_escape($platform)?>" <?=empty($saved['configured'])?'disabled':''?>>ارسال پیام آزمایشی</button><?php endif;?>
</div><?php endforeach;?></div><button class="cs-secondary" type="submit">ذخیره اتصال شبکه‌ها</button></form><form method="post" class="cs-refresh-instagram"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="connections"><input type="hidden" name="action" value="refresh_instagram_accounts"><button class="cs-secondary" type="submit">دریافت حساب‌های فعال اینستاگرام از Chirpie</button></form></section>
</div>
<div class="cs-tab-content" data-cs-tab-panel="social"<?= $activeTab==='social'?'':' hidden' ?>>
<section class="cs-panel"><div class="cs-panel-head"><div><p class="eyebrow">صف انتشار شبکه‌های اجتماعی</p><h2>ارسال سوشال</h2><p>پست‌ها با زمان انتشار مقاله وب‌سایت هماهنگ هستند و به ترتیب روزانه ارسال می‌شوند.</p></div></div>
<div class="cs-social-queue"><?php $socialQueue=array_values(array_filter(content_studio_queue_items(),static fn(array $item):bool=>($item['queue_type']??'')==='social'));foreach($socialQueue as $queued):$queueStatus=(string)($queued['status']??'');$queueFile=(string)($queued['_file']??'');?><article class="cs-social-queue-item"><div><strong><?=cms_escape((string)($queued['title']??''))?></strong><small><?=cms_escape((string)($queued['schedule_at']??''))?></small><?php if(in_array($queueStatus,['failed','partial_failed'],true)&&preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}-social\.json\z/D',$queueFile)===1&&is_int($queued['retry_count']??0)&&($queued['retry_count']??0)>=0&&($queued['retry_count']??0)<3):?><form method="post" class="cs-queue-retry-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="social"><input type="hidden" name="action" value="retry_social_queue"><input type="hidden" name="queue_file" value="<?=cms_escape($queueFile)?>"><button class="cs-secondary" type="submit">تلاش مجدد شبکه‌های ناموفق</button></form><?php elseif($queueStatus==='needs_review'):?><small>نتیجه ارسال نامشخص است؛ پیش از هر تلاش مجدد، انتشار را در شبکه مقصد بررسی کنید.</small><?php endif;?></div><span class="cs-slot-state"><?=cms_escape($queueStatus)?></span></article><?php endforeach;?><?php if($socialQueue===[]):?><p class="cs-empty-queue">هنوز پستی در صف ارسال سوشال وجود ندارد.</p><?php endif;?></div></section>
<section class="cs-panel"><div class="cs-panel-head"><div><p class="eyebrow">صف انتشار وب‌سایت</p><h2>وضعیت انتشار مقالات</h2><p>بازیابی ابتدا وضعیت و نسخه محتوا را در CMS بررسی می‌کند؛ اگر قبلاً منتشر شده باشد فقط صف را همگام می‌کند و اگر هنوز پیش‌نویس معتبر باشد دوباره در صف قرار می‌دهد.</p></div></div>
<div class="cs-social-queue"><?php $websiteQueue=array_values(array_filter(content_studio_queue_items(),static fn(array $item):bool=>($item['queue_type']??'')==='website'));foreach($websiteQueue as $queued):$queueStatus=(string)($queued['status']??'');$queueFile=(string)($queued['_file']??'');?><article class="cs-social-queue-item"><div><strong><?=cms_escape((string)($queued['title']??''))?></strong><small><?=cms_escape((string)($queued['schedule_at']??''))?></small><?php if(in_array($queueStatus,['failed','needs_review'],true)&&preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}-website\.json\z/D',$queueFile)===1&&is_int($queued['retry_count']??0)&&($queued['retry_count']??0)>=0&&($queued['retry_count']??0)<3):?><form method="post" class="cs-queue-retry-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="social"><input type="hidden" name="action" value="retry_website_queue"><input type="hidden" name="queue_file" value="<?=cms_escape($queueFile)?>"><button class="cs-secondary" type="submit">بررسی و بازیابی انتشار</button></form><?php elseif($queueStatus==='needs_review'):?><small>نتیجه انتشار نامشخص است؛ بازیابی فقط پس از تطبیق وضعیت CMS انجام می‌شود.</small><?php endif;?></div><span class="cs-slot-state"><?=cms_escape($queueStatus)?></span></article><?php endforeach;?><?php if($websiteQueue===[]):?><p class="cs-empty-queue">هنوز موردی در صف انتشار وب‌سایت وجود ندارد.</p><?php endif;?></div></section>
</div>
<div class="cs-tab-content" data-cs-tab-panel="orders"<?= $activeTab==='orders'?'':' hidden' ?>>
<form method="post" class="cs-batch-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="refresh_shared_indexes"><button class="cs-secondary" type="submit">به‌روزرسانی مراجع و فهرست‌های محتوا</button><small>بدون ساخت سفارش جدید، بانک موضوعات، فهرست صفحات منتشرشده، سوابق مقاله‌ها و بازخورد تحریریه را از داده واقعی CMS همگام می‌کند.</small></form>
<?php if(($slotStatus['status']??'idle')==='idle'):?><form method="post" class="cs-batch-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="start_batch"><button class="cs-primary" type="submit"><?=!$legacyBatchDetected?'شروع ساخت ۵ مقاله':'ادامه چرخه سفارش‌های موجود'?></button><small>پنج سفارش مستقل ساخته یا چرخه قدیمی امن بازیابی می‌شود و سفارش‌ها مستقیماً برای GitHub ارسال می‌شوند.</small></form><?php elseif(in_array(($slotStatus['status']??''),['creating','publishing'],true)):?><form method="post" class="cs-batch-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="start_batch"><button class="cs-primary" type="submit">ادامه ساخت و ارسال سفارش‌ها</button></form><?php elseif(($slotStatus['status']??'')==='active'&&!$batchGithubReady):?><form method="post" class="cs-batch-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="start_batch"><button class="cs-secondary" type="submit">تلاش مجدد ارسال سفارش‌ها به GitHub</button></form><?php elseif(($slotStatus['status']??'')==='active'):?><form method="post" class="cs-batch-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="finalize_batch"><button class="cs-primary" type="submit" <?=(!$batchReady||!$batchSocialReady)?'disabled':''?>>ثبت نهایی پنج مقاله و ساخت پنج سفارش جدید</button><small><?=!$batchSocialReady?'ابتدا حداقل یک شبکه اجتماعی را در بخش اتصالات فعال کنید.':($batchReady?'هر پنج مقاله آماده‌اند؛ با ثبت نهایی، پیش‌نویس‌ها و دو صف انتشار ساخته و چرخه بعدی آغاز می‌شود.':'پس از دریافت هر پنج مقاله و بارگذاری دو تصویر برای هرکدام، این دکمه فعال می‌شود.')?></small></form><?php elseif(($slotStatus['status']??'')==='finalizing'):?><form method="post" class="cs-batch-action"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="finalize_batch"><button class="cs-primary" type="submit">ادامه ثبت نهایی</button></form><?php endif;?>
<section class="cs-slot-section"><div class="cs-slot-section-head"><div><p class="eyebrow">جایگاه‌های تولید محتوا</p><h2>مقاله‌های در انتظار دریافت</h2></div><span class="cs-slot-count"><?=cms_escape((string)count($slotArticles))?> از <?=cms_escape((string)$slotSettings['capacity'])?> مقاله تحویل‌شده</span></div>
<div class="cs-slot-list"><?php for($slot=1;$slot<=$displaySlotCount;$slot++):$article=$slotArticles[$slot-1]??null;$file=is_array($article)?(string)($article['_file']??''):'';$state=is_array($article)?($article['state']??[]):[];?>
<article class="cs-slot-card">
<header class="cs-slot-head"><div class="cs-slot-number"><?=str_pad((string)$slot,2,'0',STR_PAD_LEFT)?></div><div class="cs-slot-heading"><strong><?=is_array($article)?cms_escape((string)($article['title']??'مقاله تحویل‌شده')):'جایگاه مقاله '.$slot?></strong><small><?=is_array($article)?'مقاله تحویل شده؛ تصاویر را بارگذاری کنید تا ثبت نهایی پنج‌تایی فعال شود.':'سفارش مستقل در انتظار تحویل ChatGPT است.'?></small></div><span class="cs-slot-state"><?=is_array($article)?(!empty($state['completed_at'])?'ثبت در CMS':'در انتظار ثبت نهایی'):'در انتظار تحویل'?></span></header>
<?php if(is_array($article)):?>
<div class="cs-slot-content">
<section class="cs-slot-channel"><div class="cs-slot-channel-head"><span class="cs-channel-mark">W</span><strong>محتوای وب‌سایت</strong></div><div class="cs-slot-title"><small>عنوان مقاله</small><span><?=cms_escape((string)($article['title']??''))?></span></div>
<details class="cs-slot-tools"><summary class="cs-icon-action">مشاهده متن مقاله</summary><div><?php foreach(($article['sections']??[]) as $section):?><h4><?=cms_escape((string)($section['heading']??''))?></h4><p><?=nl2br(cms_escape((string)($section['body']??'')))?></p><?php endforeach;?></div></details>
<?php if(is_array($state['website_image']??null)):?><p class="cs-image-ready">تصویر وب‌سایت بارگذاری شده است.</p><?php endif;?>
<form method="post" enctype="multipart/form-data" class="cs-image-upload"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="upload_image"><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><input type="hidden" name="image_slot" value="website_image"><label>تصویر مقاله وب‌سایت<input type="file" name="image" accept="image/jpeg,image/png,image/webp" required></label><label>متن جایگزین تصویر<input name="alt_text" maxlength="500" value="<?=cms_escape((string)($article['title']??''))?>"></label><button class="cs-secondary" type="submit">بارگذاری تصویر سایت</button></form>
</section>
<section class="cs-slot-channel cs-slot-social"><div class="cs-slot-channel-head"><span class="cs-channel-mark social">S</span><strong>محتوای شبکه اجتماعی</strong></div><details class="cs-slot-tools"><summary class="cs-icon-action">مشاهده متن سوشال</summary><pre><?=cms_escape((string)json_encode($article['social']??[],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT))?></pre></details>
<?php if(is_array($state['social_image']??null)):?><p class="cs-image-ready">تصویر شبکه اجتماعی بارگذاری شده است.</p><?php endif;?>
<form method="post" enctype="multipart/form-data" class="cs-image-upload"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="orders"><input type="hidden" name="action" value="upload_image"><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><input type="hidden" name="image_slot" value="social_image"><label>تصویر شبکه اجتماعی<input type="file" name="image" accept="image/jpeg,image/png,image/webp" required></label><label>متن جایگزین تصویر<input name="alt_text" maxlength="500" value="<?=cms_escape((string)($article['title']??''))?>"></label><button class="cs-secondary" type="submit">بارگذاری تصویر سوشال</button></form>
</section></div>
<p class="cs-image-ready">این مقاله پس از آماده‌شدن هر پنج مقاله، همراه با بقیه در مرحله ثبت نهایی وارد CMS و صف‌های انتشار می‌شود.</p>
<?php else:?><div class="cs-slot-empty"><strong>سفارش در انتظار تحویل</strong><small>پس از تحویل مقاله از ChatGPT، این جایگاه به فرم بارگذاری تصاویر تبدیل می‌شود.</small></div><?php endif;?>
</article><?php endfor;?></div></section>
</div>



</main><?php require dirname(__DIR__,2).'/admin/layout-end.php';?></body></html>
