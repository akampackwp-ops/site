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
$activeTab=$_POST['tab']??$_GET['tab']??'orders';if(!in_array($activeTab,['orders','connections'],true))$activeTab='orders';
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
  }elseif($action==='save_schedule_settings'){
   cms_require_permission('settings.manage');$settings=content_studio_social_schedule_save($_POST);$notice='برنامه ارسال ذخیره شد؛ تعداد نوبت روزانه: '.(int)$settings['posts_per_day'];
  }elseif($action==='create_order'){
   $qty=filter_var($_POST['quantity']??null,FILTER_VALIDATE_INT);$kind=$_POST['content_type']??'both';$notes=$_POST['notes']??'';
   if(!is_int($qty)||!is_string($kind)||!is_string($notes))throw new InvalidArgumentException('اطلاعات سفارش معتبر نیست.');
   $o=content_studio_create_order($qty,$kind,$notes,[]);$notice='درخواست مقاله در صف مرکزی ثبت شد: '.$o['order_id'];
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
    content_studio_json_write($path,$article);$notice=$slot==='website_image'?'تصویر وب‌سایت ذخیره شد.':'تصویر شبکه اجتماعی ذخیره شد.';
   }finally{content_studio_queue_control_unlock($queueLock);}
  }elseif($action==='create_draft'){
   $file=$_POST['article_file']??'';if(!is_string($file))throw new InvalidArgumentException('شناسه مقاله معتبر نیست.');
   $article=content_studio_json_read(content_studio_article_path($file));$created=content_studio_create_cms_draft(cms_auth_db(),(int)$actor['id'],$article,$file);
   $notice='پیش‌نویس مقاله در بخش مقالات CMS ساخته شد: '.$created['public_id'];
  }elseif($action==='schedule_social'){
   $file=$_POST['article_file']??'';$when=$_POST['schedule_at']??'';if(!is_string($file)||!is_string($when))throw new InvalidArgumentException('اطلاعات زمان‌بندی معتبر نیست.');
   $article=content_studio_json_read(content_studio_article_path($file));$type=$_POST['queue_type']??'social';if(!is_string($type))throw new InvalidArgumentException('نوع صف معتبر نیست.');content_studio_schedule_save($article,$file,$when,$type);$notice='محتوا در صف JSON زمان‌بندی ثبت شد.';
  }elseif($action==='retry_social_queue'){
   $queueFile=$_POST['queue_file']??'';if(!is_string($queueFile))throw new InvalidArgumentException('شناسه صف معتبر نیست.');$retried=content_studio_queue_retry($queueFile);$notice='ارسال مجدد برای '.implode('، ',$retried['channels']).' در صف قرار گرفت.';
  }elseif($action==='cancel_queue'){
   $queueFile=$_POST['queue_file']??'';if(!is_string($queueFile))throw new InvalidArgumentException('شناسه صف معتبر نیست.');$cancelled=content_studio_queue_cancel($queueFile);$notice='زمان‌بندی لغو شد: '.$cancelled['title'];
  }else throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
 }catch(Throwable $e){error_log('Content Studio operation failed: '.get_class($e).' / '.$e->getMessage());$error=$e instanceof InvalidArgumentException||get_class($e)==='RuntimeException'?$e->getMessage():'عملیات انجام نشد. مجوزها و گزارش خطای سرور را بررسی کنید.';}
}
content_studio_config();$socialConnections=content_studio_social_connections_summary();$scheduleSettings=content_studio_social_schedule_read();
$csrf=cms_csrf_token();$asset=CMS_BASE_PATH.'/admin/modules.php?module=content_studio&module_asset=';
?><!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>استودیو محتوا</title>
<link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/assets/typography.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/style-panel1.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/admin-common.css'))?>"><link rel="stylesheet" href="<?=cms_escape($asset.'style.css')?>">
<script src="<?=cms_escape($asset.'script.js')?>" defer></script></head><body>
<?php $adminUser=$actor;$activeSection='module-content_studio';$adminTitle='استودیو محتوا';require dirname(__DIR__,2).'/admin/layout-start.php';?>
<main class="content-studio">
<header class="cs-head"><div><p class="eyebrow">مدیریت سفارش و محتوای هوشمند</p><h1>استودیو محتوا</h1><p>درخواست مقاله در صف مرکزی ثبت می‌شود و خروجی پس از آماده‌شدن به‌صورت خودکار دریافت خواهد شد.</p></div></header>
<?php if($notice!==''):?><div class="cs-notice success" role="status"><?=cms_escape($notice)?></div><?php endif;?><?php if($error!==''):?><div class="cs-notice error" role="alert"><?=cms_escape($error)?></div><?php endif;?>
<nav class="cs-tabs" aria-label="بخش‌های استودیو محتوا">
<a href="?module=content_studio&amp;tab=orders" class="cs-tab<?= $activeTab==='orders'?' is-active':'' ?>"<?= $activeTab==='orders'?' aria-current="page"':'' ?>>سفارش‌ها</a>
<a href="?module=content_studio&amp;tab=connections" class="cs-tab<?= $activeTab==='connections'?' is-active':'' ?>"<?= $activeTab==='connections'?' aria-current="page"':'' ?>>اتصالات</a>
</nav>
<div class="cs-tab-content" data-cs-tab-panel="connections"<?= $activeTab==='connections'?'':' hidden' ?>>
<section class="cs-panel"><div class="cs-panel-head"><div><p class="eyebrow">اتصال شبکه‌ها</p><h2>حساب‌های انتشار</h2><p>الگوی اتصال از s-main پیاده‌سازی شده است: اینستاگرام از طریق Chirpie و تلگرام، ایتا، بله و روبیکا. کلیدها با AES-256-GCM در فضای خصوصی رمزنگاری می‌شوند. ابتدا اتصال را ذخیره کنید؛ سپس برای پیام‌رسان‌ها پیام آزمایشی بفرستید و برای اینستاگرام حساب‌های فعال Chirpie را دریافت کنید. ارسال واقعی از طریق worker اختصاصی همین ماژول انجام می‌شود.</p></div></div>
<form method="post" class="cs-social-connections"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="connections"><input type="hidden" name="action" value="save_social_connections">
<div class="cs-social-grid"><?php foreach(content_studio_social_platforms() as $platform=>$meta):$saved=$socialConnections[$platform]??[];$instagram=$platform==='instagram';?>
<div class="cs-social-card"><div class="cs-social-card-head"><strong><?=cms_escape($meta['label'])?></strong><label class="cs-toggle"><input type="checkbox" name="channels[<?=cms_escape($platform)?>][enabled]" value="1" <?=!empty($saved['enabled'])?'checked':''?>><span>فعال</span></label><small><?=!empty($saved['configured'])?'اطلاعات اتصال ذخیره شده':'هنوز متصل نشده'?></small></div>
<label><?= $instagram?'شناسه حساب اینستاگرام':'شناسه یا آیدی کانال' ?><?php if($instagram&&!empty($saved['accounts'])):?><select name="channels[<?=cms_escape($platform)?>][account_id]"><option value="">انتخاب حساب اینستاگرام</option><?php foreach($saved['accounts'] as $account):?><option value="<?=cms_escape((string)$account['id'])?>" <?=((string)($saved['target']??''))===(string)$account['id']?'selected':''?>><?=cms_escape((string)($account['username']??$account['display_name']??$account['id']))?> · <?=cms_escape((string)$account['id'])?></option><?php endforeach;?></select><?php else:?><input name="channels[<?=cms_escape($platform)?>][<?= $instagram?'account_id':'channel_id' ?>]" dir="ltr" maxlength="512" value="<?=cms_escape((string)($saved['target']??''))?>" placeholder="<?= $instagram?'شناسه حساب از Chirpie':'شناسه کانال یا Chat ID' ?>"><?php endif;?></label>
<label><?= $instagram?'کلید API سرویس Chirpie':'توکن ربات / سرویس' ?><input type="password" name="channels[<?=cms_escape($platform)?>][<?= $instagram?'api_key':'token' ?>]" dir="ltr" maxlength="4096" autocomplete="new-password" placeholder="<?=!empty($saved['configured'])?'کلید ذخیره شده؛ برای حفظ آن خالی بگذارید':'کلید اتصال را وارد کنید'?>"></label><?php if(!$instagram):?><button class="cs-secondary cs-test-connection" type="submit" name="test_platform" value="<?=cms_escape($platform)?>" <?=empty($saved['configured'])?'disabled':''?>>ارسال پیام آزمایشی</button><?php endif;?>
</div><?php endforeach;?></div><button class="cs-secondary" type="submit">ذخیره اتصال شبکه‌ها</button></form><form method="post" class="cs-refresh-instagram"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="tab" value="connections"><input type="hidden" name="action" value="refresh_instagram_accounts"><button class="cs-secondary" type="submit">دریافت حساب‌های فعال اینستاگرام از Chirpie</button></form></section>
</div>
<div class="cs-tab-content" data-cs-tab-panel="orders"<?= $activeTab==='orders'?'':' hidden' ?>>
<section class="cs-panel cs-order-panel"><div class="cs-panel-head"><div><p class="eyebrow">تولید محتوای هوشمند</p><h2>درخواست ۱۰ مقاله</h2><p>هر بار ۱۰ جایگاه خالی برای دریافت خروجی ChatGPT آماده می‌شود. پس از آماده‌شدن محتوا، اطلاعات هر مقاله در جایگاه خودش نمایش داده خواهد شد.</p></div><span class="cs-capacity"><strong>۱۰</strong><small>جایگاه ثابت</small></span></div>
<form method="post" class="cs-order-form cs-order-compact"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="create_order"><input type="hidden" name="quantity" value="10"><input type="hidden" name="content_type" value="both">
<label class="wide">توضیحات تکمیلی سفارش<textarea name="notes" rows="2" maxlength="4000" placeholder="موضوعات، اولویت‌ها یا نکات اختصاصی سفارش…"></textarea></label><button class="cs-primary" type="submit">ارسال سفارش ۱۰ مقاله به ChatGPT</button></form></section>
<section class="cs-slot-section"><div class="cs-slot-section-head"><div><p class="eyebrow">جایگاه‌های تولید محتوا</p><h2>مقاله‌های در انتظار دریافت</h2></div><span class="cs-slot-count">۰ از ۱۰ تکمیل‌شده</span></div>
<div class="cs-slot-list"><?php for($slot=1;$slot<=10;$slot++):?>
<article class="cs-slot-card">
<header class="cs-slot-head"><div class="cs-slot-number"><?=str_pad((string)$slot,2,'0',STR_PAD_LEFT)?></div><div class="cs-slot-heading"><strong>جایگاه مقاله <?=$slot?></strong><small>پس از دریافت خروجی ChatGPT، اطلاعات این ردیف تکمیل می‌شود.</small></div><span class="cs-slot-state">خالی · آماده دریافت</span></header>
<div class="cs-slot-content">
<section class="cs-slot-channel"><div class="cs-slot-channel-head"><span class="cs-channel-mark">W</span><strong>محتوای وب‌سایت</strong></div><div class="cs-slot-title"><small>عنوان مقاله</small><span>پس از تولید نمایش داده می‌شود</span></div>
<div class="cs-slot-image"><div class="cs-image-placeholder"><span class="cs-image-symbol">＋</span><strong>تصویر مقاله</strong><small>تصویر را بعداً انتخاب و بارگذاری می‌کنید</small></div><div class="cs-image-prompt"><span>پرامپت تصویر وب‌سایت</span><button type="button" class="cs-prompt-button" disabled>پس از دریافت از ChatGPT</button></div></div>
<div class="cs-slot-tools"><button type="button" class="cs-icon-action" disabled title="مشاهده متن کامل مقاله"><span>▤</span> متن مقاله</button><button type="button" class="cs-icon-action" disabled title="مشاهده دسته‌بندی"><span>▦</span> دسته‌بندی</button></div></section>
<section class="cs-slot-channel cs-slot-social"><div class="cs-slot-channel-head"><span class="cs-channel-mark social">S</span><strong>محتوای شبکه اجتماعی</strong></div><div class="cs-slot-title"><small>عنوان شبکه اجتماعی</small><span>پس از تولید نمایش داده می‌شود</span></div>
<div class="cs-slot-image"><div class="cs-image-placeholder"><span class="cs-image-symbol">＋</span><strong>تصویر شبکه اجتماعی</strong><small>تصویر را بعداً انتخاب و بارگذاری می‌کنید</small></div><div class="cs-image-prompt"><span>پرامپت تصویر شبکه اجتماعی</span><button type="button" class="cs-prompt-button" disabled>پس از دریافت از ChatGPT</button></div></div>
<div class="cs-slot-tools"><button type="button" class="cs-icon-action" disabled title="مشاهده متن شبکه اجتماعی"><span>☰</span> متن سوشال</button></div></section>
</div></article><?php endfor;?></div></section>
</div>

<section class="cs-panel" data-cs-tab-panel="orders"<?= $activeTab==='orders'?'':' hidden' ?>><div class="cs-panel-head"><div><p class="eyebrow">برنامه انتشار شبکه‌ها</p><h2>تنظیمات زمان‌بندی خودکار</h2><p>ساعت‌ها به وقت منطقه زمانی انتخاب‌شده هستند. تعداد ساعت‌ها برابر تعداد نوبت‌های روزانه است؛ هر نوبت فقط یک محتوای صف می‌گیرد. worker ماژول در ساعت‌های مقرر صف را ارسال می‌کند؛ اجرای خودکار به فعال‌بودن Cron روی سرور نیاز دارد.</p></div></div>
<form method="post" class="cs-order-form cs-schedule-settings"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="save_schedule_settings">
<label class="cs-check-field"><input type="checkbox" name="enabled" value="1" <?=!empty($scheduleSettings['enabled'])?'checked':''?>> فعال‌سازی زمان‌بندی خودکار شبکه‌های اجتماعی</label>
<label>تاریخ شروع ارسال<input type="date" name="start_date" value="<?=cms_escape((string)($scheduleSettings['start_date']??date('Y-m-d')))?>" required></label>
<label>منطقه زمانی (IANA)<input name="timezone" dir="ltr" value="<?=cms_escape((string)($scheduleSettings['timezone']??'Asia/Tehran'))?>" placeholder="Asia/Tehran" required><small>مثلاً Asia/Tehran یا Europe/Berlin</small></label>
<label class="wide">ساعت‌های ارسال روزانه<input name="times" data-cs-times dir="ltr" value="<?=cms_escape(implode(', ',is_array($scheduleSettings['times']??null)?$scheduleSettings['times']:[]))?>" placeholder="09:00, 13:00, 18:00"><small>ساعت‌ها را با کاما جدا کن. برای سه ارسال در روز، سه ساعت وارد کن.</small></label>
<div class="cs-schedule-summary">تعداد ارسال روزانه: <strong data-cs-count><?=count(is_array($scheduleSettings['times']??null)?$scheduleSettings['times']:[])?></strong></div>
<button class="cs-secondary" type="submit">ذخیره برنامه ارسال</button></form></section>

</main><?php require dirname(__DIR__,2).'/admin/layout-end.php';?></body></html>
