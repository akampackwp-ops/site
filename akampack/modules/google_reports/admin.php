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
$notice=(string)($_SESSION['google_reports_notice']??'');unset($_SESSION['google_reports_notice']);$error='';$latestSnapshot=null;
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
            $latestSnapshot=google_reports_collect_snapshot('manual');$package=google_reports_create_analysis_package($latestSnapshot,'manual');$notice='بسته داده برای ChatGPT در GitHub ثبت شد: '.$package['request_id'];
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
if($latestSnapshot===null){
    $snapshotFiles=glob(google_reports_root().'/snapshots/*.json')?:[];
    usort($snapshotFiles,static fn(string $a,string $b):int=>(filemtime($b)?:0)<=>(filemtime($a)?:0));
    foreach(array_slice($snapshotFiles,0,1) as $snapshotPath){
        try{$latestSnapshot=google_reports_json_read($snapshotPath);if(($latestSnapshot['module']??'')!=='google_reports')$latestSnapshot=null;}
        catch(Throwable $snapshotError){$latestSnapshot=null;}
    }
}
$c=google_reports_config();$schedule=google_reports_schedule();$history=google_reports_history();$requests=google_reports_requests();
$activeTab=in_array((string)($_POST['action']??''),['collect_and_send','retry_request','receive_analysis'],true)?'reports':'connections';
$connected=!empty($c['refresh_token']['value']);$githubReady=!empty($c['repository'])&&!empty($c['github_token']);$sourceReady=!empty($c['selected_ga4_property'])||!empty($c['selected_gsc_site']);
$redirectDefault=google_reports_expected_redirect_uri((string)($c['site_url']??''));
$redirectConfigured=$redirectDefault!==''&&hash_equals($redirectDefault,(string)($c['redirect_uri']??''));
$reportData=is_array($latestSnapshot['data']??null)?$latestSnapshot['data']:[];
$gscReport=is_array($reportData['gsc']['reports']??null)?$reportData['gsc']['reports']:[];
$ga4Report=is_array($reportData['ga4']['reports']??null)?$reportData['ga4']['reports']:[];
$gscSummary=is_array($gscReport['summary']['rows'][0]??null)?$gscReport['summary']['rows'][0]:[];
$ga4Summary=[];
$ga4SummaryReport=is_array($ga4Report['summary']??null)?$ga4Report['summary']:[];
$ga4MetricHeaders=is_array($ga4SummaryReport['metricHeaders']??null)?$ga4SummaryReport['metricHeaders']:[];
$ga4MetricValues=is_array($ga4SummaryReport['rows'][0]['metricValues']??null)?$ga4SummaryReport['rows'][0]['metricValues']:[];
foreach($ga4MetricHeaders as $index=>$header){$metricName=(string)($header['name']??'');if($metricName!=='')$ga4Summary[$metricName]=(string)($ga4MetricValues[$index]['value']??'0');}
$formatReportNumber=static function($value,int $precision=0):string{
    if(!is_numeric($value))return '—';
    return number_format((float)$value,$precision,'.',',');
};
$gscTable=static function(array $rows)use($formatReportNumber):string{
    if(!$rows)return '<p class="gr-empty">داده‌ای برای نمایش وجود ندارد.</p>';
    $html='<div class="gr-table-wrap"><table class="gr-table"><thead><tr><th>صفحه یا عبارت</th><th>کلیک</th><th>نمایش</th><th>CTR</th><th>میانگین رتبه</th></tr></thead><tbody>';
    foreach(array_slice($rows,0,12) as $row){
        if(!is_array($row))continue;
        $key=is_array($row['keys']??null)?(string)($row['keys'][0]??''):'';
        $html.='<tr><td dir="auto">'.cms_escape($key).'</td><td>'.$formatReportNumber($row['clicks']??0).'</td><td>'.$formatReportNumber($row['impressions']??0).'</td><td>'.$formatReportNumber((float)($row['ctr']??0)*100,1).'%</td><td>'.$formatReportNumber($row['position']??0,1).'</td></tr>';
    }
    return $html.'</tbody></table></div>';
};
$ga4Labels=[
    'landingPagePlusQueryString'=>'صفحه فرود','sessionDefaultChannelGroup'=>'کانال ورودی','sessionSourceMedium'=>'منبع / رسانه',
    'city'=>'شهر','browser'=>'مرورگر','operatingSystem'=>'سیستم‌عامل','date'=>'تاریخ','eventName'=>'نام رویداد',
    'totalUsers'=>'کل کاربران','activeUsers'=>'کاربران فعال','newUsers'=>'کاربران جدید','sessions'=>'جلسات',
    'engagedSessions'=>'جلسات درگیر','engagementRate'=>'نرخ تعامل','bounceRate'=>'نرخ خروج','screenPageViews'=>'بازدید صفحات',
    'eventCount'=>'تعداد رویداد','keyEvents'=>'رویدادهای کلیدی','averageSessionDuration'=>'میانگین مدت جلسه','totalRevenue'=>'درآمد'
];
$ga4Table=static function(array $report)use($formatReportNumber,$ga4Labels):string{
    $rows=is_array($report['rows']??null)?$report['rows']:[];
    if(!$rows)return '<p class="gr-empty">داده‌ای برای نمایش وجود ندارد.</p>';
    $dimensions=is_array($report['dimensionHeaders']??null)?$report['dimensionHeaders']:[];
    $metrics=is_array($report['metricHeaders']??null)?$report['metricHeaders']:[];
    $html='<div class="gr-table-wrap"><table class="gr-table"><thead><tr>';
    foreach($dimensions as $header){$name=(string)($header['name']??'شاخص');$html.='<th>'.cms_escape($ga4Labels[$name]??$name).'</th>';}
    foreach($metrics as $header){$name=(string)($header['name']??'مقدار');$html.='<th>'.cms_escape($ga4Labels[$name]??$name).'</th>';}
    $html.='</tr></thead><tbody>';
    foreach(array_slice($rows,0,12) as $row){
        if(!is_array($row))continue;
        $html.='<tr>';
        foreach(($row['dimensionValues']??[]) as $value)$html.='<td dir="auto">'.cms_escape((string)($value['value']??'')).'</td>';
        foreach(($row['metricValues']??[]) as $value)$html.='<td>'.$formatReportNumber($value['value']??0,2).'</td>';
        $html.='</tr>';
    }
    return $html.'</tbody></table></div>';
};
$gscReady=!empty($c['selected_gsc_site']);
$ga4Ready=!empty($c['selected_ga4_property']);

$csrf=cms_csrf_token();$asset=CMS_BASE_PATH.'/admin/modules.php?module=google_reports&module_asset=';
?><!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>گزارش و تحلیل گوگل</title>
<link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/assets/typography.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/style-panel1.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/admin-common.css'))?>"><link rel="stylesheet" href="<?=cms_escape($asset.'style.css')?>">
<script src="<?=cms_escape($asset.'script.js')?>" defer></script></head><body>
<?php $adminUser=$actor;$activeSection='module-google_reports';$adminTitle='گزارش و تحلیل گوگل';require dirname(__DIR__,2).'/admin/layout-start.php';?>
<main class="google-reports">
<header class="gr-head"><div><p class="eyebrow">گزارش‌های واقعی از سرویس‌های گوگل</p><h1>گزارش و تحلیل گوگل</h1><p>اتصال یکپارچه به Google Search Console و Google Analytics 4 و ارسال بسته آمار برای تحلیل ChatGPT.</p></div><div class="gr-head-actions"><span class="gr-status <?= $connected?'is-on':'is-off' ?>"><?= $connected?'حساب گوگل متصل':'گوگل متصل نیست' ?></span><span class="gr-status <?= $gscReady?'is-on':'is-off' ?>"><?= $gscReady?'Search Console آماده':'Search Console انتخاب نشده' ?></span><span class="gr-status <?= $ga4Ready?'is-on':'is-off' ?>"><?= $ga4Ready?'Analytics آماده':'Analytics انتخاب نشده' ?></span></div></header>
<?php if($notice!==''):?><div class="gr-notice"><?=cms_escape($notice)?></div><?php endif;?><?php if($error!==''):?><div class="gr-error"><?=cms_escape($error)?></div><?php endif;?>
<nav class="gr-tabs" role="tablist" aria-label="بخش‌های گزارش گوگل" data-active-tab="<?=cms_escape($activeTab)?>"><button type="button" class="gr-tab <?= $activeTab==='connections'?'is-active':'' ?>" id="gr-tab-connections" role="tab" aria-selected="<?= $activeTab==='connections'?'true':'false' ?>" aria-controls="gr-connections-panel">اتصالات</button><button type="button" class="gr-tab <?= $activeTab==='reports'?'is-active':'' ?>" id="gr-tab-reports" role="tab" aria-selected="<?= $activeTab==='reports'?'true':'false' ?>" aria-controls="gr-reports-panel">گزارش‌گیری</button></nav>
<section class="gr-panel" id="gr-connections-panel" role="tabpanel" aria-labelledby="gr-tab-connections" <?= $activeTab==='connections' ? '' : 'hidden' ?>>
<section class="gr-grid">
<article class="gr-card gr-wide"><div class="gr-card-title"><div><span class="gr-step">01</span><h2>اتصال و دسترسی گوگل</h2></div></div>
<p class="gr-muted">یک اتصال OAuth با دسترسی فقط‌خواندنی برای GA4 و Search Console.</p>
<form method="post" class="dashboard-settings-form gr-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="save_settings">
<h3 class="gr-oauth-title">اتصال Google Search Console — Kaveh AI</h3><div class="gr-fields"><label>آدرس وب‌سایت<input name="site_url" value="<?=cms_escape((string)($c['site_url']??''))?>" placeholder="https://example.com" dir="ltr"></label><label>Client ID<input name="oauth_client_id" value="<?=cms_escape((string)($c['oauth_client_id']??''))?>" autocomplete="off" spellcheck="false" dir="ltr" placeholder="شناسه OAuth Client"></label><label>Client Secret<div class="gr-secret-field"><input id="gr-oauth-secret" name="oauth_client_secret" type="password" placeholder="<?=!empty($c['oauth_client_secret'])?'برای حفظ مقدار فعلی خالی بگذارید':'Secret جدید OAuth'?>" autocomplete="new-password" spellcheck="false" dir="ltr"><button type="button" class="gr-secret-toggle" data-secret-target="gr-oauth-secret" aria-label="نمایش یا مخفی کردن Client Secret" title="نمایش یا مخفی کردن Secret"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg></button></div></label><label class="gr-full">Authorized Redirect URI<input name="redirect_uri" value="<?=cms_escape($redirectConfigured?(string)$c['redirect_uri']:$redirectDefault)?>" dir="ltr" readonly></label></div>
<div class="gr-help">Secret ذخیره‌شده هرگز در فرم نمایش داده نمی‌شود؛ برای حفظ مقدار فعلی این فیلد را خالی بگذارید. نشانی بازگشت به‌صورت خودکار از دامنه HTTPS سایت ساخته می‌شود و قابل تغییر به دامنه دیگری نیست. همین مقدار را عیناً در تنظیمات OAuth پروژه Google Cloud ثبت کنید: <code dir="ltr"><?=cms_escape($redirectDefault!==''?$redirectDefault:'ابتدا آدرس HTTPS سایت را وارد و ذخیره کنید.')?></code></div>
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
</div><?php if(!empty($c['ga4_properties_error'])):?><p class="gr-error-inline">خطای دریافت فهرست Analytics: <?=cms_escape((string)$c['ga4_properties_error'])?></p><?php endif;?><?php if(!empty($c['gsc_sites_error'])):?><p class="gr-error-inline">خطای دریافت فهرست Search Console: <?=cms_escape((string)$c['gsc_sites_error'])?></p><?php endif;?><div class="gr-actions"><button class="primary" type="submit">ذخیره منابع انتخاب‌شده</button></div></form></article>
<article class="gr-card"><div class="gr-card-title"><div><span class="gr-step">04</span><h2>زمان‌بندی تحلیل</h2></div></div><p class="gr-muted">در زمان مقرر، آمار جمع‌آوری و بسته تحلیل برای ChatGPT در GitHub قرار می‌گیرد؛ تولید تحلیل خودکار از طریق API انجام نمی‌شود.</p>
<form method="post" class="gr-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="save_schedule"><label class="gr-check"><input type="checkbox" name="enabled" value="1" <?=!empty($schedule['enabled'])?'checked':''?>> جمع‌آوری و ساخت بسته به‌صورت دوره‌ای فعال باشد</label><label>فاصله اجرا و بازه گزارش (روز)<input type="number" name="interval_days" min="1" max="90" value="<?=cms_escape((string)$schedule['interval_days'])?>"></label><label>تاریخ شروع<input type="date" name="start_date" value="<?=cms_escape((string)$schedule['start_date'])?>"></label><label>منطقه زمانی<input name="timezone" value="<?=cms_escape((string)$schedule['timezone'])?>" placeholder="Asia/Tehran" dir="ltr"></label><div class="gr-actions"><button type="submit">ذخیره زمان‌بندی</button></div></form><div class="gr-help">آخرین اجرا: <?=cms_escape((string)($schedule['last_run_at']?:'هنوز اجرا نشده'))?><br>اجرای بعدی: <?=cms_escape((string)($schedule['next_run_at']?:'پس از تنظیم زمان‌بندی'))?></div></article>

</section>
</section>
<section class="gr-panel" id="gr-reports-panel" role="tabpanel" aria-labelledby="gr-tab-reports" <?= $activeTab==='reports' ? '' : 'hidden' ?>>
<article class="gr-card"><div class="gr-card-title"><div><span class="gr-step">05</span><h2>دریافت گزارش و تحلیل هوشمند</h2></div></div><p class="gr-muted">گزارش‌های واقعی GA4 و Search Console دریافت می‌شوند؛ سپس بسته داده در GitHub قرار می‌گیرد تا ChatGPT آن را تحلیل کند. نتیجه آماده از همین بخش دریافت می‌شود.</p>
<div class="gr-actions gr-stack"><form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="collect_and_send"><button class="primary" type="submit" <?=(!$connected||!$githubReady||!$sourceReady)?'disabled':''?>>ثبت گزارش ماهانه</button></form><form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="receive_analysis"><button type="submit" <?=!$githubReady?'disabled':''?>>دریافت تحلیل‌های آماده</button></form></div><div class="gr-help">بازه گزارش برابر با فاصله انتخاب‌شده است و تا روز گذشته محاسبه می‌شود. هیچ کلید یا توکن گوگل داخل بسته ارسالی قرار نمی‌گیرد.</div></article>
<section class="gr-card gr-history gr-snapshot"><div class="gr-card-title"><div><h2>گزارش آخر دریافت‌شده</h2></div><?php if($latestSnapshot):?><span class="gr-count"><?=cms_escape((string)($latestSnapshot['created_at']??''))?></span><?php endif;?></div>
<?php if(!$latestSnapshot):?><p class="gr-empty">هنوز گزارشی دریافت نشده است. ابتدا اتصال گوگل و Propertyها را کامل کنید.</p><?php else:?>
<p class="gr-muted">بازه گزارش: <?=cms_escape((string)($latestSnapshot['period']['start_date']??''))?> تا <?=cms_escape((string)($latestSnapshot['period']['end_date']??''))?></p>
<div class="gr-report-group"><h3>Google Search Console</h3><?php if(($reportData['gsc']['status']??'')==='ok'):?><div class="gr-metrics"><article><small>کلیک</small><strong><?=$formatReportNumber($gscSummary['clicks']??0)?></strong></article><article><small>نمایش در گوگل</small><strong><?=$formatReportNumber($gscSummary['impressions']??0)?></strong></article><article><small>نرخ کلیک</small><strong><?=$formatReportNumber((float)($gscSummary['ctr']??0)*100,1)?>٪</strong></article><article><small>میانگین رتبه</small><strong><?=$formatReportNumber($gscSummary['position']??0,1)?></strong></article></div><div class="gr-report-tables"><div><h4>صفحات برتر</h4><?=$gscTable($gscReport['pages']['rows']??[])?></div><div><h4>عبارت‌های جست‌وجوشده</h4><?=$gscTable($gscReport['queries']['rows']??[])?></div></div><?php else:?><p class="gr-error-inline"><?=cms_escape((string)($reportData['gsc']['message']??'این سرویس در گزارش انتخاب نشده است.'))?></p><?php endif;?></div>
<div class="gr-report-group"><h3>Google Analytics 4</h3><?php if(($reportData['ga4']['status']??'')==='ok'):?><div class="gr-metrics"><article><small>کل کاربران</small><strong><?=$formatReportNumber($ga4Summary['totalUsers']??0)?></strong></article><article><small>کاربران فعال</small><strong><?=$formatReportNumber($ga4Summary['activeUsers']??0)?></strong></article><article><small>جلسات</small><strong><?=$formatReportNumber($ga4Summary['sessions']??0)?></strong></article><article><small>بازدید صفحات</small><strong><?=$formatReportNumber($ga4Summary['screenPageViews']??0)?></strong></article></div><div class="gr-report-tables"><div><h4>کانال‌های ورودی</h4><?=$ga4Table($ga4Report['channels']??[])?></div><div><h4>صفحات فرود</h4><?=$ga4Table($ga4Report['landing_pages']??[])?></div></div><?php else:?><p class="gr-error-inline"><?=cms_escape((string)($reportData['ga4']['message']??'این سرویس در گزارش انتخاب نشده است.'))?></p><?php endif;?></div>
<?php if(!empty($latestSnapshot['collection_warnings'])):?><p class="gr-warning"><?=cms_escape(implode(' | ',array_map('strval',$latestSnapshot['collection_warnings'])))?></p><?php endif;?>
<?php endif;?></section>


<section class="gr-card gr-history"><div class="gr-card-title"><div><span class="gr-step">06</span><h2>صف بسته‌های تحلیل</h2></div><span class="gr-count"><?=count($requests)?> بسته</span></div>
<?php if(!$requests):?><p class="gr-empty">هنوز بسته‌ای برای ChatGPT ارسال نشده است.</p><?php else:foreach($requests as $request):$requestStatus=(string)($request['status']??'sent');$requestLabel=!empty($request['imported'])?'تحلیل دریافت شده':($requestStatus==='send_failed'?'ارسال بسته به GitHub ناموفق':($requestStatus==='sending'?'در حال ثبت سفارش':'منتظر تحویل ChatGPT'));?><article class="gr-history-item"><div><strong><?=cms_escape((string)($request['request_id']??''))?></strong><small><?=cms_escape((string)($request['created_at']??''))?> · <?=cms_escape($requestLabel)?></small></div><?php if($githubReady&&in_array($requestStatus,['send_failed','sending'],true)&&empty($request['imported'])):?><form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="retry_request"><input type="hidden" name="request_id" value="<?=cms_escape((string)($request['request_id']??''))?>"><button type="submit">ارسال مجدد بسته</button></form><?php endif;?></article><?php endforeach;endif;?>
</section>
<section class="gr-card gr-history"><div class="gr-card-title"><div><span class="gr-step">07</span><h2>آرشیو گزارش‌ها و تحلیل‌ها</h2></div><span class="gr-count"><?=count($history)?> مورد</span></div>
<?php if(!$history):?><p class="gr-empty">هنوز تحلیلی دریافت نشده است.</p><?php else:foreach($history as $item):?><article class="gr-history-item"><div><strong><?=cms_escape((string)($item['site']['url']??$item['site']['gsc_property']??'گزارش گوگل'))?></strong><small><?=cms_escape((string)($item['period']['start_date']??''))?> تا <?=cms_escape((string)($item['period']['end_date']??''))?> · <?=cms_escape((string)($item['received_at']??''))?></small></div><details><summary>مشاهده تحلیل</summary><div class="gr-analysis"><?=nl2br(cms_escape(is_string($item['analysis']['overview']??null)?$item['analysis']['overview']:(is_string($item['analysis']['summary']??null)?$item['analysis']['summary']:json_encode($item['analysis'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT))))?></div><?php if(is_array($item['analysis']['findings']??null)&&$item['analysis']['findings']):?><div class="gr-findings"><strong>یافته‌ها</strong><ul><?php foreach($item['analysis']['findings'] as $finding):if(!is_array($finding))continue;?><li><strong><?=cms_escape((string)($finding['title']??'یافته'))?></strong> — <?=cms_escape((string)($finding['interpretation']??''))?><?php if(isset($finding['value'])):?> <small>(<?=cms_escape((string)$finding['value'])?>)</small><?php endif;?></li><?php endforeach;?></ul></div><?php endif;?><?php $savedActions=is_array($item['actions']??null)?$item['actions']:(is_array($item['analysis']['actions']??null)?$item['analysis']['actions']:[]);if($savedActions):?><div class="gr-findings"><strong>اقدام‌های پیشنهادی</strong><ul><?php foreach($savedActions as $action):?><li><?=cms_escape(is_string($action)?$action:(string)($action['title']??$action['action']??''))?></li><?php endforeach;?></ul></div><?php endif;?></details></article><?php endforeach;endif;?>
</section>
</section>
<p class="gr-foot">اجرای خودکار نیازمند Cron سرور است؛ راهنمای نصب در فایل README ماژول آمده است.</p>
</main></body></html>
