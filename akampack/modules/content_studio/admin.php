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
$notice='';$error='';
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
 if(!cms_csrf_valid($_POST['csrf']??null)){http_response_code(403);exit('درخواست معتبر نیست.');}
 try{
  $action=$_POST['action']??'';
  if($action==='save_settings'){
   cms_require_permission('settings.manage');$repo=$_POST['repository']??'';$branch=$_POST['branch']??'main';$token=$_POST['token']??'';
   if(!is_string($repo)||!is_string($branch)||!is_string($token))throw new InvalidArgumentException('اطلاعات اتصال معتبر نیست.');
   content_studio_config_save(trim($repo),trim($branch),trim($token));$notice='اتصال GitHub ذخیره شد. توکن فقط در فضای خصوصی سرور نگهداری می‌شود.';
  }elseif($action==='create_order'){
   $qty=filter_var($_POST['quantity']??null,FILTER_VALIDATE_INT);$kind=$_POST['content_type']??'both';$notes=$_POST['notes']??'';$languages=$_POST['translation_targets']??'';
   if(!is_int($qty)||!is_string($kind)||!is_string($notes)||!is_string($languages))throw new InvalidArgumentException('اطلاعات سفارش معتبر نیست.');
   $targets=array_values(array_filter(array_map('trim',explode(',',$languages)),static fn(string $v):bool=>$v!==''));
   $o=content_studio_create_order($qty,$kind,$notes,$targets);$notice='سفارش در GitHub ثبت شد: '.$o['order_id'];
  }elseif($action==='sync'){
   $result=content_studio_sync();$notice='همگام‌سازی انجام شد؛ '.count($result['orders']).' سفارش بررسی و '.count($result['imported']).' بسته جدید دریافت شد.';
  }elseif(in_array($action,['feedback_like','feedback_dislike','edit_title','archive_article','restore_article'],true)){
   $file=$_POST['article_file']??'';$note=$_POST['feedback_note']??'';$title=$_POST['title']??'';
   if(!is_string($file)||!is_string($note)||!is_string($title))throw new InvalidArgumentException('اطلاعات بازخورد معتبر نیست.');
   $feedbackAction=['feedback_like'=>'like','feedback_dislike'=>'dislike','edit_title'=>'edit_title','archive_article'=>'archive','restore_article'=>'restore'][$action];
   content_studio_article_feedback_action($file,$feedbackAction,trim($note),$title);
   $notice=['like'=>'بازخورد مثبت ثبت شد و در حافظه مشترک قرار گرفت.','dislike'=>'بازخورد منفی ثبت شد و برای سفارش‌های بعدی لحاظ می‌شود.','edit_title'=>'عنوان مقاله و حافظه موضوعات به‌روزرسانی شد.','archive'=>'مقاله بایگانی شد؛ سابقه و بازخورد آن حفظ شده است.','restore'=>'مقاله از بایگانی خارج شد.'][$feedbackAction];
  }elseif($action==='upload_image'){
   cms_require_permission('media.manage');$file=$_POST['article_file']??'';$slot=$_POST['image_slot']??'';$alt=$_POST['alt_text']??'';
   if(!is_string($file)||!is_string($slot)||!in_array($slot,['website_image','social_image'],true)||!is_string($alt))throw new InvalidArgumentException('اطلاعات تصویر معتبر نیست.');
   $path=content_studio_article_path($file);$article=content_studio_json_read($path);if($slot==='website_image'&&(is_array($article['state']['cms_draft']??null)||!empty($article['state']['website_schedule_at'])))throw new InvalidArgumentException('تصویر وب‌سایت پس از ساخت پیش‌نویس یا ورود به صف قابل‌جایگزینی نیست.');if($slot==='social_image'&&!empty($article['state']['social_schedule_at']))throw new InvalidArgumentException('تصویر شبکه اجتماعی پس از ورود به صف قابل‌جایگزینی نیست.');$upload=$_FILES['image']??null;
   if(!is_array($upload)||($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new InvalidArgumentException('تصویر به‌درستی دریافت نشد.');
   $media=cms_media_repository_create(cms_auth_db(),(int)$actor['id'],$upload,$alt);
   $article['state'][$slot]=['public_id'=>$media['public_id'],'url'=>CMS_BASE_PATH.'/media.php?id='.rawurlencode($media['public_id']),'alt_text'=>$alt,'mime_type'=>$media['mime_type'],'saved_at'=>gmdate(DATE_ATOM)];
   content_studio_json_write($path,$article);$notice=$slot==='website_image'?'تصویر وب‌سایت ذخیره شد.':'تصویر شبکه اجتماعی ذخیره شد.';
  }elseif($action==='create_draft'){
   $file=$_POST['article_file']??'';if(!is_string($file))throw new InvalidArgumentException('شناسه مقاله معتبر نیست.');
   $article=content_studio_json_read(content_studio_article_path($file));$created=content_studio_create_cms_draft(cms_auth_db(),(int)$actor['id'],$article,$file);
   $notice='پیش‌نویس مقاله در بخش مقالات CMS ساخته شد: '.$created['public_id'];
  }elseif($action==='schedule_social'){
   $file=$_POST['article_file']??'';$when=$_POST['schedule_at']??'';if(!is_string($file)||!is_string($when))throw new InvalidArgumentException('اطلاعات زمان‌بندی معتبر نیست.');
   $article=content_studio_json_read(content_studio_article_path($file));$type=$_POST['queue_type']??'social';if(!is_string($type))throw new InvalidArgumentException('نوع صف معتبر نیست.');content_studio_schedule_save($article,$file,$when,$type);$notice='محتوا در صف JSON زمان‌بندی ثبت شد.';
  }else throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
 }catch(Throwable $e){error_log('Content Studio operation failed: '.get_class($e).' / '.$e->getMessage());$error=$e instanceof InvalidArgumentException||get_class($e)==='RuntimeException'?$e->getMessage():'عملیات انجام نشد. مجوزها و گزارش خطای سرور را بررسی کنید.';}
}
$config=content_studio_config();$orders=[];$articles=[];$queue=[];
try{
 $articles=content_studio_articles();
 if(($config['repository']??'')!==''){
  foreach(content_studio_github_directory('.kaveh/orders')as$f){if(!str_starts_with((string)($f['name']??''),'content-studio-')||(string)($f['name']??'')==='content-studio-topic-index.json')continue;try{$order=content_studio_github_file_read((string)$f['path'])['data'];if(($order['module']??'')==='content_studio')$orders[]=$order;}catch(Throwable $e){$orders[]=['order_id'=>(string)($f['name']??''),'status'=>'unreadable'];}}
  usort($orders,static fn(array$a,array$b):int=>strcmp((string)($b['created_at']??''),(string)($a['created_at']??'')));
 }
}catch(Throwable $e){$error=$error!==''?$error:'خواندن اطلاعات انجام نشد؛ اتصال GitHub یا فضای خصوصی را بررسی کنید.';}
try{$queue=content_studio_queue_items();}catch(Throwable $e){$error=$error!==''?$error:'خواندن صف انتشار انجام نشد.';}
$csrf=cms_csrf_token();$asset=CMS_BASE_PATH.'/admin/modules.php?module=content_studio&module_asset=';
?><!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>استودیو محتوا</title>
<link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/assets/typography.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/style-panel1.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/admin-common.css'))?>"><link rel="stylesheet" href="<?=cms_escape($asset.'style.css')?>">
<script src="<?=cms_escape($asset.'script.js')?>" defer></script></head><body>
<?php $adminUser=$actor;$activeSection='module-content_studio';$adminTitle='استودیو محتوا';require dirname(__DIR__,2).'/admin/layout-start.php';?>
<main class="content-studio">
<header class="cs-head"><div><p class="eyebrow">مدیریت سفارش و محتوای هوشمند</p><h1>استودیو محتوا</h1><p>سفارش‌ها در GitHub ثبت می‌شوند؛ بسته‌های آماده در اینجا دریافت و به محتوای CMS تبدیل می‌شوند.</p></div><form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><button name="action" value="sync" class="cs-primary">همگام‌سازی و دریافت سفارش‌ها</button></form></header>
<?php if($notice!==''):?><div class="cs-notice success" role="status"><?=cms_escape($notice)?></div><?php endif;?><?php if($error!==''):?><div class="cs-notice error" role="alert"><?=cms_escape($error)?></div><?php endif;?>
<div class="cs-stats"><div><span>سفارش‌های GitHub</span><strong><?=count($orders)?></strong></div><div><span>مقاله‌های دریافت‌شده</span><strong><?=count($articles)?></strong></div><div><span>پیش‌نویس‌های CMS</span><strong><?=count(array_filter($articles,static fn(array$a):bool=>is_array($a['state']['cms_draft']??null)))?></strong></div></div>
<section class="cs-panel"><div class="cs-panel-head"><div><p class="eyebrow">ثبت درخواست جدید</p><h2>سفارش محتوا</h2></div></div>
<form method="post" class="cs-order-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="create_order">
<label>تعداد مقاله<input type="number" name="quantity" min="1" max="100" value="10" required></label>
<input type="hidden" name="content_type" value="both"><div class="cs-order-kind"><strong>مقاله وب‌سایت + محتوای شبکه‌های اجتماعی</strong><small>برای هر مقاله دو تصویر مستقل ثبت خواهد شد.</small></div>
<label>زبان‌های ترجمه<input name="translation_targets" dir="ltr" placeholder="de, en, ar"><small>کد زبان‌ها را با ویرگول جدا کنید؛ متن ترجمه در ماژول چندزبانه تولید می‌شود.</small></label>
<label class="wide">توضیحات تکمیلی<textarea name="notes" rows="3" maxlength="4000" placeholder="موضوعات، اولویت‌ها یا نکات اختصاصی سفارش…"></textarea></label><button class="cs-primary" type="submit">ثبت سفارش در GitHub</button></form></section>
<section class="cs-panel"><div class="cs-panel-head"><div><p class="eyebrow">اتصال مخزن مشترک</p><h2>تنظیمات GitHub</h2><p>توکن با مجوز Contents: Read and write لازم است و خارج از پوشه عمومی سایت ذخیره می‌شود.</p></div></div>
<form method="post" class="cs-order-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="save_settings">
<label>مخزن GitHub<input name="repository" dir="ltr" placeholder="owner/repository" value="<?=cms_escape((string)($config['repository']??''))?>" required></label><label>شاخه<input name="branch" dir="ltr" value="<?=cms_escape((string)($config['branch']??'main'))?>" required></label>
<label class="wide">توکن دسترسی<input name="token" type="password" dir="ltr" autocomplete="new-password" placeholder="<?=($config['token']??'')!==''?'توکن ذخیره شده؛ برای حفظ آن خالی بگذارید':'توکن GitHub'?>"></label><button class="cs-secondary" type="submit">ذخیره اتصال</button></form></section>
<section class="cs-panel"><div class="cs-panel-head"><div><p class="eyebrow">پیگیری درخواست‌ها</p><h2>سفارش‌های ثبت‌شده</h2></div></div>
<?php if($orders===[]):?><p class="cs-empty">سفارشی برای نمایش وجود ندارد. اتصال GitHub را ذخیره و همگام‌سازی کنید.</p><?php else:?><div class="cs-table-wrap"><table class="cs-table"><thead><tr><th>شناسه سفارش</th><th>تعداد</th><th>نوع</th><th>وضعیت</th><th>تاریخ</th></tr></thead><tbody><?php foreach($orders as$o):?><tr><td dir="ltr"><?=cms_escape((string)($o['order_id']??'—'))?></td><td><?= (int)($o['quantity']??0)?></td><td><?=cms_escape((string)($o['content_type']??'—'))?></td><td><?php $statusLabels=['open'=>'در انتظار تولید','in_progress'=>'در حال تولید','ready'=>'آماده دریافت','received'=>'دریافت‌شده','duplicate_rejected'=>'رد به‌دلیل تکراری بودن'];?><strong><?=cms_escape($statusLabels[(string)($o['status']??'')]??(string)($o['status']??'—'))?></strong><?php if(is_array($o['duplicate_report']??null)):?><small class="cs-duplicate-note">مشابه با: <?=cms_escape((string)($o['duplicate_report']['matched_title']??'مقاله قبلی'))?></small><?php endif;?></td><td><?=cms_escape((string)($o['created_at']??'—'))?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></section>
<section class="cs-panel"><div class="cs-panel-head"><div><p class="eyebrow">دریافت و آماده‌سازی</p><h2>مقاله‌های دریافت‌شده</h2><p>برای هر مقاله دو تصویر مستقل لازم است. پس از ثبت هر دو تصویر، پیش‌نویس CMS را بسازید و محتوای شبکه اجتماعی را زمان‌بندی کنید.</p></div></div>
<?php if($articles===[]):?><p class="cs-empty">هنوز بسته مقاله‌ای دریافت نشده است. پس از آماده‌شدن خروجی در GitHub، همگام‌سازی را بزنید.</p><?php else:?><div class="cs-articles"><?php foreach($articles as$a):$file=(string)$a['_file'];$state=is_array($a['state']??null)?$a['state']:[];?>
<article class="cs-article"><div class="cs-article-head"><div><span class="cs-number">مقاله <?= (int)($a['article_number']??0)?></span><h3><?=cms_escape((string)($a['title']??'بدون عنوان'))?></h3><small dir="ltr"><?=cms_escape((string)($a['slug']??''))?></small></div><span class="cs-status"><?=is_array($state['cms_draft']??null)?'پیش‌نویس ساخته شد':'در انتظار تکمیل'?></span></div>
<div class="cs-editorial"><div class="cs-editorial-status"><span>بازخورد: <?=($a['feedback']['rating']??'')==='like'?'پسندیده‌شده':((($a['feedback']['rating']??'')==='dislike')?'نپسندیده':'ثبت‌نشده')?></span><span><?=!empty($a['feedback']['archived'])?'بایگانی‌شده':'فعال در بانک'?></span></div>
<form method="post" class="cs-title-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="edit_title"><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><label>ویرایش عنوان مقاله<input name="title" maxlength="360" required value="<?=cms_escape((string)($a['title']??''))?>"></label><button class="cs-secondary" type="submit">ذخیره عنوان</button></form>
<form method="post" class="cs-feedback-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><label>یادداشت برای بهبود خروجی‌های بعدی<textarea name="feedback_note" rows="2" maxlength="1200" placeholder="مثلاً متن بیش از حد تبلیغاتی بود، تیترها خوب بودند، لینک‌ها ضعیف بودند…"><?=cms_escape((string)($a['feedback']['note']??''))?></textarea></label><div class="cs-feedback-actions"><button name="action" value="feedback_like" class="cs-secondary" type="submit">👍 پسندیدم</button><button name="action" value="feedback_dislike" class="cs-secondary" type="submit">👎 نپسندیدم</button><?php if(!empty($a['feedback']['archived'])):?><button name="action" value="restore_article" class="cs-secondary" type="submit">بازگردانی به بانک</button><?php else:?><button name="action" value="archive_article" class="cs-secondary" type="submit">حذف از فهرست / بایگانی</button><?php endif;?></div></form></div>
<div class="cs-meta"><span>کلمه کلیدی: <?=cms_escape((string)($a['focus_keyword']??'—'))?></span><span>بخش‌ها: <?=count(is_array($a['sections']??null)?$a['sections']:[])?></span></div>
<div class="cs-image-grid"><?php foreach(['website_image'=>'تصویر مقاله وب‌سایت','social_image'=>'تصویر شبکه اجتماعی']as$slot=>$label):$locked=($slot==='website_image'&&(is_array($state['cms_draft']??null)||!empty($state['website_schedule_at'])))||($slot==='social_image'&&!empty($state['social_schedule_at']));?><form method="post" enctype="multipart/form-data" class="cs-image-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="upload_image"><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><input type="hidden" name="image_slot" value="<?=cms_escape($slot)?>"><h4><?=cms_escape($label)?></h4><?php if(is_array($state[$slot]??null)):?><p class="cs-saved">تصویر ذخیره شده · <?=cms_escape((string)$state[$slot]['public_id'])?></p><img class="cs-image-preview" src="<?=cms_escape((string)($state[$slot]['url']??''))?>" alt="<?=cms_escape((string)($state[$slot]['alt_text']??''))?>" loading="lazy"><?php endif;?><label>انتخاب تصویر<input type="file" name="image" accept="image/jpeg,image/png,image/webp" required <?=$locked?'disabled':''?>></label><label>متن جایگزین<input name="alt_text" maxlength="500" value="<?=cms_escape((string)($state[$slot]['alt_text']??$a['title']??''))?>" <?=$locked?'disabled':''?>></label><button class="cs-secondary" type="submit" <?=$locked?'disabled':''?>><?=is_array($state[$slot]??null)?'جایگزینی تصویر':'بارگذاری و ذخیره تصویر'?></button></form><?php endforeach;?></div>
<div class="cs-article-actions"><?php if(!is_array($state['cms_draft']??null)):?><form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="create_draft"><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><button class="cs-primary" type="submit" <?=!is_array($state['website_image']??null)||!is_array($state['social_image']??null)?'disabled':''?>>ساخت پیش‌نویس در بخش مقالات CMS</button></form><?php else:?><a class="cs-link" href="<?=cms_escape(CMS_BASE_PATH.'/admin/article-edit.php?id='.rawurlencode((string)$state['cms_draft']['public_id']))?>">ویرایش پیش‌نویس در CMS</a><?php endif;?>
<form method="post" class="cs-schedule-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="schedule_social"><input type="hidden" name="queue_type" value="website"><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><label>زمان انتشار مقاله وب‌سایت<input type="datetime-local" name="schedule_at" required value="<?=cms_escape((string)($state['website_schedule_at']??''))?>"></label><button class="cs-secondary" type="submit" <?=!is_array($state['website_image']??null)||!is_array($state['cms_draft']??null)?'disabled':''?>>افزودن مقاله به صف انتشار</button></form>
<form method="post" class="cs-schedule-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="schedule_social"><input type="hidden" name="queue_type" value="social"><input type="hidden" name="article_file" value="<?=cms_escape($file)?>"><label>زمان انتشار شبکه‌های اجتماعی<input type="datetime-local" name="schedule_at" required value="<?=cms_escape((string)($state['social_schedule_at']??''))?>"></label><button class="cs-secondary" type="submit" <?=!is_array($state['social_image']??null)?'disabled':''?>>افزودن به صف شبکه‌های اجتماعی</button></form></div>
<details class="cs-preview"><summary>نمایش متن مقاله و خروجی شبکه‌های اجتماعی</summary><div class="cs-preview-body"><?php foreach(($a['sections']??[])as$s):?><h4><?=cms_escape((string)($s['heading']??''))?></h4><p><?=nl2br(cms_escape((string)($s['body']??'')))?></p><?php endforeach;?><pre><?=cms_escape(json_encode($a['social']??[],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)?:'')?></pre></div></details></article><?php endforeach;?></div><?php endif;?></section>
<section class="cs-panel"><div class="cs-panel-head"><div><p class="eyebrow">مدیریت زمان‌بندی</p><h2>صف انتشار</h2><p>این صف‌ها در JSON خصوصی نگهداری می‌شوند و تا زمان اتصال worker یا سرویس شبکه اجتماعی، انتشار خودکار انجام نمی‌دهند.</p></div></div>
<?php if($queue===[]):?><p class="cs-empty">هنوز موردی در صف زمان‌بندی ثبت نشده است.</p><?php else:?><div class="cs-table-wrap"><table class="cs-table"><thead><tr><th>محتوا</th><th>کانال</th><th>زمان اجرا</th><th>وضعیت</th></tr></thead><tbody><?php foreach($queue as$q):?><tr><td><?=cms_escape((string)($q['title']??'—'))?></td><td><?=($q['queue_type']??'')==='website'?'وب‌سایت':'شبکه‌های اجتماعی'?></td><td dir="ltr"><?=cms_escape((string)($q['schedule_at']??'—'))?></td><td><?=cms_escape((string)($q['status']??'queued'))?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></section>
</main><?php require dirname(__DIR__,2).'/admin/layout-end.php';?></body></html>
