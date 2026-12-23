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
if(array_key_exists('job_status',$_GET)){
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){header('Allow: GET');http_response_code(405);exit;}
    $jobId=$_GET['job_status'];
    if(!is_string($jobId)){http_response_code(404);exit;}
    try{$jobStatus=google_reports_manual_job_status($jobId,(int)$actor['id']);}
    catch(Throwable $statusError){$jobStatus=null;}
    if($jobStatus===null){http_response_code(404);exit;}
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode($jobStatus,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    exit;
}
$notice=(string)($_SESSION['google_reports_notice']??'');unset($_SESSION['google_reports_notice']);$error='';$latestSnapshot=null;$createdJobId='';$diagnosticStage='آماده‌سازی صفحه';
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
        google_reports_oauth_callback($code,$state);
        $_SESSION['google_reports_notice']='اتصال گوگل انجام شد؛ حالا Property آنالیتیکس مربوط به همین سایت را انتخاب و ذخیره کن.';
    }catch(Throwable $e){$diagnosticId='GRC-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));error_log('Google Reports OAuth callback failed ['.$diagnosticId.']: '.get_class($e).' / '.$e->getMessage());$_SESSION['google_reports_notice']='اتصال گوگل ناموفق بود ('.$diagnosticId.'): '.($e instanceof RuntimeException?$e->getMessage():'خطای داخلی؛ شناسه را برای بررسی نگه دارید.');}
    $returnToSettings = !empty($_SESSION['google_reports_return_to_settings']);
    unset($_SESSION['google_reports_return_to_settings']);
    header('Location: '.CMS_BASE_PATH.($returnToSettings?'/admin/settings.php?tab=connections':'/admin/module.php?module=google_reports'),true,303);exit;
}
if(isset($_GET['oauth_start'])){
    try{
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')throw new RuntimeException('درخواست شروع اتصال معتبر نیست.');
        $c=google_reports_config();
        $redirect=(string)($c['redirect_uri']??'');
        if(($c['oauth_client_id']??'')===''||($c['oauth_client_secret']??'')===''||!google_reports_redirect_uri_is_valid($redirect))throw new RuntimeException('Client ID یا Client Secret ثبت نشده، یا Authorized Redirect URI با مسیر بازگشت این ماژول مطابقت ندارد. آدرس ثبت‌شده: '.$redirect);
        $state=bin2hex(random_bytes(32));
        $verifier=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
        google_reports_oauth_transaction_store($state,$verifier);
        $_SESSION['google_reports_oauth_state']=$state;
        $_SESSION['google_reports_oauth_verifier']=$verifier;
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
        $returnToSettings = !empty($_SESSION['google_reports_return_to_settings']);
        if ($returnToSettings) unset($_SESSION['google_reports_return_to_settings']);
        header('Location: '.CMS_BASE_PATH.($returnToSettings?'/admin/settings.php?tab=connections':'/admin/module.php?module=google_reports'),true,303);
        exit;
    }
}
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    $diagnosticStage='درخواست POST به ماژول رسید';
    $postedOperation=$_POST['operation']??$_POST['action']??'';
    if(!cms_csrf_valid($_POST['csrf']??null)){http_response_code(403);exit('درخواست معتبر نیست؛ اعتبارسنجی CSRF رد شد.');}
    $diagnosticStage='اعتبارسنجی امنیتی درخواست موفق بود';
    $action=is_string($postedOperation)?$postedOperation:'';
    $releaseSessionLock=in_array($action,['refresh_gsc_site','refresh_ga4_properties','collect_ga4_report','collect_gsc_report','collect_report','collect_and_send','send_analysis_order','retry_request','sync_analysis_status'],true)
        &&session_status()===PHP_SESSION_ACTIVE;
    try{
        if($releaseSessionLock&&!session_write_close())throw new RuntimeException('آزادسازی قفل نشست پیش از عملیات طولانی ممکن نشد.');
        if(in_array($action,['collect_ga4_report','collect_gsc_report','collect_report','collect_and_send'],true)&&!empty(google_reports_schedule()['enabled']))throw new RuntimeException('گزارش اتوماتیک روشن است؛ گزارش‌های اجراشده را از این بخش ببینید. برای دریافت دستی، ابتدا زمان‌بندی را خاموش کنید.');
        // Manual collection, order submission and synchronization actions are queued; no unlimited PHP request time is needed.
        if($action==='save_settings'){
            google_reports_config_save($_POST);$notice='تنظیمات ماژول در فضای خصوصی ذخیره شد.';
        }elseif($action==='connect_google'){
            if(($_POST['return_to_settings']??'')==='1')$_SESSION['google_reports_return_to_settings']=true;
            // Save credentials first, then start OAuth on a clean GET request.
            // This avoids losing the browser redirect in a POST response.
            $diagnosticStage='ذخیره اطلاعات اتصال';
            google_reports_config_save($_POST);
            $startUrl=CMS_BASE_PATH.'/admin/module.php?module=google_reports&oauth_start=1';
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
            $gscError='این حساب گوگل برای Property واردشده دسترسی مالک یا کاربر کامل ندارد؛ آدرس و نوع مالکیت را بررسی کنید.';
            google_reports_config_update(static function(array $config)use($matched,$gscError):array{
                if($matched===''){
                    unset($config['selected_gsc_site']);
                    $config['gsc_discovery_status']='error';
                    $config['gsc_sites_error']=$gscError;
                }else{
                    $config['selected_gsc_site']=$matched;
                    $config['gsc_discovery_status']='ok';
                    $config['gsc_sites_checked_at']=gmdate(DATE_ATOM);
                    unset($config['gsc_sites_error']);
                }
                return $config;
            });
            if($matched==='')throw new RuntimeException($gscError);
            $notice='دسترسی Search Console تأیید شد و Property همین سایت انتخاب شد.';
        }elseif($action==='refresh_ga4_properties'){
            $properties=google_reports_discover_ga4_properties();
            $ga4Error='این حساب گوگل هیچ Property قابل دسترسی در Google Analytics 4 ندارد.';
            google_reports_config_update(static function(array $stored)use($properties,$ga4Error):array{
                $oldSelected=(string)($stored['selected_ga4_property']??'');$selectedValid=false;
                foreach($properties as $item){if((string)($item['id']??'')===$oldSelected){$selectedValid=true;break;}}
                $stored['ga4_properties']=$properties;
                $stored['properties_checked_at']=gmdate(DATE_ATOM);$stored['ga4_properties_checked_at']=$stored['properties_checked_at'];
                if(!$properties){
                    unset($stored['selected_ga4_property']);
                    $stored['ga4_discovery_status']='error';
                    $stored['ga4_properties_error']=$ga4Error;
                    return $stored;
                }
                if(!$selectedValid){if(count($properties)===1)$stored['selected_ga4_property']=(string)$properties[0]['id'];else unset($stored['selected_ga4_property']);}
                $stored['ga4_discovery_status']='ok';
                unset($stored['ga4_properties_error'],$stored['property_discovery_error']);
                return $stored;
            });
            if(!$properties)throw new RuntimeException($ga4Error);
            $notice='فهرست '.count($properties).' شناسه و Property آنالیتیکس از گوگل دریافت و به‌روز شد.';
        }elseif($action==='save_ga4_property'){
            $propertyId=$_POST['property_id']??'';
            if(!is_string($propertyId)||!preg_match('/\A[0-9]{5,20}\z/D',$propertyId))throw new InvalidArgumentException('شناسه Property آنالیتیکس معتبر نیست.');
            google_reports_config_update(static function(array $stored)use($propertyId):array{
                $available=is_array($stored['ga4_properties']??null)?$stored['ga4_properties']:[];
                $valid=false;foreach($available as $item){if(is_array($item)&&($item['id']??'')===$propertyId){$valid=true;break;}}
                if(!$valid)throw new InvalidArgumentException('این Property در فهرست دسترسی‌های همین حساب گوگل نیست.');
                $stored['selected_ga4_property']=$propertyId;
                return $stored;
            });
            $notice='Property گوگل آنالیتیکس ذخیره شد.';
        }elseif($action==='disconnect_google'){
            if(($_POST['confirm_disconnect']??'')!=='1')throw new InvalidArgumentException('برای قطع اتصال گوگل، تأیید صریح را فعال کنید.');
            google_reports_disconnect();
            $notice='توکن‌های ذخیره‌شده این ماژول حذف شدند؛ مجوز برنامه در حساب گوگل جداگانه مدیریت می‌شود.';
        }elseif($action==='collect_ga4_report'){
            $job=google_reports_manual_job_create('collect_ga4_report',(int)$actor['id']);
            $createdJobId=(string)$job['job_id'];
            $notice='دریافت گزارش Google Analytics 4 در صف پردازش پس‌زمینه قرار گرفت.';
        }elseif($action==='collect_gsc_report'){
            $job=google_reports_manual_job_create('collect_gsc_report',(int)$actor['id']);
            $createdJobId=(string)$job['job_id'];
            $notice='دریافت گزارش Search Console در صف پردازش پس‌زمینه قرار گرفت.';
        }elseif($action==='collect_report'){
            $job=google_reports_manual_job_create('collect_report',(int)$actor['id']);
            $createdJobId=(string)$job['job_id'];
            $notice='دریافت گزارش تلفیقی در صف پردازش پس‌زمینه قرار گرفت.';
        }elseif($action==='send_analysis_order'){
            $snapshotId=$_POST['snapshot_id']??'';
            if(!is_string($snapshotId)||preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D',$snapshotId)!==1)throw new InvalidArgumentException('شناسه گزارش برای ثبت سفارش معتبر نیست.');
            if(empty(cms_github_repository_settings()['repository'])||empty(cms_github_connection_status()['connected']))throw new RuntimeException('ابتدا اتصال مرکزی GitHub و مخزن سفارش‌ها را در صفحه گیت‌هاب تنظیم کنید.');
            $targetSnapshot=null;foreach(google_reports_snapshot_archive(5) as $candidate){if(($candidate['snapshot_id']??'')===$snapshotId){$targetSnapshot=$candidate;break;}}
            if(!is_array($targetSnapshot))throw new RuntimeException('گزارش انتخاب‌شده دیگر در آرشیو پنج‌گانه موجود نیست؛ گزارش را دوباره دریافت کنید.');
            foreach(google_reports_requests() as $existingRequest){if(($existingRequest['snapshot_id']??'')===$snapshotId&&!in_array((string)($existingRequest['status']??''),['send_failed'],true))throw new RuntimeException('برای این گزارش قبلاً سفارش تحلیل ثبت شده است. وضعیت همان سفارش را بررسی کنید.');}
            $job=google_reports_manual_job_create('send_analysis_order',(int)$actor['id'],['snapshot_id'=>$snapshotId]);
            $createdJobId=(string)$job['job_id'];
            $latestSnapshot=$targetSnapshot;$notice='ثبت سفارش تحلیل این گزارش در صف پردازش پس‌زمینه قرار گرفت.';
        }elseif($action==='collect_and_send'){
            $cfg=google_reports_config();if(empty($cfg['refresh_token']['value'])||empty($cfg['selected_ga4_property'])||empty($cfg['selected_gsc_site']))throw new RuntimeException('ابتدا اتصال گوگل و دسترسی هر دو منبع آماری را کامل کنید.');
            if(empty(cms_github_repository_settings()['repository'])||empty(cms_github_connection_status()['connected']))throw new RuntimeException('ابتدا اتصال مرکزی GitHub و مخزن سفارش‌ها را در صفحه گیت‌هاب تنظیم کنید.');
            $job=google_reports_manual_job_create('collect_and_send',(int)$actor['id']);$createdJobId=(string)$job['job_id'];
            $notice='درخواست گزارش‌گیری ثبت شد و در صف پردازش پس‌زمینه قرار گرفت. شناسه پیگیری: '.$job['job_id'];
        }elseif($action==='retry_request'){
            $id=$_POST['request_id']??'';
            if(!is_string($id)||preg_match('/\\A(?:google-reports-[1-5]|gr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8})\\z/D',$id)!==1)throw new InvalidArgumentException('شناسه درخواست معتبر نیست.');
            $job=google_reports_manual_job_create('retry_request',(int)$actor['id'],['request_id'=>$id]);
            $createdJobId=(string)$job['job_id'];
            $notice='ارسال مجدد بسته تحلیل در صف پردازش پس‌زمینه قرار گرفت.';
        }elseif($action==='sync_analysis_status'){
            $job=google_reports_manual_job_create('sync_analysis_status',(int)$actor['id']);
            $createdJobId=(string)$job['job_id'];
            $notice='بررسی وضعیت سفارش‌ها و دریافت تحویل‌ها در صف پردازش پس‌زمینه قرار گرفت.';
        }elseif($action==='save_schedule'){
            if(($_POST['enabled']??'')==='1'){$cfg=google_reports_config();if(empty($cfg['refresh_token']['value'])||empty(cms_github_repository_settings()['repository'])||empty(cms_github_connection_status()['connected'])||empty($cfg['selected_ga4_property'])||empty($cfg['selected_gsc_site']))throw new RuntimeException('برای فعال‌کردن زمان‌بندی، اتصال گوگل، دسترسی هر دو منبع آماری و اتصال مرکزی GitHub را کامل کنید.');}
            google_reports_schedule_save($_POST);$notice='تنظیمات تحلیل دوره‌ای ذخیره شد.';
        }else throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
    }catch(Throwable $e){$diagnosticId='GR-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));error_log('Google Reports action failed ['.$diagnosticId.'] at stage ['.$diagnosticStage.']: '.get_class($e).' / '.$e->getMessage());$detail=trim($e->getMessage());$error='مرحله توقف: '.$diagnosticStage.' | شناسه: '.$diagnosticId.' | علت: '.($detail!==''?$detail:'خطای نامشخص از نوع '.get_class($e));}
    finally{
        if($releaseSessionLock&&session_status()===PHP_SESSION_NONE){
            cms_auth_start();
            $actor=cms_require_permission('settings.manage');
        }
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_POST['return_to_settings'] ?? '') === '1'
    && ($action ?? '') !== 'connect_google') {
    $_SESSION['google_reports_notice'] = $error !== '' ? $error : ($notice !== '' ? $notice : 'اتصال گوگل به‌روزرسانی شد.');
    header('Location: '.CMS_BASE_PATH.'/admin/settings.php?tab=connections', true, 303);
    exit;
}
// Delivery synchronization runs in the background worker, never during page rendering.
$snapshotArchive=google_reports_snapshot_archive(5);
$postedAction=is_string($_POST['action']??$_POST['operation']??null)?(string)($_POST['action']??$_POST['operation']):'';
$transientActions=['collect_ga4_report','collect_gsc_report','collect_report','collect_and_send','send_analysis_order','sync_analysis_status'];
// Use POST/Redirect/GET. Refreshing the result page therefore cannot
// resubmit a collection or restore its transient analysis.
if(($_SERVER['REQUEST_METHOD']??'')==='POST'&&$error===''&&in_array($postedAction,$transientActions,true)){
    if($createdJobId!==''){
        if($notice!=='')$_SESSION['google_reports_notice']=$notice;
        header('Location: '.CMS_BASE_PATH.'/admin/module.php?module=google_reports&tab=reports&job='.rawurlencode($createdJobId),true,303);
        exit;
    }
    if($latestSnapshot===null&&$postedAction==='sync_analysis_status')$latestSnapshot=$snapshotArchive[0]??null;
    $flashSnapshotId=(string)($latestSnapshot['snapshot_id']??'');
    if($flashSnapshotId!==''){
        if($notice!=='')$_SESSION['google_reports_notice']=$notice;
        $_SESSION['google_reports_flash_snapshot_id']=$flashSnapshotId;
        header('Location: '.CMS_BASE_PATH.'/admin/module.php?module=google_reports&tab=reports&flash_report=1',true,303);
        exit;
    }
}
$flashReportId='';$flashJobId='';
if(($_SERVER['REQUEST_METHOD']??'')==='GET'){
    if(($_GET['flash_report']??'')==='1'){
        $flashReportId=is_string($_SESSION['google_reports_flash_snapshot_id']??null)?(string)$_SESSION['google_reports_flash_snapshot_id']:'';
        unset($_SESSION['google_reports_flash_snapshot_id']);
    }
    if(is_string($_GET['job']??null))$flashJobId=(string)$_GET['job'];
}
$manualJobStatus=null;
if($flashJobId!==''){
    try{$manualJobStatus=google_reports_manual_job_status($flashJobId,(int)$actor['id']);}
    catch(Throwable $statusError){$manualJobStatus=null;}
}
$c=google_reports_config();$schedule=google_reports_schedule();$history=google_reports_history();$requests=google_reports_requests();
$defaultTab='reports';$requestedTab=(string)($_GET['tab']??$defaultTab);$requestedTab=in_array($requestedTab,['archive','reports','settings'],true)?$requestedTab:$defaultTab;
$archiveRequested=$requestedTab==='archive'&&is_string($_GET['report']??null)?(string)$_GET['report']:'';
$archiveReportSelected=$archiveRequested!=='';
$selectedSnapshotId=$flashReportId!==''?$flashReportId:$archiveRequested;
if($selectedSnapshotId!==''){
    foreach($snapshotArchive as $archivedSnapshot){
        if(($archivedSnapshot['snapshot_id']??'')===$selectedSnapshotId){$latestSnapshot=$archivedSnapshot;break;}
    }
}
$activeTab=in_array($postedAction,$transientActions,true)?'reports':($postedAction==='save_schedule'?'settings':(in_array($postedAction,['save_settings','connect_google','disconnect_google','refresh_gsc_site','refresh_ga4_properties','save_ga4_property'],true)?'settings':((($_SERVER['REQUEST_METHOD']??'')==='POST')?'reports':$requestedTab)));
$showTransientReport=$flashReportId!==''&&$latestSnapshot!==null;

$connected=!empty($c['refresh_token']['value']);if(!$connected&&empty($notice)&&!empty($c['oauth_client_id']))$notice='اتصال Google برای این سایت کامل نیست؛ Client ID و Client Secret را بررسی کنید و اتصال گوگل را دوباره برقرار کنید.';$githubReady=!empty(cms_github_repository_settings()['repository'])&&!empty(cms_github_connection_status()['connected']);$sourceReady=!empty($c['selected_ga4_property'])&&!empty($c['selected_gsc_site']);
$redirectDefault=(string)($c['redirect_uri']??'');
if(($_SERVER['REQUEST_METHOD']??'')==='POST'&&($_POST['action']??'')==='save_settings'&&is_string($_POST['redirect_uri']??null))$redirectDefault=$_POST['redirect_uri'];
$redirectPlaceholder='https://example.com'.CMS_BASE_PATH.'/admin/module.php?module=google_reports&oauth_callback=1';
$redirectConfigured=google_reports_redirect_uri_is_valid($redirectDefault);
$secretConfigured=!empty($c['oauth_client_secret']);
$reportData=is_array($latestSnapshot['data']??null)?$latestSnapshot['data']:[];
$gscReport=is_array($reportData['gsc']['reports']??null)?$reportData['gsc']['reports']:[];
$ga4Report=is_array($reportData['ga4']['reports']??null)?$reportData['ga4']['reports']:[];
$gscSummary=is_array($gscReport['summary']['rows'][0]??null)?$gscReport['summary']['rows'][0]:[];

$ga4Summary=[];
foreach(['summary','summary_extra'] as $summaryKey){
    $summaryReport=is_array($ga4Report[$summaryKey]??null)?$ga4Report[$summaryKey]:[];
    $headers=is_array($summaryReport['metricHeaders']??null)?$summaryReport['metricHeaders']:[];
    $values=is_array($summaryReport['rows'][0]['metricValues']??null)?$summaryReport['rows'][0]['metricValues']:[];
    foreach($headers as $index=>$header){
        $metricName=(string)($header['name']??'');
        if($metricName!=='')$ga4Summary[$metricName]=(string)($values[$index]['value']??'0');
    }
}
$ga4Labels=[
    'landingPagePlusQueryString'=>'صفحه فرود','pageTitle'=>'عنوان صفحه','pageHeading'=>'عنوان اصلی صفحه','sessionDefaultChannelGroup'=>'منابع ورودی بازدیدکنندگان','sessionSourceMedium'=>'لینک‌های خارجی به سایت',
    'city'=>'شهرهای بازدیدکنندگان','browser'=>'مرورگرهای بازدیدکنندگان','operatingSystem'=>'سیستم‌عامل‌های بازدیدکنندگان','date'=>'تاریخ','eventName'=>'نام رویداد',
    'totalUsers'=>'کل کاربران','activeUsers'=>'کاربران فعال','newUsers'=>'کاربران جدید','sessions'=>'تعداد ورود',
    'engagedSessions'=>'جلسات درگیر','engagementRate'=>'نرخ تعامل','bounceRate'=>'خروج سریع','screenPageViews'=>'بازدید صفحات',
    'eventCount'=>'تعداد رویداد','keyEvents'=>'رویدادهای کلیدی','averageSessionDuration'=>'میانگین مدت جلسه','totalRevenue'=>'درآمد'
];
$formatReportNumber=static function($value,int $precision=0):string{
    if(!is_numeric($value))return '—';
    $formatted=number_format((float)$value,$precision,'.',',');
    return strtr($formatted,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
};
$ga4Rows=static function(string $key)use($ga4Report):array{
    $report=is_array($ga4Report[$key]??null)?$ga4Report[$key]:[];
    $dimensionHeaders=is_array($report['dimensionHeaders']??null)?$report['dimensionHeaders']:[];
    $metricHeaders=is_array($report['metricHeaders']??null)?$report['metricHeaders']:[];
    $rows=[];
    foreach(is_array($report['rows']??null)?$report['rows']:[] as $row){
        if(!is_array($row))continue;
        $item=[];
        foreach($dimensionHeaders as $index=>$header){
            $name=(string)($header['name']??'');
            if($name!=='')$item[$name]=(string)($row['dimensionValues'][$index]['value']??'');
        }
        foreach($metricHeaders as $index=>$header){
            $name=(string)($header['name']??'');
            if($name!=='')$item[$name]=$row['metricValues'][$index]['value']??'0';
        }
        if($item)$rows[]=$item;
    }
    return $rows;
};
$cityNames=['Tehran'=>'تهران','Mashhad'=>'مشهد','Isfahan'=>'اصفهان','Shiraz'=>'شیراز','Tabriz'=>'تبریز','Karaj'=>'کرج','Qom'=>'قم','Ahvaz'=>'اهواز','Urmia'=>'ارومیه','Kerman'=>'کرمان','Yazd'=>'یزد','Rasht'=>'رشت','Sari'=>'ساری','Berlin'=>'برلین','Munich'=>'مونیخ','Hamburg'=>'هامبورگ','Frankfurt'=>'فرانکفورت','Paris'=>'پاریس','London'=>'لندن','New York'=>'نیویورک','Los Angeles'=>'لس‌آنجلس','Toronto'=>'تورنتو','Vancouver'=>'ونکوور','Istanbul'=>'استانبول','Dubai'=>'دبی','Abu Dhabi'=>'ابوظبی','Doha'=>'دوحه','Riyadh'=>'ریاض','Tokyo'=>'توکیو','Seoul'=>'سئول','Singapore'=>'سنگاپور','Barcelona'=>'بارسلونا','Madrid'=>'مادرید','Rome'=>'رم','Amsterdam'=>'آمستردام','Vienna'=>'وین','Zurich'=>'زوریخ','Stockholm'=>'استکهلم','Moscow'=>'مسکو','Baku'=>'باکو','Yerevan'=>'ایروان','Tbilisi'=>'تفلیس','(not set)'=>'نامشخص'];
$osNames=['Windows'=>'ویندوز','Macintosh'=>'مک','macOS'=>'مک','Android'=>'اندروید','iOS'=>'آی‌او‌اس','Linux'=>'لینوکس','Chrome OS'=>'کروم‌اواس','(not set)'=>'نامشخص'];
$browserNames=['Chrome'=>'کروم','Safari'=>'سافاری','Samsung Internet'=>'سامسونگ اینترنت','Firefox'=>'فایرفاکس','Edge'=>'اج','Opera'=>'اپرا','Android Webview'=>'مرورگر داخلی اندروید','Safari (in-app)'=>'سافاری داخل برنامه','YaBrowser'=>'یاندکس','(not set)'=>'نامشخص'];
$channelNames=['Organic Search'=>'جستجوی طبیعی','Direct'=>'ورود مستقیم','Referral'=>'ورود از وب‌سایت‌ها','Organic Social'=>'شبکه‌های اجتماعی','Paid Search'=>'جستجوی پولی','Cross-network'=>'تبلیغات چندشبکه‌ای','Display'=>'تبلیغات نمایشی','Email'=>'ایمیل','Affiliates'=>'همکاری در فروش','Organic Shopping'=>'خرید طبیعی','Paid Social'=>'شبکه‌های اجتماعی پولی','Paid Video'=>'ویدئوی پولی','Organic Video'=>'ویدئوی طبیعی','SMS'=>'پیامک','Audio'=>'تبلیغات صوتی','Mobile Push Notifications'=>'اعلان‌های موبایل','Unassigned'=>'منبع نامشخص','(not set)'=>'منبع نامشخص','AI Assistant'=>'ابزارهای هوش مصنوعی'];
$sourceNames=['google / organic'=>'گوگل','(direct) / (none)'=>'ورود مستقیم','bing / organic'=>'بینگ','(not set)'=>'منبع نامشخص','ig / social'=>'اینستاگرام','alikave.ir / referral'=>'سایت alikave.ir','chatgpt.com / ai-assistant'=>'چت‌جی‌پی‌تی','t.co / referral'=>'ایکس','twitter / social'=>'ایکس','twitter.com / referral'=>'ایکس','x / social'=>'ایکس','x.com / referral'=>'ایکس'];
$localizeGa4Value=static function(string $key,mixed $value)use($cityNames,$osNames,$browserNames,$channelNames,$sourceNames):string{
    $text=(string)$value;
    if($key==='city')return $cityNames[$text]??$text;
    if($key==='operatingSystem')return $osNames[$text]??$text;
    if($key==='browser')return $browserNames[$text]??$text;
    if($key==='sessionDefaultChannelGroup')return $channelNames[$text]??$text;
    if($key==='sessionSourceMedium')return $sourceNames[strtolower(trim($text))]??$text;
    return $text;
};
$siteUrlForReport=(string)($latestSnapshot['site']['url']??'');
$safeLandingHref=static function(mixed $value)use($siteUrlForReport):string{
    $base=trim($siteUrlForReport);
    if($base==='')return '';
    if(!preg_match('#\Ahttps?://#i',$base))$base='https://'.$base;
    $baseParts=parse_url($base);
    if(!is_array($baseParts)||empty($baseParts['host']))return '';
    $raw=trim((string)$value);
    if($raw==='')return '';
    $target=preg_match('#\Ahttps?://#i',$raw)?$raw:rtrim($base,'/').'/'.ltrim($raw,'/');
    $targetParts=parse_url($target);
    if(!is_array($targetParts)||!in_array(strtolower((string)($targetParts['scheme']??'')),['http','https'],true)||strtolower((string)($targetParts['host']??''))!==strtolower((string)$baseParts['host'])||isset($targetParts['user'])||isset($targetParts['pass']))return '';
    return $target;
};
$sharedRowCounts=[];
foreach(['channels','sources','browsers','cities'] as $sharedKey){
    $sharedRows=$ga4Rows($sharedKey);
    if($sharedKey==='cities'){
        $sharedRows=array_values(array_filter($sharedRows,static function(array $row):bool{
            $city=strtolower(trim((string)($row['city']??'')));
            return $city!==''&&!in_array($city,['(not set)','not set','unknown','نامشخص','undefined','null'],true);
        }));
    }
    $sharedRowCounts[]=min(6,count($sharedRows));
}
$sharedRowLimit=$sharedRowCounts?min($sharedRowCounts):6;
$renderGa4Table=static function(string $key,string $title,int $initialLimit=35)use($ga4Rows,$ga4Report,$ga4Labels,$formatReportNumber,$localizeGa4Value,$safeLandingHref):string{
    $rows=$ga4Rows($key);
    if($key==='cities'){
        $rows=array_values(array_filter($rows,static function(array $row):bool{
            $city=strtolower(trim((string)($row['city']??'')));
            return $city!==''&&!in_array($city,['(not set)','not set','unknown','نامشخص','undefined','null'],true);
        }));
        usort($rows,static fn(array $a,array $b):int=>(float)($b['totalUsers']??0)<=>(float)($a['totalUsers']??0));
    }
    $showTableHeading=!in_array($key,['channels','sources','browsers','cities','operating_systems','operatingSystems','os'],true);
    if(!$rows){$reportError=trim((string)($ga4Report[$key]['_error']??''));$emptyMessage=$reportError!==''?'خطا: '.$reportError:'داده‌ای برنگشت.';return '<section class="gr-data-block">'.($showTableHeading?'<h4>'.cms_escape($title).'</h4>':'').'<p class="gr-empty">'.cms_escape($emptyMessage).'</p></section>';}
    $columns=array_keys($rows[0]);
    $hiddenColumns=['keyEvents','totalRevenue','pagePath','pageTitle','landingPage','landingPagePlusQueryString','engagedSessions'];if($key==='landing_pages')$hiddenColumns[]='pageHeading';
    $columns=array_values(array_filter($columns,static fn(string $column):bool=>!in_array($column,$hiddenColumns,true)));
    if(in_array($key,['cities','sources','channels'],true))$columns=array_values(array_filter($columns,static fn(string $column):bool=>$column!=='sessions'));
    if($key==='browsers')$columns=array_values(array_filter($columns,static fn(string $column):bool=>in_array($column,['browser','totalUsers'],true)));
    $rows=array_slice($rows,0,35);
    $initialLimit=min(count($rows),max(0,$initialLimit));
    $tableClass=in_array($key,['channels','sources'],true)?' ga4-half-table':(in_array($key,['browsers','cities'],true)?' ga4-half-table ga4-location-browser-table':'');
    $html='<section class="gr-data-block'.$tableClass.'">'.($showTableHeading?'<h4>'.cms_escape($title).'</h4>':'').'<div class="gr-expandable-table"><div class="gr-table-wrap"><table class="gr-table"><thead><tr>';
    if($key==='landing_pages')$html.='<th>مسیرهای ورود بازدیدکنندگان</th>';
    foreach($columns as $column)$html.='<th>'.cms_escape($column==='totalUsers'?'تعداد کاربران':($ga4Labels[$column]??$column)).'</th>';
    $html.='</tr></thead><tbody>';
    foreach($rows as $index=>$row){
        $html.='<tr'.($index>=$initialLimit?' data-expand-row hidden':'').'>';
        if($key==='landing_pages'){
            $landingTitle=trim((string)($row['pageHeading']??''));if($landingTitle==='')$landingTitle=trim((string)($row['pageTitle']??''));if($landingTitle==='')$landingTitle='بدون عنوان';
            $landingHref=$safeLandingHref($row['landingPagePlusQueryString']??'');
            $landingCell=$landingHref!==''?'<a href="'.cms_escape($landingHref).'" target="_blank" rel="noopener noreferrer">'.cms_escape($landingTitle).'</a>':cms_escape($landingTitle);
            $html.='<td dir="auto">'.$landingCell.'</td>';
        }
        foreach($columns as $column){
            $value=$row[$column]??'';
            if(in_array($column,['totalUsers','activeUsers','newUsers','sessions','engagedSessions','screenPageViews','eventCount','averageSessionDuration','totalRevenue','keyEvents','bounceRate','engagementRate'],true)){$precision=in_array($column,['averageSessionDuration','totalRevenue','bounceRate','engagementRate'],true)?1:0;if(in_array($column,['bounceRate','engagementRate'],true))$value=(float)$value*100;$value=$formatReportNumber($value,$precision);}
            else $value=$localizeGa4Value($column,$value);
            $html.='<td dir="auto">'.cms_escape((string)$value).'</td>';
        }
        $html.='</tr>';
    }
    $html.='</tbody></table></div>';
    if(count($rows)>$initialLimit)$html.='<button type="button" class="seo-expand-rows gr-expand-rows" aria-expanded="false" title="نمایش ردیف‌های بیشتر">+</button>';
    return $html.'</div></section>';
};
$renderGscTable=static function(array $rows,string $title,bool $isPages=false)use($formatReportNumber):string{
    $heading=$isPages?'صفحات برتر دیده شده در گوگل':$title;
    if(!$rows)return '<section class="gr-data-block"><p class="gr-empty">داده‌ای وجود ندارد.</p></section>';
    $rows=array_slice($rows,0,35);
    $tableId=$isPages?'gsc-pages':'gsc-queries';
    $columnHeading=$isPages?'صفحات برتر دیده شده در گوگل':'کلمات سرچ‌شده توسط کاربران';
    $html='<section'.($isPages?'':' id="gsc-queries"').' class="gr-data-block"><div class="gr-expandable-table"><div class="gr-table-wrap"><table class="gr-table"><thead><tr><th>'.cms_escape($columnHeading).'</th><th>تعداد بازدید</th><th>نمایش در گوگل</th><th>درصد کلیک</th><th>رتبه گوگل</th></tr></thead><tbody>';
    foreach($rows as $index=>$row){
        if(!is_array($row))continue;
        $keyParts=is_array($row['keys']??null)?array_values(array_filter(array_map(static fn($value):string=>is_scalar($value)?(string)$value:'',$row['keys']))):[];
        $key=implode(' / ',$keyParts);
        $rawKey=$key;
        $titleText=trim((string)($row['pageTitle']??''));
        if($titleText!=='')$key.=' — '.$titleText;
        $ctr=(float)($row['ctr']??0)*100;
        $href='';$display=$titleText!==''?$titleText:$key;
        if($isPages&&filter_var($rawKey,FILTER_VALIDATE_URL)!==false){$scheme=strtolower((string)parse_url($rawKey,PHP_URL_SCHEME));if(in_array($scheme,['http','https'],true))$href=$rawKey;}
        $cell=$href!==''?'<a href="'.cms_escape($href).'" target="_blank" rel="noopener noreferrer">'.cms_escape($display).'</a>':cms_escape($display);
        $html.='<tr'.($index>=10?' data-expand-row hidden':'').'><td dir="auto">'.$cell.'</td><td>'.$formatReportNumber($row['clicks']??0).'</td><td>'.$formatReportNumber($row['impressions']??0).'</td><td>'.$formatReportNumber($ctr,1).'٪</td><td>'.$formatReportNumber($row['position']??0,1).'</td></tr>';
    }
    $html.='</tbody></table></div>';
    if(count($rows)>10)$html.='<button type="button" class="seo-expand-rows gr-expand-rows" aria-expanded="false" title="نمایش ردیف‌های بیشتر">+</button>';
    return $html.'</div></section>';
};
$latestAnalysis=null;
$latestRequest=null;
if($latestSnapshot){
    foreach($requests as $requestItem){
        if(($requestItem['snapshot_id']??'')===($latestSnapshot['snapshot_id']??'')){
            $latestRequest=$requestItem;
            break;
        }
    }
    if(($showTransientReport||$archiveReportSelected)&&$latestRequest){
        foreach($history as $historyItem){
            if(($historyItem['request_id']??'')===($latestRequest['request_id']??'')){
                $latestAnalysis=$historyItem;
                break;
            }
        }
    }
}
$orderStatus=(string)($latestRequest['order_status']??($latestRequest['status']??''));
$analysisProgressText=match($orderStatus){
    'pending','sent','sending'=>'منتظر بررسی ChatGPT',
    'processing'=>'ChatGPT در حال تحلیل',
    'delivery_received'=>'پاسخ دریافت شد؛ در حال اعتبارسنجی',
    'needs_revision'=>'نیازمند اصلاح سفارش',
    'failed','send_failed'=>'پردازش ناموفق',
    'completed'=>'تحلیل تکمیل شد',
    default=>'در انتظار ثبت سفارش',
};
// Historical snapshots and failed/completed orders must not appear as a
// live progress run whenever the page is opened. Keep progress visible only
// for the current collection/order POST or an order that is still in flight.
$progressPostAction=in_array($postedAction,['collect_ga4_report','collect_gsc_report','collect_report','collect_and_send','send_analysis_order','sync_analysis_status'],true)
    &&($_SERVER['REQUEST_METHOD']??'')==='POST';
$activeOrder=in_array($orderStatus,['pending','sent','sending','processing','delivery_received'],true);
$progressStarted=($progressPostAction&&($latestRequest!==null||$error!==''))||$activeOrder;
$ga4StageError=$progressPostAction&&$error!==''&&strpos($error,'GA4:')!==false;
$gscStageError=$progressPostAction&&$error!==''&&strpos($error,'Search Console:')!==false;
// Never derive the current POST progress from a previously archived snapshot.
$currentCollectionSnapshot=(($progressPostAction&&in_array($postedAction,['collect_ga4_report','collect_gsc_report','collect_report','collect_and_send'],true))||$showTransientReport)&&$latestSnapshot!==null&&$error==='';
$ga4StageDone=$currentCollectionSnapshot&&($reportData['ga4']['status']??'')==='ok';
$gscStageDone=$currentCollectionSnapshot&&($reportData['gsc']['status']??'')==='ok';
if($progressPostAction&&$error!==''&&!$latestSnapshot&&$ga4StageError&&!$gscStageError)$gscStageDone=true;
if($progressPostAction&&$error!==''&&!$latestSnapshot&&$gscStageError&&!$ga4StageError)$ga4StageDone=true;
$analysisStageError=$progressPostAction&&$error!==''&&$latestSnapshot&&!is_array($latestAnalysis)&&!$ga4StageError&&!$gscStageError;
$analysisSentToChatGpt=in_array($orderStatus,['pending','sent','sending','processing','delivery_received','completed'],true);
$analysisStageDone=is_array($latestAnalysis)||$analysisSentToChatGpt;
$progressStages=[
    ['label'=>'گوگل آنالیتیکس','done'=>$ga4StageDone,'error'=>$ga4StageError],
    ['label'=>'گوگل کنسول','done'=>$gscStageDone,'error'=>$gscStageError],
    ['label'=>'ارسال گزارش به ChatGPT','done'=>$analysisStageDone,'error'=>$analysisStageError],
];
$progressDone=count(array_filter($progressStages,static fn(array $stage):bool=>$stage['done']||$stage['error']));
$progressHasErrors=(bool)array_filter($progressStages,static fn(array $stage):bool=>$stage['error']);
$progressPercent=$progressDone===3?100:$progressDone*33;
if($progressDone===2)$progressPercent=66;
if($progressDone===1)$progressPercent=33;
$progressFa=static fn(int $value):string=>strtr((string)$value,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
$ga4MetricCards=[];
foreach(['totalUsers','newUsers','sessions','bounceRate','screenPageViews'] as $metricKey){
    // Always render the five headline GA4 metrics; show an em dash only if the API omitted a value.
    $ga4MetricCards[$metricKey]=$ga4Summary[$metricKey]??null;
}
$gscCtr=(float)($gscSummary['ctr']??0)*100;
$gscPosition=(float)($gscSummary['position']??0);
$gscCtrState=$gscCtr>=4?'is-good':($gscCtr>=2?'is-warning':'is-bad');
$gscPositionState=$gscPosition>0&&$gscPosition<=10?'is-good':($gscPosition>10&&$gscPosition<=20?'is-warning':'is-bad');
$gscReady=!empty($c['selected_gsc_site']);
$ga4Ready=!empty($c['selected_ga4_property']);

$csrf=cms_csrf_token();$asset=CMS_BASE_PATH.'/admin/module.php?module=google_reports&module_asset=';
?><!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>گزارش و تحلیل گوگل</title>
<link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/assets/typography.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/style-panel1.css'))?>"><link rel="stylesheet" href="<?=cms_escape(cms_asset_url('/admin/assets/admin-common.css'))?>"><link rel="stylesheet" href="<?=cms_escape($asset.'style.css')?>">
<script src="<?=cms_escape($asset.'script.js')?>" defer></script></head><body>
<?php $adminUser=$actor;$activeSection='module-google_reports';$adminTitle='گزارش و تحلیل گوگل';require dirname(__DIR__,2).'/admin/layout-start.php';?>
<main class="google-reports">
<header class="gr-head"><div></div><div class="gr-head-actions"><span class="gr-status <?= $connected?'is-on':'is-off' ?>"><?= $connected?'حساب گوگل متصل':'گوگل متصل نیست' ?></span><span class="gr-status <?= $gscReady?'is-on':'is-off' ?>"><?= $gscReady?'Search Console آماده':'Search Console در دسترس نیست' ?></span><span class="gr-status <?= $ga4Ready?'is-on':'is-off' ?>"><?= $ga4Ready?'Analytics آماده':'Analytics در دسترس نیست' ?></span></div></header>
<?php if($notice!==''):?><div class="gr-notice"><?=cms_escape($notice)?></div><?php endif;?><?php if($error!==''):?><div class="gr-error"><?=cms_escape($error)?></div><?php endif;?>
<nav class="gr-tabs" role="tablist" aria-label="بخش‌های گزارش گوگل" data-active-tab="<?=cms_escape($activeTab)?>">
<button type="button" class="gr-tab <?= $activeTab==='archive'?'is-active':'' ?>" id="gr-tab-archive" role="tab" aria-selected="<?= $activeTab==='archive'?'true':'false' ?>" aria-controls="gr-archive-panel">آرشیو گزارش‌ها</button>
<button type="button" class="gr-tab <?= $activeTab==='reports'?'is-active':'' ?>" id="gr-tab-reports" role="tab" aria-selected="<?= $activeTab==='reports'?'true':'false' ?>" aria-controls="gr-reports-panel">گزارش‌گیری</button>
<button type="button" class="gr-tab <?= $activeTab==='settings'?'is-active':'' ?>" id="gr-tab-settings" role="tab" aria-selected="<?= $activeTab==='settings'?'true':'false' ?>" aria-controls="gr-settings-panel">تنظیمات</button>
</nav>
<section class="gr-panel" id="gr-settings-panel" role="tabpanel" aria-labelledby="gr-tab-settings" <?= $activeTab==='settings' ? '' : 'hidden' ?>>
<section class="gr-grid">
<article class="gr-card gr-wide"><div class="gr-card-title"><div><span class="gr-step">01</span><h2>اتصال و دسترسی گوگل</h2></div></div>

<div class="gr-oauth-controls"><form method="post" class="gr-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="operation" value="save_settings">
<h3 class="gr-oauth-title">اتصال یکپارچه Google Search Console و Analytics</h3>
<div class="gr-fields">
<label class="gr-full">آدرس سایت<input name="site_url" type="text" value="<?=cms_escape((string)($c['site_url']??''))?>" placeholder="akampack.com" dir="ltr" autocomplete="url" spellcheck="false" required></label>
<label>نوع مالکیت در Search Console<select name="gsc_property_type"><option value="url-prefix" <?=($c['gsc_property_type']??'url-prefix')==='url-prefix'?'selected':''?>>آدرس دقیق سایت (URL Prefix)</option><option value="domain" <?=($c['gsc_property_type']??'url-prefix')==='domain'?'selected':''?>>کل دامنه و زیردامنه‌ها (Domain)</option></select></label>
<label>ایمیل حساب گوگل<input name="google_email" type="email" value="<?=cms_escape((string)($c['google_email']??''))?>" placeholder="name@gmail.com" dir="ltr" autocomplete="email"></label><label>Client ID<div class="gr-secret-field"><input id="gr-oauth-client-id" name="oauth_client_id" type="password" value="<?=cms_escape((string)($c['oauth_client_id']??''))?>" autocomplete="off" spellcheck="false" dir="ltr" placeholder="شناسه OAuth Client"><button type="button" class="gr-secret-toggle" data-secret-target="gr-oauth-client-id" aria-label="نمایش Client ID" title="نمایش Client ID"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7S2 19 12 19 2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg></button></div></label><label>Client Secret<div class="gr-secret-field"><input id="gr-oauth-secret" name="oauth_client_secret" type="password" value="" autocomplete="new-password" spellcheck="false" dir="ltr" placeholder="<?= $secretConfigured?'برای حفظ مقدار ذخیره‌شده خالی بگذارید':'Client Secret' ?>"><button type="button" class="gr-secret-toggle" data-secret-target="gr-oauth-secret" aria-label="نمایش Client Secret" title="نمایش Client Secret"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 19 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg></button></div></label><label class="gr-full">Authorized Redirect URI<input name="redirect_uri" value="<?=cms_escape($redirectDefault)?>" dir="ltr" autocomplete="url" spellcheck="false" placeholder="<?=cms_escape($redirectPlaceholder)?>"></label></div>

<div class="gr-actions"><button class="primary" type="submit">ذخیره تنظیمات</button></div></form>
<div class="gr-control-row"><form method="post" class="gr-form gr-connect-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="operation" value="connect_google"><div class="gr-actions"><button type="submit" <?=empty($c['oauth_client_id'])||empty($c['oauth_client_secret'])||empty($c['redirect_uri'])?'disabled':''?>><?= $connected?'اتصال مجدد به گوگل':'اتصال به گوگل' ?></button></div></form></div></div>
<?php if(!empty($c['property_discovery_error'])||!empty($c['ga4_properties_error'])):?><p class="gr-error-inline"><?=cms_escape((string)($c['ga4_properties_error']??$c['property_discovery_error']))?></p><?php endif;?><?php if(!empty($c['gsc_sites_error'])):?><p class="gr-error-inline"><?=cms_escape((string)$c['gsc_sites_error'])?></p><?php endif;?>
<?php if($connected):?>
<div class="gr-control-row">
<form method="post" class="gr-form gr-property-refresh"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="refresh_gsc_site"><div class="gr-actions"><button type="submit">دریافت Property سرچ کنسول</button></div></form>
<form method="post" class="gr-form gr-property-refresh"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="refresh_ga4_properties"><div class="gr-actions"><button type="submit">به‌روزرسانی Propertyهای آنالیتیکس</button></div></form>
</div>
<?php endif;?>
<?php if($connected&&!empty($c['ga4_properties'])&&is_array($c['ga4_properties'])):?>
<div class="gr-control-row gr-property-row"><form method="post" class="gr-form gr-property-select"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="save_ga4_property"><label>Property آنالیتیکس<select name="property_id" required><option value="">انتخاب Property</option><?php foreach($c['ga4_properties'] as $propertyOption): if(!is_array($propertyOption))continue; ?><option value="<?=cms_escape((string)($propertyOption['id']??''))?>" <?=((string)($c['selected_ga4_property']??''))===(string)($propertyOption['id']??'')?'selected':''?>><?=cms_escape((string)($propertyOption['display_name']??'GA4'))?> — <?=cms_escape((string)($propertyOption['account']??''))?> (<?=cms_escape((string)($propertyOption['id']??''))?>)</option><?php endforeach;?></select></label><div class="gr-actions"><button type="submit">ذخیره Property</button></div></form>
</div>
<?php endif;?>
<?php if($connected):?><form method="post" class="gr-disconnect"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="disconnect_google"><label><input type="checkbox" name="confirm_disconnect" value="1" required> قطع اتصال و حذف توکن‌های ذخیره‌شده را تأیید می‌کنم.</label><button class="danger" type="submit">قطع اتصال گوگل</button></form><?php endif;?></article>
<article class="gr-card"><div class="gr-card-title"><div><span class="gr-step">02</span><h2>زمان‌بندی تحلیل</h2></div></div>
<form method="post" class="gr-form gr-schedule-form"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="save_schedule"><div class="gr-schedule-state"><span>گزارش اتوماتیک</span><button type="submit" name="enabled" value="<?=!empty($schedule['enabled'])?'0':'1'?>" class="gr-schedule-toggle <?=!empty($schedule['enabled'])?'is-on':'is-off'?>" role="switch" aria-checked="<?=!empty($schedule['enabled'])?'true':'false'?>" aria-label="<?=!empty($schedule['enabled'])?'خاموش کردن گزارش اتوماتیک':'روشن کردن گزارش اتوماتیک'?>"><span class="gr-schedule-toggle-track"><i></i></span><b><?=!empty($schedule['enabled'])?'روشن':'خاموش'?></b></button></div><label>فاصله اجرای خودکار (روز)<input type="number" name="interval_days" min="1" max="90" value="<?=cms_escape((string)$schedule['interval_days'])?>"></label><label>بازه گزارش آماری (روز)<input type="number" name="report_days" min="1" max="90" value="<?=cms_escape((string)($schedule['report_days']??60))?>"></label><label>تاریخ شروع (شمسی)<input type="text" name="start_date" value="<?=cms_escape(google_reports_jalali_date_from_gregorian((string)$schedule['start_date']))?>" placeholder="۱۴۰۵/۰۹/۲۶" inputmode="numeric" dir="ltr" required></label><p class="gr-schedule-help"><?=!empty($schedule['enabled'])?'گزارش‌ها طبق زمان‌بندی ساخته و برای تحلیل ارسال می‌شوند؛ دریافت دستی غیرفعال است.':'گزارش اتوماتیک خاموش است؛ تب «گزارش‌گیری» فعال می‌شود و گزارش‌های دستی نیز در آرشیو ذخیره می‌شوند.'?></p></form></article>

</section>
</section>
<section class="gr-panel" id="gr-reports-panel" role="tabpanel" aria-labelledby="gr-tab-reports" <?= $activeTab==='reports' ? '' : 'hidden' ?>>
<article class="gr-card gr-report-toolbar">
<div class="gr-report-toolbar-head"><div><h2>گزارش‌گیری سایت</h2><p>دریافت و ذخیره آمار Google Analytics و Search Console</p></div></div>
<div class="gr-report-actions">
<form method="post"><input type="hidden" name="csrf" value="<?=cms_escape($csrf)?>"><input type="hidden" name="action" value="collect_and_send"><button type="submit" <?=(!$connected||!$sourceReady||!$githubReady||!empty($schedule['enabled']))?'disabled':''?>>دریافت گزارش و ارسال برای تحلیل</button></form>
</div>
</article>

<section class="gr-card gr-progress-card">
<?php if(is_array($manualJobStatus)):?>
<div class="gr-manual-job" data-job-status-url="<?=cms_escape(CMS_BASE_PATH.'/admin/module.php?module=google_reports&job_status='.$manualJobStatus['job_id'])?>" data-job-status="<?=cms_escape($manualJobStatus['status'])?>">
<div class="seo-report-progress-head"><div><strong>گزارش‌گیری در پس‌زمینه</strong><small class="gr-job-message" role="status" aria-live="polite"><?=cms_escape($manualJobStatus['message'])?></small></div><b class="gr-job-percent"><?=$progressFa($manualJobStatus['progress'])?>٪</b></div>
<div class="seo-report-progress-track" role="progressbar" aria-label="پیشرفت گزارش‌گیری" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?=$manualJobStatus['progress']?>"><span class="gr-job-progress" style="width:<?=$manualJobStatus['progress']?>%"></span></div>
<p class="gr-progress-note">شناسه پیگیری: <b dir="ltr"><?=cms_escape($manualJobStatus['job_id'])?></b> · وضعیت به‌صورت خودکار به‌روز می‌شود.</p>
</div>
<?php endif;?>
<?php if(!is_array($manualJobStatus)):?>
<div class="seo-report-progress-head"><div><strong>آماده‌سازی گزارش‌های سایت</strong><small><?= $progressStarted ? 'وضعیت سفارش تحلیل گزارش' : 'هنوز فرایند تازه‌ای شروع نشده است.' ?></small></div><b><?=$progressFa($progressPercent)?>٪</b></div>
<div class="seo-report-progress-track"><span style="width:<?=$progressPercent?>%"></span></div>
<div class="seo-report-progress-steps">
<?php foreach($progressStages as $index=>$stage):$stageActive=$index===$progressDone&&($latestSnapshot||$error!=='')&&!$stage['done']&&empty($stage['error']);$stageClass=$stage['done']?'is-success':(!empty($stage['error'])?'is-error':($stageActive?'is-active':''));$stageText=$stage['done']?'آماده شد':(!empty($stage['error'])?'نیازمند بررسی':($stageActive?($index===2?$analysisProgressText:'در حال دریافت'):'در انتظار'));?><div class="seo-report-progress-step <?=$stageClass?>"><i><?=$stage['done']?'✓':(!empty($stage['error'])?'!':$index+1)?></i><span><?=cms_escape($stage['label'])?></span><b><?=$stageText?></b></div><?php endforeach;?>
</div>
<?php if(!$progressStarted):?><p class="gr-progress-note">برای شروع، گزارش را دریافت و برای تحلیل ارسال کنید. وضعیت گزارش‌های قبلی به‌عنوان اجرای جاری نمایش داده نمی‌شود.</p><?php elseif($progressDone===3&&!$progressHasErrors):?><div class="seo-report-progress-finish"><i>✓</i><strong>دریافت گزارش‌ها و تحلیل هوشمند تمام شد</strong></div><?php elseif($progressDone===3&&$progressHasErrors):?><div class="seo-report-progress-finish is-error"><i>!</i><strong>دریافت گزارش یا تحلیل با خطا مواجه شد</strong></div><?php elseif($latestSnapshot&&$progressDone===2):?><p class="gr-progress-note">گزارش‌های گوگل آماده‌اند؛ وضعیت مرحله سوم: <?=cms_escape($analysisProgressText)?>. پس از تحویل معتبر، سایت تحلیل را خودکار دریافت و ثبت می‌کند.</p><?php endif;?>
<?php endif;?>
</section>


</section>
<section class="gr-panel" id="gr-archive-panel" role="tabpanel" aria-labelledby="gr-tab-archive" <?= $activeTab==='archive' ? '' : 'hidden' ?>>
<?php if((($activeTab==='archive'&&$archiveReportSelected)||($activeTab==='reports'&&$showTransientReport))&&$latestSnapshot):?>
<div class="gr-archive-detail-head"><a class="gr-back-archive" href="<?=cms_escape(CMS_BASE_PATH.'/admin/module.php?module=google_reports&tab=archive')?>">← بازگشت به آرشیو گزارش‌ها</a><span>نمایش کامل گزارش انتخاب‌شده</span></div>
<?php if(!$latestSnapshot):?>
<section class="gr-card gr-snapshot"><p class="gr-empty">هنوز گزارشی دریافت نشده است. ابتدا اتصال هر دو منبع گوگل را کامل کنید.</p></section>
<?php else:?>
<section class="gr-report-period"><span>بازه گزارش</span><strong><?=cms_escape(google_reports_jalali_date_from_gregorian((string)($latestSnapshot['period']['start_date']??'')))?> تا <?=cms_escape(google_reports_jalali_date_from_gregorian((string)($latestSnapshot['period']['end_date']??'')))?></strong><small><?=cms_escape(cms_content_admin_tehran_datetime($latestSnapshot['created_at']??null))?></small></section>

<?php if(($reportData['ga4']['status']??'')==='ok'||($reportData['gsc']['status']??'')==='ok'):?>
<section class="gr-card gr-report-section">
<?php if(($reportData['ga4']['status']??'')==='ok'):?>
<div class="gr-report-section-title"><div><span class="gr-section-index">01</span><div><h2>گزارش گوگل آنالیتیکس</h2><p>رفتار کاربران و نحوه ورود بازدیدکنندگان به سایت</p></div></div></div>
<div class="seo-checker-metrics gr-report-metrics" id="ga4-summary">
<?php $metricLabels=['totalUsers'=>'کل کاربران','newUsers'=>'کاربران جدید','sessions'=>'تعداد ورود','bounceRate'=>'خروج سریع','screenPageViews'=>'بازدید صفحات'];foreach($ga4MetricCards as $metricKey=>$metricValue):?>
<article class="seo-metric-card is-info"><small><?=cms_escape($metricLabels[$metricKey]??$ga4Labels[$metricKey]??$metricKey)?></small><strong><?=$formatReportNumber($metricKey==='bounceRate'?(float)$metricValue*100:$metricValue,$metricKey==='bounceRate'?1:0)?><?= $metricKey==='bounceRate'?'٪':'' ?></strong></article>
<?php endforeach;?>
</div>
<div class="gr-report-data-grid gr-ga4-grid">
<div class="ga4-two-column-tables gr-paired-tables"><?=$renderGa4Table('channels','منابع ورودی بازدیدکنندگان',$sharedRowLimit)?><?=$renderGa4Table('sources','لینک‌های خارجی به سایت',$sharedRowLimit)?></div>
<div class="ga4-two-column-tables gr-paired-tables"><?=$renderGa4Table('browsers','مرورگرهای بازدیدکنندگان',$sharedRowLimit)?><?=$renderGa4Table('cities','شهرهای بازدیدکنندگان',$sharedRowLimit)?></div>
<section class="gr-data-block gr-os-block"><h4>سیستم‌عامل‌ها</h4>
<?php $osRows=$ga4Rows('operating_systems');usort($osRows,static fn(array $a,array $b):int=>(float)($b['totalUsers']??0)<=>(float)($a['totalUsers']??0));$osRows=array_slice($osRows,0,4);$osMax=max(array_merge([1],array_map(static fn(array $row):float=>(float)($row['totalUsers']??0),$osRows)));$osColors=['#22a06b','#e6b422','#ed8b32','#df5555'];?>
<?php if($osRows):?><div class="ga4-os-list"><?php foreach($osRows as $osIndex=>$osRow):$osUsers=(float)($osRow['totalUsers']??0);$osWidth=max(0,min(100,$osUsers/$osMax*100));$osName=(string)($osRow['operatingSystem']??'نامشخص');?><div class="ga4-os-item"><div class="ga4-os-heading"><strong><?=cms_escape($osNames[$osName]??$osName)?></strong><span><?=$formatReportNumber($osUsers)?> کاربر</span></div><div class="ga4-os-track"><span class="ga4-os-fill" style="width:<?=$osWidth?>%;background:<?=$osColors[$osIndex]?>"></span></div></div><?php endforeach;?></div><?php else:?><p class="gr-empty">داده‌ای وجود ندارد.</p><?php endif;?>
</section>
</div>
<?php else:?><p class="gr-error-inline"><?=cms_escape((string)($reportData['ga4']['message']??'گزارش آنالیتیکس در این نوبت دریافت نشده است.'))?></p><?php endif;?>

<?php if(($reportData['gsc']['status']??'')==='ok'):?>
<div class="seo-checker-metrics gr-report-metrics" id="gsc-summary">
<article class="seo-metric-card is-good"><span class="seo-metric-symbol">◉</span><small>نمایش در گوگل</small><strong id="gsc-impressions"><?=$formatReportNumber($gscSummary['impressions']??0)?></strong><em id="gsc-impressions-status">تعداد دیده‌شدن سایت در گوگل</em></article>
<article class="seo-metric-card is-info"><span class="seo-metric-symbol">↗</span><small>کلیک از گوگل</small><strong id="gsc-clicks"><?=$formatReportNumber($gscSummary['clicks']??0)?></strong><em id="gsc-clicks-status">تعداد کلیک کاربران از گوگل به سایت</em></article>
<article class="seo-metric-card <?=$gscCtrState?>" id="gsc-ctr-card"><span class="seo-metric-symbol">％</span><small>درصد کلیک</small><strong id="gsc-ctr"><?=$formatReportNumber($gscCtr,1)?>٪</strong><em id="gsc-ctr-status">نمایش‌هایی که به کلیک منجر شدند</em></article>
<article class="seo-metric-card <?=$gscPositionState?>" id="gsc-position-card"><span class="seo-metric-symbol">⌖</span><small>رتبه سایت در گوگل</small><strong id="gsc-position"><?=$formatReportNumber($gscPosition,1)?></strong><em id="gsc-position-status">عدد کمتر یعنی رتبه بهتر در گوگل</em></article>
</div>
<div class="gr-report-data-grid gr-gsc-grid seo-checker-data-grid">
<?=$renderGscTable($gscReport['pages']['rows']??[],'صفحات برتر گوگل',true)?>
<?=$renderGscTable($gscReport['queries']['rows']??[],'عبارت‌های جست‌وجوشده')?>
</div>
<?php else:?><p class="gr-error-inline"><?=cms_escape((string)($reportData['gsc']['message']??'گزارش سرچ کنسول در این نوبت دریافت نشده است.'))?></p><?php endif;?>
</section>
<?php endif;?>

<?php if($latestAnalysis):?>
<section class="gr-card gr-analysis-section" id="gr-ai-analysis">
<div class="gr-report-section-title"><div><span class="gr-section-index">03</span><div><h2>تحلیل و راهکار</h2><p>جمع‌بندی داده‌های آنالیتیکس و سرچ کنسول</p></div></div></div>
<div class="seo-ai-panel"><div class="seo-ai-result"><?=nl2br(cms_escape((string)($latestAnalysis['analysis']['overview']??'')))?></div></div>
<?php $analysisArtifacts=is_array($latestAnalysis['artifacts']??null)?$latestAnalysis['artifacts']:[];if($analysisArtifacts):?>
<div class="gr-chart-artifacts"><h3>نمودارهای تولیدشده برای این گزارش</h3><div class="gr-chart-artifact-grid">
<?php foreach($analysisArtifacts as $artifact):if(!is_array($artifact)||!is_string($artifact['name']??null))continue;$artifactUrl=CMS_BASE_PATH.'/admin/order-artifact.php?module=google_reports&order_id='.rawurlencode((string)($latestAnalysis['internal_order_id']??$latestRequest['internal_order_id']??'')).'&name='.rawurlencode($artifact['name']);?>
<figure class="gr-chart-artifact"><img src="<?=cms_escape($artifactUrl)?>" alt="<?=cms_escape((string)($artifact['name']??'نمودار گزارش'))?>" loading="lazy"><figcaption><?=cms_escape((string)$artifact['name'])?></figcaption></figure>
<?php endforeach;?>
</div></div>
<?php endif;?>
<?php $analysisFindings=is_array($latestAnalysis['analysis']['findings']??null)?$latestAnalysis['analysis']['findings']:[];if($analysisFindings):?><div class="gr-analysis-findings"><h3>نقاط قوت و فرصت‌ها</h3><div class="gr-findings-grid"><?php foreach(array_slice($analysisFindings,0,8) as $finding):if(!is_array($finding))continue;?><article><strong><?=cms_escape((string)($finding['title']??'یافته'))?></strong><p><?=cms_escape((string)($finding['interpretation']??''))?></p></article><?php endforeach;?></div></div><?php endif;?>
<?php $analysisActions=is_array($latestAnalysis['actions']??null)?$latestAnalysis['actions']:(is_array($latestAnalysis['analysis']['actions']??null)?$latestAnalysis['analysis']['actions']:[]);if($analysisActions):?><div class="seo-action-plan"><div class="seo-action-title"><span>✓</span><div><h5>پیشنهادهای اجرایی</h5><small>اقدام‌های اولویت‌دار برای بهبود عملکرد سایت</small></div></div><ul><?php foreach(array_slice($analysisActions,0,4) as $actionIndex=>$action):if(!is_array($action))continue;?><li><span class="seo-action-icon"><?=$progressFa($actionIndex+1)?></span><span class="seo-action-copy"><strong><?=cms_escape((string)($action['title']??'اقدام پیشنهادی'))?></strong><small><?=cms_escape((string)($action['reason']??''))?></small></span></li><?php endforeach;?></ul></div><?php endif;?>
</section>
<?php endif;?>

<?php if(!empty($latestSnapshot['collection_warnings'])):?><p class="gr-warning"><?=cms_escape(implode(' | ',array_map('strval',$latestSnapshot['collection_warnings'])))?></p><?php endif;?>
<?php endif;?>

<?php elseif($archiveReportSelected):?>
<article class="gr-card"><p class="gr-empty">این گزارش در آرشیو پنج‌گانه موجود نیست یا قبلاً حذف شده است.</p><a class="gr-back-archive" href="<?=cms_escape(CMS_BASE_PATH.'/admin/module.php?module=google_reports&tab=archive')?>">بازگشت به آرشیو</a></article>
<?php else:?>
<article class="gr-card gr-archive-list-card">
<div class="gr-card-title"><div><span class="gr-step">01</span><h2>پنج گزارش آخر</h2></div><span class="gr-count"><?=count($snapshotArchive)?> گزارش</span></div>
<?php if(!$snapshotArchive):?><p class="gr-empty">هنوز گزارشی دریافت نشده است. از تب «گزارش‌گیری» اولین گزارش را بسازید.</p>
<?php else:foreach($snapshotArchive as $archiveItem):$archivePeriod=is_array($archiveItem['period']??null)?$archiveItem['period']:[];$archiveSite=(string)($archiveItem['site']['url']??$archiveItem['site']['gsc_property']??'گزارش گوگل');$archiveId=(string)($archiveItem['snapshot_id']??'');$archiveData=is_array($archiveItem['data']??null)?$archiveItem['data']:[];$archiveWarnings=is_array($archiveItem['collection_warnings']??null)?count($archiveItem['collection_warnings']):0;?>
<a class="gr-archive-item" href="<?=cms_escape(CMS_BASE_PATH.'/admin/module.php?module=google_reports&tab=archive&report='.$archiveId)?>">
<span class="gr-archive-icon">↗</span>
<span class="gr-archive-copy"><strong><?=cms_escape($archiveSite)?></strong><small><?=cms_escape(google_reports_jalali_date_from_gregorian((string)($archivePeriod['start_date']??'')))?> تا <?=cms_escape(google_reports_jalali_date_from_gregorian((string)($archivePeriod['end_date']??'')))?> · <?=cms_escape(cms_content_admin_tehran_datetime($archiveItem['created_at']??null))?></small></span>
<span class="gr-archive-meta"><span><?=!empty($archiveData['ga4']['status'])&&$archiveData['ga4']['status']==='ok'?'GA4 ✓':'GA4 —'?></span><span><?=!empty($archiveData['gsc']['status'])&&$archiveData['gsc']['status']==='ok'?'GSC ✓':'GSC —'?></span><?php if($archiveWarnings):?><em><?=$progressFa($archiveWarnings)?> هشدار</em><?php endif;?></span>
<span class="gr-archive-open">مشاهده گزارش</span>
</a>
<?php endforeach;endif;?>
</article>
<?php endif;?>
</section>

</main></body></html>
