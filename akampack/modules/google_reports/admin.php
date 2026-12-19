<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/app/assets.php';
require_once dirname(__DIR__,2).'/app/authorization.php';
require_once __DIR__.'/lib.php';
require_once __DIR__.'/google.php';

cms_admin_security_headers();
if(!in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD','POST'],true)){header('Allow: GET, HEAD, POST');http_response_code(405);exit('روش درخواست مجاز نیست.');}
$actor=cms_require_permission('settings.manage');
google_reports_set_owner((int)$actor['id']);
google_reports_storage_bootstrap();
$notice=(string)($_SESSION['google_reports_notice']??'');unset($_SESSION['google_reports_notice']);$error='';$latestSnapshot=null;$diagnosticStage='آماده‌سازی صفحه';
if(isset($_GET['oauth_callback'])){
    try{
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')throw new RuntimeException('درخواست بازگشت گوگل معتبر نیست.');
        if(isset($_GET['error'])){
            $googleError=is_string($_GET['error'])?substr(preg_replace('/[\\x00-\\x1F\\x7F]/u','',(string)$_GET['error'])??'',0,120):'unknown_error';
            $googleDescription=is_string($_GET['error_description']??null)?substr(preg_replace('/[\\x00-\\x1F\\x7F]/u','',(string)$_GET['error_description'])??'',0,500):'';
            throw new RuntimeException('گوگل درخواست مجوز را رد کرد: '.$googleError.($googleDescription!==''?' — '.$googleDescription:''));
        }
        $code=$_GET['code']??'';$state=$_GET['state']??'';
        if(!is_string($code)||!is_string($state))throw new RuntimeException('پاسخ گوگل معتبر نیست.');
        google_reports_oauth_callback($code,$state,(int)$actor['id']);
        $_SESSION['google_reports_notice']='اتصال گوگل انجام شد؛ حالا Property آنالیتیکس مربوط به همین سایت را انتخاب و ذخیره کن.';
    }catch(Throwable $e){$diagnosticId='GRC-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));error_log('Google Reports OAuth callback failed ['.$diagnosticId.']: '.get_class($e).' / '.$e->getMessage());$_SESSION['google_reports_notice']='اتصال گوگل ناموفق بود ('.$diagnosticId.'): '.($e instanceof RuntimeException?$e->getMessage():'خطای داخلی؛ شناسه را برای بررسی نگه دارید.');}
    header('Location: '.CMS_BASE_PATH.'/admin/modules.php?module=google_reports');exit;
}
if(isset($_GET['oauth_start'])){
    try{
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')throw new RuntimeException('درخواست شروع اتصال معتبر نیست.');
        $c=google_reports_config();
        $redirect=(string)($c['redirect_uri']??'');
        if(($c['oauth_client_id']??'')===''||($c['oauth_client_secret']??'')===''||!google_reports_redirect_uri_is_valid($redirect))throw new RuntimeException('Client ID یا Client Secret ثبت نشده، یا Authorized Redirect URI با مسیر بازگشت این ماژول مطابقت ندارد. آدرس ثبت‌شده: '.$redirect);
        $state=bin2hex(random_bytes(32));
        $verifier=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
        google_reports_oauth_transaction_store($state,$verifier,(int)$actor['id']);
        $_SESSION['google_reports_oauth_state']=$state;
        $_SESSION['google_reports_oauth_verifier']=$verifier;
        $_SESSION['google_reports_oauth_owner']=(int)$actor['id'];
        $_SESSION['google_reports_oauth_created_at']=time();
        $challenge=rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=');
        $query=http_build_query([
            'client_id'=>$c['oauth_client_id'],
            'redirect_uri'=>$redirect,
            'response_type'=>'code',
            'scope'=>'https://www.googleapis.com/auth/analytics.readonly https://www.googleapis.com/auth/webmasters.readonly',
            'access_type'=>'offline',
            'prompt'=>'consent',
            'include_granted_scopes'=>'true',
            'state'=>$state,
            'code_challenge'=>$challenge,
            'code_challenge_method'=>'S256'
        ],'','&',PHP_QUERY_RFC3986);
        $authorizationUrl='https://accounts.google.com/o/oauth2/v2/auth?'.$query;
        if(!headers_sent()){
            header('Location: '.$authorizationUrl,true,303);
            exit;
        }
        $safeAuthorizationUrl=json_encode($authorizationUrl,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT);
        echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>انتقال به گوگل</title><body style="font-family:sans-serif;padding:32px;text-align:center"><h2>در حال انتقال به صفحه ورود گوگل…</h2><p><a href="'.htmlspecialchars($authorizationUrl,ENT_QUOTES,'UTF-8').'">ورود و تأیید دسترسی در گوگل</a></p><script>window.location.replace('.$safeAuthorizationUrl.');</script></body></html>';
        exit;
    }catch(Throwable $e){
        $diagnosticId='GRO-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
        error_log('Google Reports OAuth start failed ['.$diagnosticId.']: '.get_class($e).' / '.$e->getMessage());
        $_SESSION['google_reports_notice']='شروع اتصال گوگل ناموفق بود ('.$diagnosticId.'): '.($e instanceof RuntimeException?$e->getMessage():'خطای داخلی؛ شناسه را برای بررسی نگه دارید.');
        header('Location: '.CMS_BASE_PATH.'/admin/modules.php?module=google_reports',true,303);
        exit;
    }
}
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    $diagnosticStage='درخواست POST به ماژول رسید';
    $postedOperation=$_POST['operation']??$_POST['action']??'';
    if(!cms_csrf_valid($_POST['csrf']??null)){http_response_code(403);exit('درخواست معتبر نیست؛ اعتبارسنجی CSRF رد شد.');}
    $diagnosticStage='اعتبارسنجی امنیتی درخواست موفق بود';
    try{
        $action=$postedOperation;
        if(in_array($action,['collect_ga4_report','collect_gsc_report','collect_and_send','retry_request','receive_analysis'],true)&&function_exists('set_time_limit'))@set_time_limit(0);
        if($action==='save_settings'){
            google_reports_config_save($_POST);$notice='تنظیمات ماژول در فضای خصوصی ذخیره شد.';
        }elseif($action==='connect_google'){
            // Save credentials first, then start OAuth on a clean GET request.
            // This avoids losing the browser redirect in a POST response.
            $diagnosticStage='ذخیره اطلاعات اتصال';
            google_reports_config_save($_POST);
            $startUrl=CMS_BASE_PATH.'/admin/modules.php?module=google_reports&oauth_start=1';
            // Break the POST redirect chain before the external Google OAuth redirect.
            // Chromium applies form-action checks across redirect chains initiated by form submissions.
            // A same-origin HTML navigation starts a fresh, non-form navigation to oauth_start.
            $safeStartUrl=htmlspecialchars($startUrl,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            http_response_code(200);
            echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="refresh" content="0;url='.$safeStartUrl.'"><title>ادامه اتصال گوگل</title></head><body style="font-family:sans-serif;padding:32px;text-align:center"><h2>در حال آماده‌سازی اتصال گوگل…</h2><p><a href="'.$safeStartUrl.'">اگر انتقال خودکار انجام نشد، برای ادامه اتصال گوگل اینجا کلیک کنید.</a></p></body></html>';
            exit;
        }elseif($action==='refresh_gsc_site'){
            $stored=google_reports_config();
            $enteredUrl=trim((string)($stored['site_url']??''));
            if($enteredUrl==='')throw new RuntimeException('ابتدا آدرس سایت را ذخیره کنید.');
            $access=google_reports_access_token();
            $sitesResponse=google_reports_http('https://www.googleapis.com/webmasters/v3/sites','GET',null,$access);
            $propertyType=(string)($stored['gsc_property_type']??'url-prefix');
            if($propertyType==='domain') {
                $host=strtolower(trim(preg_replace('~^https?://~i','',$enteredUrl)??$enteredUrl,'/'));
                $target='sc-domain:'.preg_replace('/^www\\./i','',$host);
            } else {
                $target=$enteredUrl;
            }
            $matched='';
            foreach(($sitesResponse['siteEntry']??[]) as $entry) {
                if(!is_array($entry)||!google_reports_gsc_permission_allows_read($entry['permissionLevel']??null))continue;
                $candidate=(string)($entry['siteUrl']??'');
                if($candidate===$target){$matched=$candidate;break;}
            }
            $path=google_reports_config_path();
            $configData=google_reports_json_read($path,['schema'=>1]);
            if($matched==='') {
                unset($configData['selected_gsc_site']);
                $configData['gsc_discovery_status']='error';
                $configData['gsc_sites_error']='این حساب گوگل برای Property واردشده دسترسی مالک یا کاربر کامل ندارد؛ آدرس و نوع مالکیت را بررسی کنید.';
                google_reports_json_write($path,$configData);
                throw new RuntimeException($configData['gsc_sites_error']);
            }
            $configData['selected_gsc_site']=$matched;
            $configData['gsc_discovery_status']='ok';
            $configData['gsc_sites_checked_at']=gmdate(DATE_ATOM);
            unset($configData['gsc_sites_error']);
            google_reports_json_write($path,$configData);
            $notice='دسترسی Search Console تأیید شد و Property همین سایت انتخاب شد.';
        }elseif($action==='refresh_ga4_properties'){
            $properties=google_reports_discover_ga4_properties();
            $p=google_reports_config_path();$stored=google_reports_json_read($p,['schema'=>1]);
            $oldSelected=(string)($stored['selected_ga4_property']??'');$selectedValid=false;
            foreach($properties as $item){if((string)($item['id']??'')===$oldSelected){$selectedValid=true;break;}}
            $stored['ga4_properties']=$properties;
            $stored['properties_checked_at']=gmdate(DATE_ATOM);$stored['ga4_properties_checked_at']=$stored['properties_checked_at'];
            if(!$properties) {
                unset($stored['selected_ga4_property']);
                $stored['ga4_discovery_status']='error';
                $stored['ga4_properties_error']='این حساب گوگل هیچ Property قابل دسترسی در Google Analytics 4 ندارد.';
                google_reports_json_write($p,$stored);
                throw new RuntimeException($stored['ga4_properties_error']);
            }
            if(!$selectedValid){if(count($properties)===1)$stored['selected_ga4_property']=(string)$properties[0]['id'];else unset($stored['selected_ga4_property']);}
            $stored['ga4_discovery_status']='ok';
            unset($stored['ga4_properties_error'],$stored['property_discovery_error']);
            google_reports_json_write($p,$stored);
            $notice='فهرست '.count($properties).' شناسه و Property آنالیتیکس از گوگل دریافت و به‌روز شد.';
        }elseif($action==='save_ga4_property'){
            $propertyId=$_POST['property_id']??'';
            if(!is_string($propertyId)||!preg_match('/\A[0-9]{5,20}\z/D',$propertyId))throw new InvalidArgumentException('شناسه Property آنالیتیکس معتبر نیست.');
            $path=google_reports_config_path();$stored=google_reports_json_read($path,['schema'=>1]);
            $available=is_array($stored['ga4_properties']??null)?$stored['ga4_properties']:[];
            $valid=false;foreach($available as $item){if(is_array($item)&&($item['id']??'')===$propertyId){$valid=true;break;}}
            if(!$valid)throw new InvalidArgumentException('این Property در فهرست دسترسی‌های همین حساب گوگل نیست.');
            $stored['selected_ga4_property']=$propertyId;google_reports_json_write($path,$stored);
            $notice='Property گوگل آنالیتیکس ذخیره شد.';
        }elseif($action==='disconnect_google'){
            $p=google_reports_config_path();$c=google_reports_json_read($p,['schema'=>1]);foreach(['access_token','refresh_token','token_expires_at','google_connected_at','selected_ga4_property','selected_gsc_site','property_discovery_error','ga4_properties','gsc_sites','properties_checked_at','ga4_properties_checked_at','gsc_sites_checked_at','ga4_discovery_status','gsc_discovery_status','ga4_properties_error','gsc_sites_error'] as $k)unset($c[$k]);google_reports_json_write($p,$c);$notice='توکن‌های ذخیره‌شده این ماژول حذف شدند؛ مجوز برنامه در حساب گوگل جداگانه مدیریت می‌شود.';
        }elseif($action==='collect_ga4_report'){
            google_reports_collect_source_snapshot('ga4','manual_ga4');
            $notice='گزارش کامل Google Analytics 4 دریافت و ذخیره شد.';
        }elseif($action==='collect_gsc_report'){
            google_reports_collect_source_snapshot('gsc','manual_gsc');
            $notice='گزارش Google Search Console دریافت و ذخیره شد.';
        }elseif($action==='collect_and_send'){
            $cfg=google_reports_config();if(empty($cfg['repository'])||empty(cms_github_connection_status()['connected']))throw new RuntimeException('ابتدا اتصال مرکزی GitHub و مخزن مقصد این ماژول را تنظیم کنید.');
            $latestSnapshot=google_reports_collect_snapshot('manual');$package=google_reports_create_analysis_package($latestSnapshot,'manual');$notice='بسته داده برای ChatGPT در GitHub ثبت شد: '.$package['request_id'];
        }elseif($action==='retry_request'){
            $id=$_POST['request_id']??'';if(!is_string($id))throw new InvalidArgumentException('شناسه درخواست معتبر نیست.');$result=google_reports_retry_analysis_package($id);$notice='بسته تحلیل دوباره در GitHub ثبت شد: '.$result['request_id'];
        }elseif($action==='receive_analysis'){
            $cfg=google_reports_config();if(empty($cfg['repository'])||empty(cms_github_connection_status()['connected']))throw new RuntimeException('ابتدا اتصال مرکزی GitHub و مخزن مقصد این ماژول را تنظیم کنید.');
            $result=google_reports_sync_deliveries();$notice='دریافت تحلیل انجام شد؛ '.count($result['imported']).' تحلیل جدید وارد شد.';
        }elseif($action==='save_schedule'){
            if(($_POST['enabled']??'')==='1'){$cfg=google_reports_config();if(empty($cfg['refresh_token']['value'])||empty($cfg['repository'])||empty(cms_github_connection_status()['connected'])||empty($cfg['selected_ga4_property'])||empty($cfg['selected_gsc_site']))throw new RuntimeException('برای فعال‌کردن زمان‌بندی، اتصال گوگل، دسترسی هر دو منبع آماری و اتصال مرکزی GitHub را کامل کنید.');}
            google_reports_schedule_save($_POST);$notice='تنظیمات تحلیل دوره‌ای ذخیره شد.';
        }else throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
    }catch(Throwable $e){$diagnosticId='GR-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));error_log('Google Reports action failed ['.$diagnosticId.'] at stage ['.$diagnosticStage.']: '.get_class($e).' / '.$e->getMessage());$detail=trim($e->getMessage());$error='مرحله توقف: '.$diagnosticStage.' | شناسه: '.$diagnosticId.' | علت: '.($detail!==''?$detail:'خطای نامشخص از نوع '.get_class($e));}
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
$activeTab=in_array((string)($_POST['action']??''),['collect_ga4_report','collect_gsc_report','collect_and_send','retry_request','receive_analysis'],true)?'reports':'connections';
$connected=!empty($c['refresh_token']['value']);if(!$connected&&empty($notice)&&is_file(google_reports_base_root().'/config.json')&&!is_link(google_reports_base_root().'/config.json'))$notice='تنظیمات مشترک نسخه قبلی به فضای اختصاصی کاربران منتقل نشده است؛ برای حفظ جداسازی اطلاعات، Client ID و Secret را دوباره ثبت و حساب گوگل را برای این کاربر متصل کنید.';$githubReady=!empty($c['repository'])&&!empty(cms_github_connection_status()['connected']);$sourceReady=!empty($c['selected_ga4_property'])&&!empty($c['selected_gsc_site']);
$redirectDefault=(string)($c['redirect_uri']??'');
if(($_SERVER['REQUEST_METHOD']??'')==='POST'&&($_POST['action']??'')==='save_settings'&&is_string($_POST['redirect_uri']??null))$redirectDefault=$_POST['redirect_uri'];
$redirectPlaceholder='https://example.com'.CMS_BASE_PATH.'/admin/modules.php?module=google_reports&oauth_callback=1';
$redirectConfigured=google_reports_redirect_uri_is_valid($redirectDefault);
$secretConfigured=!empty($c['oauth_client_secret']);
$reportData=is_array($latestSnapshot['data']??null)?$latestSnapshot['data']:[];
$gscReport=is_array($reportData['gsc']['reports']??null)?$reportData['gsc']['reports']:[];
$ga4Report=is_array($reportData['ga4']['reports']??null)?$reportData['ga4']['reports']:[];
$gscSummary=is_array($gscReport['summary']['rows'][0]??null)?$gscReport['summary']['rows'][0]:[];
$ga4Summary=[];
$ga4SummaryReport=is_array($ga4Report['summary']??null)?$ga4Report['summary']:[];
$ga4MetricHeaders=is_array($ga4SummaryReport['metricHeaders']??null)?$ga4SummaryReport['metricHeaders']:[];
$ga4MetricValues=is_array($ga4SummaryReport['rows'][0]['metricValues']??null)?$ga4SummaryReport['rows'][0]['metricValues']:[];
foreach($ga4MetricHeaders as $index=>$header){$metricName=(string)($header['name']??'');if($metricName!=='')$ga4Summary[$metricName]=(string)($ga4MetricValues[$index]['value']??'0');}
$ga4ExtraSummary=is_array($ga4Report['summary_extra']??null)?$ga4Report['summary_extra']:[];
$ga4ExtraHeaders=is_array($ga4ExtraSummary['metricHeaders']??null)?$ga4ExtraSummary['metricHeaders']:[];
$ga4ExtraValues=is_array($ga4ExtraSummary['rows'][0]['metricValues']??null)?$ga4ExtraSummary['rows'][0]['metricValues']:[];
foreach($ga4ExtraHeaders as $index=>$header){$metricName=(string)($header['name']??'');if($metricName!=='')$ga4Summary[$metricName]=(string)($ga4ExtraValues[$index]['value']??'0');}

$formatReportNumber=static function($value,int $precision=0):string{
    if(!is_numeric($value))return '—';
    return number_format((float)$value,$precision,'.',',');
};
$gscTable=static function(array $rows)use($formatReportNumber):string{
    if(!$rows)return '<p class="gr-empty">داده‌ای برای نمایش وجود ندارد.</p>';
    $html='<div class="gr-table-wrap"><table class="gr-table"><thead><tr><th>صفحه یا عبارت</th><th>کلیک</th><th>نمایش</th><th>CTR</th><th>میانگین رتبه</th></tr></thead><tbody>';
    foreach(array_slice($rows,0,12) as $row){
        if(!is_array($row))continue;
        $keyParts=is_array($row['keys']??null)?array_values(array_filter(array_map(static fn($value):string=>is_scalar($value)?(string)$value:'',$row['keys']))):[];$key=implode(' / ',$keyParts);
        $title=trim((string)($row['pageTitle']??''));
        $keyHtml=cms_escape($key).($title!==''?'<small class="gr-page-title">'.cms_escape($title).'</small>':'');
        $html.='<tr><td dir="auto">'.$keyHtml.'</td><td>'.$formatReportNumber($row['clicks']??0).'</td><td>'.$formatReportNumber($row['impressions']??0).'</td><td>'.$formatReportNumber((float)($row['ctr']??0)*100,1).'%</td><td>'.$formatReportNumber($row['position']??0,1).'</td></tr>';
    }
    return $html.'</tbody></table></div>';
};
$ga4Labels=[
    'landingPagePlusQueryString'=>'مسیر صفحه فرود','pageTitle'=>'عنوان صفحه','sessionDefaultChannelGroup'=>'کانال ورودی','sessionSourceMedium'=>'منبع / رسانه',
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
<header class="gr-head"><div><h1>گزارش و تحلیل گوگل</h1></div><div class="gr-head-actions"><span class="gr-status <?= $connected?'is-on':'is-off' ?>"><?= $connected?'حساب گوگل متصل':'گوگل متصل نیست' ?></span><span class="gr-status <?= $gscReady?'is-on':'is-off' ?>"><?= $gscReady?'Search Console آماده':'Search Console در دسترس نیست' ?></span><span class="gr-status <?= $ga4Ready?'is-on':'is-off' ?>"><?= $ga4Ready?'Analytics آماده':'Analytics در دسترس نیست' ?></span></div></header>
<?php if($notice!==''):?><div class="gr-notice"><?=cms_escape($notice)?></div><?php endif;?><?php if($error!==''):?><div class="gr-error"><?=cms_escape($error)?></div><?php endif;?>
<nav class="gr-tabs" role="tablist" aria-label="بخش‌های گزارش گوگل" data-active-tab="<?=cms_escape($activeTab)?>"><button type="button" class="gr-tab <?= $activeTab==='connections'?'is-active':'' ?>" id="gr-tab-connections" role="tab" aria-selected="<?= $activeTab==='connections'?'true':'false' ?>" aria-controls="gr-connections-panel">اتصالات</button><button type="button" class="gr-tab <?= $activeTab==='reports'?'is-active':'' ?>" id="gr-tab-reports" role="tab" aria-selected="<?= $activeTab==='reports'?'true':'false' ?>" aria-controls="gr-reports-panel">گزارش‌گیری</button></nav>
<section class="gr-panel" id="gr-connections-panel" role="tabpanel" aria-labelledby="gr-tab-connections" <?= $activeTab==='connections' ? '' : 'hidden' ?>>
<section class="gr-grid">
<article class="gr-card gr-wide"><div class="gr-card-title"><div><span class="gr-step">01</span><h2>اتصال و دسترسی گوگل</h2></div></div>

<form method="post" class="gr-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="operation" value="save_settings">
<h3 class="gr-oauth-title">اتصال یکپارچه Google Search Console و Analytics</h3>
<div class="gr-fields">
<label class="gr-full">آدرس سایت<input name="site_url" type="text" value="<?=cms_escape((string)($c['site_url']??''))?>" placeholder="akampack.com" dir="ltr" autocomplete="url" spellcheck="false" required></label>
<label>نوع مالکیت در Search Console<select name="gsc_property_type"><option value="url-prefix" <?=($c['gsc_property_type']??'url-prefix')==='url-prefix'?'selected':''?>>آدرس دقیق سایت (URL Prefix)</option><option value="domain" <?=($c['gsc_property_type']??'url-prefix')==='domain'?'selected':''?>>کل دامنه و زیردامنه‌ها (Domain)</option></select></label>
<label>ایمیل حساب گوگل<input name="google_email" type="email" value="<?=cms_escape((string)($c['google_email']??''))?>" placeholder="name@gmail.com" dir="ltr" autocomplete="email"></label><label>Client ID<div class="gr-secret-field"><input id="gr-oauth-client-id" name="oauth_client_id" type="password" value="<?=cms_escape((string)($c['oauth_client_id']??''))?>" autocomplete="off" spellcheck="false" dir="ltr" placeholder="شناسه OAuth Client"><button type="button" class="gr-secret-toggle" data-secret-target="gr-oauth-client-id" aria-label="نمایش Client ID" title="نمایش Client ID"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7S2 19 12 19 2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg></button></div></label><label>Client Secret<div class="gr-secret-field"><input id="gr-oauth-secret" name="oauth_client_secret" type="password" value="" autocomplete="new-password" spellcheck="false" dir="ltr" placeholder="<?= $secretConfigured?'برای حفظ مقدار ذخیره‌شده خالی بگذارید':'Client Secret' ?>"><button type="button" class="gr-secret-toggle" data-secret-target="gr-oauth-secret" aria-label="نمایش Client Secret" title="نمایش Client Secret"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 19 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg></button></div><small class="gr-muted">مقدار ذخیره‌شده هرگز در صفحه یا کد HTML نمایش داده نمی‌شود؛ برای تغییر آن مقدار جدید وارد کنید.</small></label><label class="gr-full">Authorized Redirect URI<input name="redirect_uri" value="<?=cms_escape($redirectDefault)?>" dir="ltr" autocomplete="url" spellcheck="false" placeholder="<?=cms_escape($redirectPlaceholder)?>"></label></div>

<div class="gr-actions"><button class="primary" type="submit">ذخیره تنظیمات</button></div></form><form method="post" class="gr-form gr-connect-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="operation" value="connect_google"><div class="gr-actions"><button type="submit" <?=empty($c['oauth_client_id'])||empty($c['oauth_client_secret'])||empty($c['redirect_uri'])?'disabled':''?>><?= $connected?'اتصال مجدد به گوگل':'اتصال به گوگل' ?></button></div></form>
<div class="gr-actions">
<?php if(!empty($c['property_discovery_error'])||!empty($c['ga4_properties_error'])):?><p class="gr-error-inline"><?=cms_escape((string)($c['ga4_properties_error']??$c['property_discovery_error']))?></p><?php endif;?><?php if(!empty($c['gsc_sites_error'])):?><p class="gr-error-inline"><?=cms_escape((string)$c['gsc_sites_error'])?></p><?php endif;?>
<?php if($connected):?>
<form method="post" class="gr-form gr-property-refresh"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="refresh_gsc_site"><div class="gr-actions"><button type="submit">بررسی و دریافت Property سرچ کنسول</button><?php if(!empty($c['gsc_sites_checked_at'])):?><small class="gr-muted">آخرین بررسی: <?=cms_escape(cms_content_admin_tehran_datetime($c['gsc_sites_checked_at']))?></small><?php endif;?></div></form>
<form method="post" class="gr-form gr-property-refresh"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="refresh_ga4_properties"><div class="gr-actions"><button type="submit">دریافت شناسه‌های آنالیتیکس</button><?php if(!empty($c['properties_checked_at'])):?><small class="gr-muted">آخرین به‌روزرسانی: <?=cms_escape(cms_content_admin_tehran_datetime($c['properties_checked_at']))?></small><?php endif;?></div></form>
<?php endif;?>
<?php if($connected&&!empty($c['ga4_properties'])&&is_array($c['ga4_properties'])):?>
<form method="post" class="gr-form gr-property-select"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="save_ga4_property"><label>Property گوگل آنالیتیکس مربوط به همین سایت<select name="property_id" required><option value="">انتخاب Property</option><?php foreach($c['ga4_properties'] as $propertyOption): if(!is_array($propertyOption))continue; ?><option value="<?=cms_escape((string)($propertyOption['id']??''))?>" <?=((string)($c['selected_ga4_property']??''))===(string)($propertyOption['id']??'')?'selected':''?>><?=cms_escape((string)($propertyOption['display_name']??'GA4'))?> — <?=cms_escape((string)($propertyOption['account']??''))?> (<?=cms_escape((string)($propertyOption['id']??''))?>)</option><?php endforeach;?></select></label><div class="gr-actions"><button type="submit">ذخیره Property آنالیتیکس</button></div></form>
<form method="post" class="gr-form gr-ga4-report-shortcut"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="collect_ga4_report"><div class="gr-actions"><button type="submit" <?=(!$connected||!$ga4Ready)?'disabled':''?>>دریافت گزارش آنالیتیکس</button></div></form>
<?php endif;?><?php if($connected):?><form method="post" onsubmit="return confirm('اتصال گوگل این ماژول پاک شود؟')"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="disconnect_google"><button class="danger" type="submit">پاک‌کردن اتصال محلی</button></form><?php endif;?></div></article>
<article class="gr-card"><div class="gr-card-title"><div><span class="gr-step">02</span><h2>مقصد بسته‌های تحلیل</h2></div></div>
<form method="post" class="gr-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="save_settings"><label>مخزن مقصد<input name="repository" value="<?=cms_escape((string)($c['repository']??''))?>" placeholder="owner/repository" dir="ltr"></label><label>شاخه مقصد<input name="branch" value="<?=cms_escape((string)($c['branch']??'main'))?>" dir="ltr"></label><div class="gr-actions"><button type="submit">ذخیره مقصد</button><a href="<?=cms_escape(CMS_BASE_PATH.'/admin/connections.php')?>">مدیریت اتصال مرکزی GitHub</a></div></form></article>
<article class="gr-card"><div class="gr-card-title"><div><span class="gr-step">03</span><h2>زمان‌بندی تحلیل</h2></div></div>
<form method="post" class="gr-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="save_schedule"><label class="gr-check"><input type="checkbox" name="enabled" value="1" <?=!empty($schedule['enabled'])?'checked':''?>> جمع‌آوری و ساخت بسته به‌صورت دوره‌ای فعال باشد</label><label>فاصله اجرای خودکار (روز)<input type="number" name="interval_days" min="1" max="90" value="<?=cms_escape((string)$schedule['interval_days'])?>"></label><label>بازه گزارش آماری (روز)<input type="number" name="report_days" min="1" max="90" value="<?=cms_escape((string)($schedule['report_days']??60))?>"></label><label>تاریخ شروع (شمسی)<input type="text" name="start_date" value="<?=cms_escape(google_reports_jalali_date_from_gregorian((string)$schedule['start_date']))?>" placeholder="۱۴۰۵/۰۹/۲۶" inputmode="numeric" dir="ltr" required></label><div class="gr-actions"><button type="submit">ذخیره زمان‌بندی</button></div></form></article>

</section>
</section>
<section class="gr-panel" id="gr-reports-panel" role="tabpanel" aria-labelledby="gr-tab-reports" <?= $activeTab==='reports' ? '' : 'hidden' ?>>
<article class="gr-card"><div class="gr-card-title"><div><span class="gr-step">04</span><h2>دریافت گزارش و تحلیل هوشمند</h2></div></div>
<div class="gr-actions gr-stack">
<form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="collect_ga4_report"><button type="submit" <?=(!$connected||!$ga4Ready)?'disabled':''?>>دریافت گزارش آنالیتیکس</button></form>
<form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="collect_gsc_report"><button type="submit" <?=(!$connected||!$gscReady)?'disabled':''?>>دریافت گزارش Search Console</button></form>
<form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="collect_and_send"><button class="primary" type="submit" <?=(!$connected||!$githubReady||!$sourceReady)?'disabled':''?>>دریافت هر دو گزارش و ارسال بسته تحلیل</button></form>
<form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="receive_analysis"><button type="submit" <?=!$githubReady?'disabled':''?>>دریافت تحلیل‌های آماده</button></form></div></article>
<section class="gr-card gr-history gr-snapshot"><div class="gr-card-title"><div><h2>گزارش آخر دریافت‌شده</h2></div><?php if($latestSnapshot):?><span class="gr-count"><?=cms_escape(cms_content_admin_tehran_datetime($latestSnapshot['created_at']??null))?></span><?php endif;?></div>
<?php if(!$latestSnapshot):?><p class="gr-empty">هنوز گزارشی دریافت نشده است. ابتدا اتصال هر دو منبع گوگل را کامل کنید.</p><?php else:?>
<p class="gr-muted">بازه گزارش: <?=cms_escape(google_reports_jalali_date_from_gregorian((string)($latestSnapshot['period']['start_date']??'')))?> تا <?=cms_escape(google_reports_jalali_date_from_gregorian((string)($latestSnapshot['period']['end_date']??'')))?></p>
<div class="gr-report-group"><h3>Google Search Console</h3><?php if(($reportData['gsc']['status']??'')==='ok'):?><div class="gr-metrics"><article><small>کلیک</small><strong><?=$formatReportNumber($gscSummary['clicks']??0)?></strong></article><article><small>نمایش در گوگل</small><strong><?=$formatReportNumber($gscSummary['impressions']??0)?></strong></article><article><small>نرخ کلیک</small><strong><?=$formatReportNumber((float)($gscSummary['ctr']??0)*100,1)?>٪</strong></article><article><small>میانگین رتبه</small><strong><?=$formatReportNumber($gscSummary['position']??0,1)?></strong></article></div><div class="gr-report-tables"><div><h4>صفحات برتر</h4><?=$gscTable($gscReport['pages']['rows']??[])?></div><div><h4>عبارت‌های جست‌وجوشده</h4><?=$gscTable($gscReport['queries']['rows']??[])?></div><div><h4>روند روزانه</h4><?=$gscTable($gscReport['daily']['rows']??[])?></div><div><h4>دستگاه‌ها</h4><?=$gscTable($gscReport['devices']['rows']??[])?></div><div><h4>کشورها</h4><?=$gscTable($gscReport['countries']['rows']??[])?></div><div><h4>ظاهر در نتایج جست‌وجو</h4><?=$gscTable($gscReport['search_appearance']['rows']??[])?></div><div><h4>ترکیب صفحه و عبارت</h4><?=$gscTable($gscReport['page_queries']['rows']??[])?></div></div>
<?php $sitemapReport=is_array($gscReport['sitemaps']??null)?$gscReport['sitemaps']:[];$indexingReport=is_array($gscReport['indexing']??null)?$gscReport['indexing']:[];?>
<div class="gr-report-subsection"><h4>وضعیت نقشه‌های سایت</h4>
<div class="gr-metrics"><article><small>URLهای ارسال‌شده</small><strong><?=$formatReportNumber($sitemapReport['submitted_urls']??0)?></strong></article><article><small>URLهای ایندکس‌شده</small><strong><?=$formatReportNumber($sitemapReport['indexed_urls']??0)?></strong></article><article><small>صفحات بررسی‌شده</small><strong><?=$formatReportNumber($indexingReport['checked_urls']??0)?></strong></article></div>
<?php if(!empty($sitemapReport['items'])):?><div class="gr-table-wrap"><table class="gr-table"><thead><tr><th>مسیر Sitemap</th><th>آخرین ارسال</th><th>تعداد خطا</th><th>هشدار</th><th>وضعیت</th><th>جزئیات</th></tr></thead><tbody><?php foreach(array_slice($sitemapReport['items'],0,30) as $sitemapItem):if(!is_array($sitemapItem))continue;?><tr><td dir="ltr"><?=cms_escape((string)($sitemapItem['path']??''))?></td><td><?=cms_escape((string)($sitemapItem['last_submitted']??'—'))?></td><td><?=$formatReportNumber($sitemapItem['errors']??0)?></td><td><?=$formatReportNumber($sitemapItem['warnings']??0)?></td><td><?=!empty($sitemapItem['is_pending'])?'در انتظار پردازش':'ثبت‌شده'?></td><td><?php foreach(($sitemapItem['contents']??[]) as $contentItem):if(!is_array($contentItem))continue;?><small><?=cms_escape((string)($contentItem['type']??''))?>: <?=$formatReportNumber($contentItem['submitted']??0)?> / <?=$formatReportNumber($contentItem['indexed']??0)?><br></small><?php endforeach;?></td></tr><?php endforeach;?></tbody></table></div><?php else:?><p class="gr-empty">اطلاعات Sitemap از Search Console دریافت نشد یا موردی ثبت نشده است.</p><?php endif;?>
<?php if(!empty($sitemapReport['errors'])):?><p class="gr-warning"><?=cms_escape(implode(' | ',array_map('strval',$sitemapReport['errors'])))?></p><?php endif;?></div>
<div class="gr-report-subsection"><h4>بررسی وضعیت ایندکس صفحات</h4>
<?php if(!empty($indexingReport['inspections'])):?><div class="gr-table-wrap"><table class="gr-table"><thead><tr><th>نشانی صفحه</th><th>نتیجه</th><th>وضعیت پوشش</th><th>وضعیت ایندکس</th><th>دسترسی ربات</th><th>دریافت صفحه</th><th>آخرین خزش</th><th>Canonical سایت</th><th>Canonical گوگل</th></tr></thead><tbody><?php foreach($indexingReport['inspections'] as $inspectionItem):if(!is_array($inspectionItem))continue;?><tr><td dir="ltr"><?=cms_escape((string)($inspectionItem['url']??''))?></td><td><?=cms_escape((string)($inspectionItem['verdict']??'نامشخص'))?></td><td><?=cms_escape((string)($inspectionItem['coverage_state']??''))?></td><td><?=cms_escape((string)($inspectionItem['indexing_state']??''))?></td><td><?=cms_escape((string)($inspectionItem['robots_txt_state']??''))?></td><td><?=cms_escape((string)($inspectionItem['page_fetch_state']??''))?></td><td><?=cms_escape((string)($inspectionItem['last_crawl_time']??'—'))?></td><td dir="ltr"><?=cms_escape((string)($inspectionItem['user_canonical']??''))?></td><td dir="ltr"><?=cms_escape((string)($inspectionItem['google_canonical']??''))?></td></tr><?php endforeach;?></tbody></table></div><?php else:?><p class="gr-empty">هنوز نتیجه‌ای از بررسی ایندکس صفحات دریافت نشده است.</p><?php endif;?>
<?php if(!empty($indexingReport['errors'])):?><p class="gr-warning"><?php foreach(array_slice($indexingReport['errors'],0,8) as $inspectionError):if(!is_array($inspectionError))continue;?><?=cms_escape((string)($inspectionError['url']??''))?>: <?=cms_escape((string)($inspectionError['error']??''))?>؛ <?php endforeach;?></p><?php endif;?></div><?php else:?><p class="gr-error-inline"><?=cms_escape((string)($reportData['gsc']['message']??'این سرویس در گزارش انتخاب نشده است.'))?></p><?php endif;?></div>
<div class="gr-report-group"><h3>Google Analytics 4</h3><?php if(($reportData['ga4']['status']??'')==='ok'):?><div class="gr-metrics"><article><small>کل کاربران</small><strong><?=$formatReportNumber($ga4Summary['totalUsers']??0)?></strong></article><article><small>کاربران فعال</small><strong><?=$formatReportNumber($ga4Summary['activeUsers']??0)?></strong></article><article><small>کاربران جدید</small><strong><?=$formatReportNumber($ga4Summary['newUsers']??0)?></strong></article><article><small>جلسات</small><strong><?=$formatReportNumber($ga4Summary['sessions']??0)?></strong></article><article><small>جلسات درگیر</small><strong><?=$formatReportNumber($ga4Summary['engagedSessions']??0)?></strong></article><article><small>بازدید صفحات</small><strong><?=$formatReportNumber($ga4Summary['screenPageViews']??0)?></strong></article><article><small>نرخ تعامل</small><strong><?=$formatReportNumber((float)($ga4Summary['engagementRate']??0)*100,1)?>٪</strong></article><article><small>میانگین مدت جلسه</small><strong><?=$formatReportNumber($ga4Summary['averageSessionDuration']??0,1)?></strong></article><article><small>نرخ خروج</small><strong><?=$formatReportNumber((float)($ga4Summary['bounceRate']??0)*100,1)?>٪</strong></article><article><small>رویدادها</small><strong><?=$formatReportNumber($ga4Summary['eventCount']??0)?></strong></article><article><small>رویدادهای کلیدی</small><strong><?=$formatReportNumber($ga4Summary['keyEvents']??0)?></strong></article><article><small>درآمد کل</small><strong><?=$formatReportNumber($ga4Summary['totalRevenue']??0,2)?></strong></article></div><div class="gr-report-tables"><div><h4>کانال‌های ورودی</h4><?=$ga4Table($ga4Report['channels']??[])?></div><div><h4>صفحات فرود</h4><?=$ga4Table($ga4Report['landing_pages']??[])?></div><div><h4>منابع و رسانه‌ها</h4><?=$ga4Table($ga4Report['sources']??[])?></div><div><h4>روند روزانه</h4><?=$ga4Table($ga4Report['daily']??[])?></div><div><h4>شهرها</h4><?=$ga4Table($ga4Report['cities']??[])?></div><div><h4>مرورگرها</h4><?=$ga4Table($ga4Report['browsers']??[])?></div><div><h4>سیستم‌عامل‌ها</h4><?=$ga4Table($ga4Report['operating_systems']??[])?></div><div><h4>رویدادها</h4><?=$ga4Table($ga4Report['events']??[])?></div></div><?php else:?><p class="gr-error-inline"><?=cms_escape((string)($reportData['ga4']['message']??'این سرویس در گزارش انتخاب نشده است.'))?></p><?php endif;?></div>
<?php if(!empty($latestSnapshot['collection_warnings'])):?><p class="gr-warning"><?=cms_escape(implode(' | ',array_map('strval',$latestSnapshot['collection_warnings'])))?></p><?php endif;?>
<?php endif;?></section>


<section class="gr-card gr-history"><div class="gr-card-title"><div><span class="gr-step">05</span><h2>صف بسته‌های تحلیل</h2></div><span class="gr-count"><?=count($requests)?> بسته</span></div>
<?php if(!$requests):?><p class="gr-empty">هنوز بسته‌ای برای ChatGPT ارسال نشده است.</p><?php else:foreach($requests as $request):$requestStatus=(string)($request['status']??'sent');$requestLabel=!empty($request['imported'])?'تحلیل دریافت شده':($requestStatus==='send_failed'?'ارسال بسته به GitHub ناموفق':($requestStatus==='sending'?'در حال ثبت سفارش':'منتظر تحویل ChatGPT'));?><article class="gr-history-item"><div><strong><?=cms_escape((string)($request['request_id']??''))?></strong><small><?=cms_escape(cms_content_admin_tehran_datetime($request['created_at']??null))?> · <?=cms_escape($requestLabel)?></small></div><?php if($githubReady&&in_array($requestStatus,['send_failed','sending'],true)&&empty($request['imported'])):?><form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="retry_request"><input type="hidden" name="request_id" value="<?=cms_escape((string)($request['request_id']??''))?>"><button type="submit">ارسال مجدد بسته</button></form><?php endif;?></article><?php endforeach;endif;?>
</section>
<section class="gr-card gr-history"><div class="gr-card-title"><div><span class="gr-step">06</span><h2>آرشیو گزارش‌ها و تحلیل‌ها</h2></div><span class="gr-count"><?=count($history)?> مورد</span></div>
<?php if(!$history):?><p class="gr-empty">هنوز تحلیلی دریافت نشده است.</p><?php else:foreach($history as $item):?><article class="gr-history-item"><div><strong><?=cms_escape((string)($item['site']['url']??$item['site']['gsc_property']??'گزارش گوگل'))?></strong><small><?=cms_escape(google_reports_jalali_date_from_gregorian((string)($item['period']['start_date']??'')))?> تا <?=cms_escape(google_reports_jalali_date_from_gregorian((string)($item['period']['end_date']??'')))?> · <?=cms_escape(cms_content_admin_tehran_datetime($item['received_at']??null))?></small></div><details><summary>مشاهده تحلیل</summary><div class="gr-analysis"><?=nl2br(cms_escape(is_string($item['analysis']['overview']??null)?$item['analysis']['overview']:(is_string($item['analysis']['summary']??null)?$item['analysis']['summary']:json_encode($item['analysis'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT))))?></div><?php if(is_array($item['analysis']['findings']??null)&&$item['analysis']['findings']):?><div class="gr-findings"><strong>یافته‌ها</strong><ul><?php foreach($item['analysis']['findings'] as $finding):if(!is_array($finding))continue;?><li><strong><?=cms_escape((string)($finding['title']??'یافته'))?></strong> — <?=cms_escape((string)($finding['interpretation']??''))?><?php if(isset($finding['value'])):?> <small>(<?=cms_escape((string)$finding['value'])?>)</small><?php endif;?></li><?php endforeach;?></ul></div><?php endif;?><?php $savedActions=is_array($item['actions']??null)?$item['actions']:(is_array($item['analysis']['actions']??null)?$item['analysis']['actions']:[]);if($savedActions):?><div class="gr-findings"><strong>اقدام‌های پیشنهادی</strong><ul><?php foreach($savedActions as $action):?><li><?=cms_escape(is_string($action)?$action:(string)($action['title']??$action['action']??''))?></li><?php endforeach;?></ul></div><?php endif;?></details></article><?php endforeach;endif;?>
</section>
</section>
<p class="gr-foot">اجرای خودکار نیازمند Cron سرور است؛ راهنمای نصب در فایل README ماژول آمده است.</p>
</main></body></html>
