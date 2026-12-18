<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/app/assets.php';
require_once dirname(__DIR__,2).'/app/authorization.php';
require_once __DIR__.'/lib.php';
require_once __DIR__.'/google.php';

cms_admin_security_headers();
if(!in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD','POST'],true)){header('Allow: GET, HEAD, POST');http_response_code(405);exit('روش درخواست مجاز نیست.');}
$actor=cms_require_permission('settings.manage');
google_reports_storage_bootstrap();
$notice=(string)($_SESSION['google_reports_notice']??'');unset($_SESSION['google_reports_notice']);$error='';
if(isset($_GET['oauth_callback'])){
    try{
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')throw new RuntimeException('درخواست بازگشت گوگل معتبر نیست.');
        if(isset($_GET['error']))throw new RuntimeException('اتصال گوگل لغو شد.');
        $code=$_GET['code']??'';$state=$_GET['state']??'';
        if(!is_string($code)||!is_string($state))throw new RuntimeException('پاسخ گوگل معتبر نیست.');
        google_reports_oauth_callback($code,$state,(int)$actor['id']);
        $_SESSION['google_reports_notice']='حساب گوگل متصل شد؛ اکنون Propertyهای قابل دسترس را دریافت و انتخاب کنید.';
    }catch(Throwable $e){error_log('Google Reports OAuth callback: '.get_class($e));$_SESSION['google_reports_notice']=$e instanceof RuntimeException?$e->getMessage():'اتصال گوگل انجام نشد.';}
    header('Location: '.CMS_BASE_PATH.'/admin/modules.php?module=google_reports');exit;
}
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    if(!cms_csrf_valid($_POST['csrf']??null)){http_response_code(403);exit('درخواست معتبر نیست.');}
    try{
        $action=$_POST['action']??'';
        if($action==='save_settings'){
            google_reports_config_save($_POST);$notice='تنظیمات ماژول در فضای خصوصی ذخیره شد.';
        }elseif($action==='connect_google'){
            $c=google_reports_config();
            $expectedRedirect=google_reports_expected_redirect_uri((string)($c['site_url']??''));
            if(($c['oauth_client_id']??'')===''||($c['oauth_client_secret']??'')===''||$expectedRedirect===''||!hash_equals($expectedRedirect,(string)($c['redirect_uri']??'')))throw new RuntimeException('ابتدا آدرس HTTPS سایت، شناسه و رمز OAuth و نشانی بازگشت دقیق همین سایت را ذخیره کنید.');
            $state=bin2hex(random_bytes(32));$verifier=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
            $_SESSION['google_reports_oauth_state']=$state;$_SESSION['google_reports_oauth_verifier']=$verifier;$_SESSION['google_reports_oauth_owner']=(int)$actor['id'];
            $challenge=rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=');
            $query=http_build_query(['client_id'=>$c['oauth_client_id'],'redirect_uri'=>$c['redirect_uri'],'response_type'=>'code','scope'=>'https://www.googleapis.com/auth/analytics.readonly https://www.googleapis.com/auth/webmasters.readonly','access_type'=>'offline','prompt'=>'consent','include_granted_scopes'=>'true','state'=>$state,'code_challenge'=>$challenge,'code_challenge_method'=>'S256'],'','&',PHP_QUERY_RFC3986);
            header('Location: https://accounts.google.com/o/oauth2/v2/auth?'.$query);exit;
        }elseif($action==='disconnect_google'){
            $p=google_reports_config_path();$c=google_reports_json_read($p,['schema'=>1]);foreach(['access_token','refresh_token','token_expires_at','google_connected_at','ga4_properties','gsc_sites','properties_checked_at','selected_ga4_property','selected_gsc_site'] as $k)unset($c[$k]);google_reports_json_write($p,$c);$notice='توکن‌های ذخیره‌شده این ماژول حذف شدند؛ مجوز برنامه در حساب گوگل جداگانه مدیریت می‌شود.';
        }elseif($action==='refresh_properties'){
            $result=google_reports_refresh_properties();$notice='فهرست‌ها دریافت شد: '.count($result['ga4']).' Property آنالیتیکس و '.count($result['gsc']).' Property سرچ کنسول.';
        }elseif($action==='save_selection'){
            $c=google_reports_config();$ga=(string)($_POST['selected_ga4_property']??'');$gsc=(string)($_POST['selected_gsc_site']??'');
            $gaAllowed=array_column(is_array($c['ga4_properties']??null)?$c['ga4_properties']:[],'property_id');$gscAllowed=array_column(is_array($c['gsc_sites']??null)?$c['gsc_sites']:[],'site_url');
            if($ga!==''&&!in_array($ga,$gaAllowed,true))throw new InvalidArgumentException('Property انتخابی GA4 در فهرست مجاز حساب نیست.');
            if($gsc!==''&&!in_array($gsc,$gscAllowed,true))throw new InvalidArgumentException('Property انتخابی سرچ کنسول در فهرست مجاز حساب نیست.');
            $p=google_reports_config_path();$raw=google_reports_json_read($p,['schema'=>1]);$raw['selected_ga4_property']=$ga;$raw['selected_gsc_site']=$gsc;google_reports_json_write($p,$raw);$notice='Propertyهای گزارش‌گیری ذخیره شدند.';
        }elseif($action==='collect_and_send'){
            $cfg=google_reports_config();if(empty($cfg['repository'])||empty($cfg['github_token']))throw new RuntimeException('ابتدا اتصال GitHub این ماژول را تنظیم کنید.');
            $snapshot=google_reports_collect_snapshot('manual');$package=google_reports_create_analysis_package($snapshot,'manual');$notice='بسته داده برای ChatGPT در GitHub ثبت شد: '.$package['request_id'];
        }elseif($action==='retry_request'){
            $id=$_POST['request_id']??'';if(!is_string($id))throw new InvalidArgumentException('شناسه درخواست معتبر نیست.');$result=google_reports_retry_analysis_package($id);$notice='بسته تحلیل دوباره در GitHub ثبت شد: '.$result['request_id'];
        }elseif($action==='receive_analysis'){
            $cfg=google_reports_config();if(empty($cfg['repository'])||empty($cfg['github_token']))throw new RuntimeException('ابتدا اتصال GitHub این ماژول را تنظیم کنید.');
            $result=google_reports_sync_deliveries();$notice='دریافت تحلیل انجام شد؛ '.count($result['imported']).' تحلیل جدید وارد شد.';
        }elseif($action==='save_schedule'){
            if(($_POST['enabled']??'')==='1'){$cfg=google_reports_config();if(empty($cfg['refresh_token']['value'])||empty($cfg['repository'])||empty($cfg['github_token'])||empty($cfg['selected_ga4_property'])&&empty($cfg['selected_gsc_site']))throw new RuntimeException('برای فعال‌کردن زمان‌بندی، اتصال گوگل، GitHub و حداقل یک Property را کامل کنید.');}
            google_reports_schedule_save($_POST);$notice='تنظیمات تحلیل دوره‌ای ذخیره شد.';
        }else throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
    }catch(Throwable $e){error_log('Google Reports action failed: '.get_class($e).' / '.$e->getMessage());$error=$e instanceof InvalidArgumentException||$e instanceof RuntimeException?$e->getMessage():'عملیات انجام نشد؛ گزارش خطای سرور را بررسی کنید.';}
}
$c=google_reports_config();$schedule=google_reports_schedule();$history=google_reports_history();$requests=google_reports_requests();
$connected=!empty($c['refresh_token']['value']);$githubReady=!empty($c['repository'])&&!empty($c['github_token']);$sourceReady=!empty($c['selected_ga4_property'])||!empty($c['selected_gsc_site']);
$redirectDefault=google_reports_expected_redirect_uri((string)($c['site_url']??''));
$redirectConfigured=$redirectDefault!==''&&hash_equals($redirectDefault,(string)($c['redirect_uri']??''));
$csrf=cms_csrf_token();$asset=CMS_BASE_PATH.'/admin/modules.php?module=google_reports&module_asset=';
?><!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>گزارش و تحلیل گوگل</title>
<link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/assets/typography.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/style-panel1.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/admin-common.css'))?>"><link rel="stylesheet" href="<?=cms_escape($asset.'style.css')?>">
<script src="<?=cms_escape($asset.'script.js')?>" defer></script></head><body>
<?php $adminUser=$actor;$activeSection='module-google_reports';$adminTitle='گزارش و تحلیل گوگل';require dirname(__DIR__,2).'/admin/layout-start.php';?>
<main class="google-reports">
<header class="gr-head"><div><p class="eyebrow">داده‌های واقعی، تحلیل با ChatGPT</p><h1>گزارش و تحلیل گوگل</h1><p>آمار از سرویس‌های گوگل دریافت می‌شود؛ بسته تحلیل در GitHub قرار می‌گیرد و نتیجه از همان مسیر به پنل بازمی‌گردد.</p></div><div class="gr-head-actions"><span class="gr-status <?= $connected?'is-on':'is-off' ?>"><?= $connected?'گوگل متصل است':'گوگل متصل نیست' ?></span><span class="gr-status <?= $githubReady?'is-on':'is-off' ?>"><?= $githubReady?'GitHub متصل است':'GitHub تنظیم نشده' ?></span></div></header>
<?php if($notice!==''):?><div class="gr-notice"><?=cms_escape($notice)?></div><?php endif;?><?php if($error!==''):?><div class="gr-error"><?=cms_escape($error)?></div><?php endif;?>
<section class="gr-grid">
<article class="gr-card gr-wide"><div class="gr-card-title"><div><span class="gr-step">01</span><h2>اتصال و دسترسی گوگل</h2></div></div>
<p class="gr-muted">یک اتصال OAuth با دسترسی فقط‌خواندنی برای GA4 و Search Console.</p>
<form method="post" class="gr-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="save_settings">
<div class="gr-fields"><label>آدرس سایت<input name="site_url" value="<?=cms_escape((string)($c['site_url']??''))?>" placeholder="https://example.com" dir="ltr"></label><label>OAuth Client ID<input name="oauth_client_id" value="<?=cms_escape((string)($c['oauth_client_id']??''))?>" autocomplete="off"></label><label>OAuth Client Secret<input name="oauth_client_secret" type="password" placeholder="<?=!empty($c['oauth_client_secret'])?'برای حفظ مقدار فعلی خالی بگذارید':'Client Secret'?>" autocomplete="new-password"></label><label class="gr-full">Redirect URI<input name="redirect_uri" value="<?=cms_escape($redirectConfigured?(string)$c['redirect_uri']:$redirectDefault)?>" dir="ltr" readonly></label></div>
<div class="gr-help">نشانی بازگشت به‌صورت خودکار از دامنه HTTPS سایت ساخته می‌شود و قابل تغییر به دامنه دیگری نیست. همین مقدار را عیناً در تنظیمات OAuth پروژه Google Cloud ثبت کنید: <code dir="ltr"><?=cms_escape($redirectDefault!==''?$redirectDefault:'ابتدا آدرس HTTPS سایت را وارد و ذخیره کنید.')?></code></div>
<div class="gr-actions"><button class="primary" type="submit">ذخیره تنظیمات گوگل</button></div></form>
<div class="gr-actions"><form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="connect_google"><button type="submit" <?=!$redirectConfigured||($c['oauth_client_id']??'')===''||($c['oauth_client_secret']??'')===''?'disabled':''?>><?= $connected?'اتصال دوباره / تمدید مجوز':'اتصال حساب گوگل' ?></button></form>
<?php if($connected):?><form method="post" onsubmit="return confirm('اتصال گوگل این ماژول پاک شود؟')"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="disconnect_google"><button class="danger" type="submit">پاک‌کردن اتصال محلی</button></form><?php endif;?></div></article>
<article class="gr-card"><div class="gr-card-title"><div><span class="gr-step">02</span><h2>اتصال GitHub</h2></div></div><p class="gr-muted">برای تبادل بسته‌های تحلیل با ChatGPT؛ مستقل از تنظیمات ماژول مقالات.</p>
<form method="post" class="gr-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="save_settings"><label>مخزن GitHub<input name="repository" value="<?=cms_escape((string)($c['repository']??''))?>" placeholder="owner/repository" dir="ltr"></label><label>شاخه<input name="branch" value="<?=cms_escape((string)($c['branch']??'main'))?>" dir="ltr"></label><label>توکن دسترسی<input name="github_token" type="password" autocomplete="new-password" placeholder="<?=!empty($c['github_token'])?'برای حفظ مقدار فعلی خالی بگذارید':'GitHub token'?>"></label><div class="gr-actions"><button type="submit">ذخیره اتصال GitHub</button></div></form><div class="gr-help">مسیر سفارش‌ها: <code>.kaveh/orders/google_reports/</code><br>مسیر تحویل تحلیل: <code>.kaveh/deliveries/google_reports/</code></div></article>
<article class="gr-card gr-wide"><div class="gr-card-title"><div><span class="gr-step">03</span><h2>انتخاب منابع آماری</h2></div></div>
<div class="gr-actions"><form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="refresh_properties"><button type="submit" <?=!$connected?'disabled':''?>>دریافت فهرست Propertyها از گوگل</button></form><span class="gr-muted">آخرین بررسی: <?=cms_escape((string)($c['properties_checked_at']??'ثبت نشده'))?></span></div>
<form method="post" class="gr-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="save_selection"><div class="gr-fields">
<label>Property گوگل آنالیتیکس ۴<select name="selected_ga4_property"><option value="">انتخاب نشده</option><?php foreach(($c['ga4_properties']??[]) as $p):?><option value="<?=cms_escape((string)$p['property_id'])?>" <?=($c['selected_ga4_property']??'')===$p['property_id']?'selected':''?>><?=cms_escape((string)$p['name'].' — '.$p['property_id'])?></option><?php endforeach;?></select></label>
<label>Property سرچ کنسول<select name="selected_gsc_site"><option value="">انتخاب نشده</option><?php foreach(($c['gsc_sites']??[]) as $p):?><option value="<?=cms_escape((string)$p['site_url'])?>" <?=($c['selected_gsc_site']??'')===$p['site_url']?'selected':''?>><?=cms_escape((string)$p['site_url'])?></option><?php endforeach;?></select></label>
</div><div class="gr-actions"><button class="primary" type="submit">ذخیره منابع انتخاب‌شده</button></div></form></article>
<article class="gr-card"><div class="gr-card-title"><div><span class="gr-step">04</span><h2>زمان‌بندی تحلیل</h2></div></div><p class="gr-muted">در زمان مقرر، آمار جمع‌آوری و بسته تحلیل برای ChatGPT در GitHub قرار می‌گیرد؛ تولید تحلیل خودکار از طریق API انجام نمی‌شود.</p>
<form method="post" class="gr-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="save_schedule"><label class="gr-check"><input type="checkbox" name="enabled" value="1" <?=!empty($schedule['enabled'])?'checked':''?>> جمع‌آوری و ساخت بسته به‌صورت دوره‌ای فعال باشد</label><label>فاصله زمانی (روز)<input type="number" name="interval_days" min="1" max="90" value="<?=cms_escape((string)$schedule['interval_days'])?>"></label><label>تاریخ شروع<input type="date" name="start_date" value="<?=cms_escape((string)$schedule['start_date'])?>"></label><label>منطقه زمانی<input name="timezone" value="<?=cms_escape((string)$schedule['timezone'])?>" placeholder="Asia/Tehran" dir="ltr"></label><div class="gr-actions"><button type="submit">ذخیره زمان‌بندی</button></div></form><div class="gr-help">آخرین اجرا: <?=cms_escape((string)($schedule['last_run_at']?:'هنوز اجرا نشده'))?><br>اجرای بعدی: <?=cms_escape((string)($schedule['next_run_at']?:'پس از تنظیم زمان‌بندی'))?></div></article>
<article class="gr-card"><div class="gr-card-title"><div><span class="gr-step">05</span><h2>تبادل بسته تحلیل</h2></div></div><p class="gr-muted">ابتدا آمار را دریافت و برای ChatGPT ارسال کنید؛ پس از ثبت فایل تحویل در GitHub، تحلیل را به پنل وارد کنید.</p>
<div class="gr-actions gr-stack"><form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="collect_and_send"><button class="primary" type="submit" <?=(!$connected||!$githubReady||!$sourceReady)?'disabled':''?>>جمع‌آوری آمار و ارسال بسته</button></form><form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="receive_analysis"><button type="submit" <?=!$githubReady?'disabled':''?>>دریافت تحلیل‌های آماده</button></form></div><div class="gr-help">بازه پیش‌فرض گزارش: ۶۰ روز کامل تا روز گذشته. هیچ کلید یا توکن گوگل داخل بسته ارسالی قرار نمی‌گیرد.</div></article>
</section>
<section class="gr-card gr-history"><div class="gr-card-title"><div><span class="gr-step">06</span><h2>صف بسته‌های تحلیل</h2></div><span class="gr-count"><?=count($requests)?> بسته</span></div>
<?php if(!$requests):?><p class="gr-empty">هنوز بسته‌ای برای ChatGPT ارسال نشده است.</p><?php else:foreach($requests as $request):$requestStatus=(string)($request['status']??'sent');$requestLabel=!empty($request['imported'])?'تحلیل دریافت شده':($requestStatus==='send_failed'?'ارسال بسته به GitHub ناموفق':($requestStatus==='sending'?'در حال ثبت سفارش':'منتظر تحویل ChatGPT'));?><article class="gr-history-item"><div><strong><?=cms_escape((string)($request['request_id']??''))?></strong><small><?=cms_escape((string)($request['created_at']??''))?> · <?=cms_escape($requestLabel)?></small></div><?php if($githubReady&&in_array($requestStatus,['send_failed','sending'],true)&&empty($request['imported'])):?><form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="retry_request"><input type="hidden" name="request_id" value="<?=cms_escape((string)($request['request_id']??''))?>"><button type="submit">ارسال مجدد بسته</button></form><?php endif;?></article><?php endforeach;endif;?>
</section>
<section class="gr-card gr-history"><div class="gr-card-title"><div><span class="gr-step">07</span><h2>تاریخچه تحلیل‌ها</h2></div><span class="gr-count"><?=count($history)?> مورد</span></div>
<?php if(!$history):?><p class="gr-empty">هنوز تحلیلی دریافت نشده است.</p><?php else:foreach($history as $item):?><article class="gr-history-item"><div><strong><?=cms_escape((string)($item['site']['url']??$item['site']['gsc_property']??'گزارش گوگل'))?></strong><small><?=cms_escape((string)($item['period']['start_date']??''))?> تا <?=cms_escape((string)($item['period']['end_date']??''))?> · <?=cms_escape((string)($item['received_at']??''))?></small></div><details><summary>مشاهده تحلیل</summary><div class="gr-analysis"><?=nl2br(cms_escape(is_string($item['analysis']['overview']??null)?$item['analysis']['overview']:(is_string($item['analysis']['summary']??null)?$item['analysis']['summary']:json_encode($item['analysis'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT))))?></div><?php if(is_array($item['analysis']['findings']??null)&&$item['analysis']['findings']):?><div class="gr-findings"><strong>یافته‌ها</strong><ul><?php foreach($item['analysis']['findings'] as $finding):if(!is_array($finding))continue;?><li><strong><?=cms_escape((string)($finding['title']??'یافته'))?></strong> — <?=cms_escape((string)($finding['interpretation']??''))?><?php if(isset($finding['value'])):?> <small>(<?=cms_escape((string)$finding['value'])?>)</small><?php endif;?></li><?php endforeach;?></ul></div><?php endif;?><?php $savedActions=is_array($item['actions']??null)?$item['actions']:(is_array($item['analysis']['actions']??null)?$item['analysis']['actions']:[]);if($savedActions):?><div class="gr-findings"><strong>اقدام‌های پیشنهادی</strong><ul><?php foreach($savedActions as $action):?><li><?=cms_escape(is_string($action)?$action:(string)($action['title']??$action['action']??''))?></li><?php endforeach;?></ul></div><?php endif;?></details></article><?php endforeach;endif;?>
</section>
<p class="gr-foot">اجرای خودکار نیازمند Cron سرور است؛ راهنمای نصب در فایل README ماژول آمده است.</p>
</main></body></html>
