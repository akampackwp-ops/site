<?php
declare(strict_types=1);

require_once __DIR__.'/lib.php';
require_once dirname(__DIR__, 2) . '/cloudflare/services/google/proxy.php';

function google_reports_cloudflare_proxy_enabled(): bool {
    try {
        $settings = cms_cloudflare_settings_read();
        return trim((string)($settings['worker_url'] ?? '')) !== '' && trim((string)($settings['telegram_gateway_key'] ?? '')) !== '';
    } catch (Throwable $error) { return false; }
}

/**
 * Keep TLS verification enabled and use the CA bundle configured by the host
 * when PHP exposes one. Never disable peer or hostname verification.
 */
function google_reports_curl_tls_options(): array {
    $options = [CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2];
    $candidates = [
        (string)ini_get('curl.cainfo'),
        (string)ini_get('openssl.cafile'),
        (string)getenv('CURL_CA_BUNDLE'),
        (string)getenv('SSL_CERT_FILE'),
    ];
    foreach ($candidates as $candidate) {
        $candidate = trim($candidate);
        if ($candidate === '' || str_contains($candidate, "\0")) continue;
        $resolved = realpath($candidate);
        if ($resolved !== false && is_file($resolved) && is_readable($resolved)) {
            $options[CURLOPT_CAINFO] = $resolved;
            break;
        }
    }
    $capath = trim((string)ini_get('openssl.capath'));
    if ($capath !== '' && is_dir($capath) && is_readable($capath)) $options[CURLOPT_CAPATH] = $capath;
    return $options;
}

function google_reports_curl_tls_diagnostic(): string {
    $version = function_exists('curl_version') ? curl_version() : [];
    $sslBackend = is_array($version) ? (string)($version['ssl_version'] ?? 'unknown') : 'unknown';
    $caFile = (string)ini_get('curl.cainfo');
    if ($caFile === '') $caFile = (string)ini_get('openssl.cafile');
    return 'TLS backend: '.$sslBackend.'; configured CA file: '.($caFile !== '' ? $caFile : 'PHP/libcurl default');
}

function google_reports_google_error_detail(mixed $data,string $contentType,int $status): string {
    $error=is_array($data)?($data['error']??null):null;
    $message='';
    $reason='';
    $errorStatus='';
    if(is_array($error)){
        $message=trim((string)($error['message']??''));
        $errorStatus=trim((string)($error['status']??''));
        foreach(($error['errors']??[]) as $item){
            if(!is_array($item))continue;
            $candidate=trim((string)($item['reason']??''));
            if($candidate!==''){$reason=$candidate;break;}
        }
        if($reason===''){
            foreach(($error['details']??[]) as $item){
                if(!is_array($item))continue;
                $candidate=trim((string)($item['reason']??$item['metadata']['reason']??''));
                if($candidate!==''){$reason=$candidate;break;}
            }
        }
    }elseif(is_string($error)){
        $message=trim($error);
    }
    if($reason==='')$reason=$errorStatus;
    $type=strtolower(trim(explode(';',$contentType)[0]));
    if($message!==''){
        $detail='Google: '.$message;
        if($reason!=='')$detail.=' (reason: '.$reason.')';
        return $detail.' [HTTP '.$status.']';
    }
    if($reason!=='')return 'کد علت گوگل: '.$reason.' [HTTP '.$status.']';
    if($status===403&&str_contains($type,'text/html')){
        return 'گوگل به‌جای پاسخ API صفحه HTML مسدودسازی برگرداند (HTTP 403). این پاسخ معمولاً به محدودیت مسیر خروجی شبکه، IP یا پراکسی مربوط است؛ VPN مرورگر لزوماً اتصال cURL در Apache را تغییر نمی‌دهد.';
    }
    if($type!==''&&$type!=='application/json'&&$type!=='application/problem+json'){
        return 'گوگل به‌جای JSON پاسخ دیگری برگرداند (Content-Type: '.$type.'؛ HTTP '.$status.').';
    }
    return 'پاسخ نامعتبر از گوگل (HTTP '.$status.').';
}

function google_reports_http(string $url,string $method='GET',?array $body=null,string $access=''): array {
    $parts=parse_url($url);
    $allowed=['www.googleapis.com','analyticsadmin.googleapis.com','analyticsdata.googleapis.com','searchconsole.googleapis.com'];
    $host=strtolower((string)($parts['host']??''));
    if(!is_array($parts)||($parts['scheme']??'')!=='https'||(int)($parts['port']??443)!==443||isset($parts['user'])||isset($parts['pass'])||!in_array($host,$allowed,true))throw new RuntimeException('نشانی درخواست Google معتبر نیست.');
    if (!google_reports_cloudflare_proxy_enabled()) throw new RuntimeException('برای دریافت گزارش بدون وابستگی به اتصال مستقیم گوگل، ابتدا آدرس Worker و کلید مشترک Gateway را در تنظیمات اتصالات ذخیره کنید.');
    return cms_google_proxy_request($url, $method, $body, $access);
    $raw='';$max=8*1024*1024;
    $headers=['Accept: application/json'];if($access!=='')$headers[]='Authorization: Bearer '.$access;
    $options=[CURLOPT_RETURNTRANSFER=>false,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>45,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_MAXFILESIZE=>$max,CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$raw,$max){if(strlen($raw)+strlen($chunk)>$max)return 0;$raw.=$chunk;return strlen($chunk);}];
    if($body!==null){$options[CURLOPT_POSTFIELDS]=json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);$headers[]='Content-Type: application/json';$options[CURLOPT_HTTPHEADER]=$headers;}
    $options = array_replace($options, google_reports_curl_tls_options());
    $ch=curl_init($url);if($ch===false)throw new RuntimeException('ساخت درخواست ارتباط با گوگل ناموفق بود.');
    curl_setopt_array($ch,$options);$ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$contentType=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);$curlError=curl_error($ch);$curlNo=(int)curl_errno($ch);curl_close($ch);
    $data=$ok===true?json_decode($raw,true):null;
    if($ok!==true||$status<200||$status>=300||!is_array($data)){
        $message=is_array($data)?(string)($data['error']['message']??$data['error_description']??''):'';
        if ($curlNo === 60) {
            error_log('[Google Reports TLS] '.$curlError.'; '.google_reports_curl_tls_diagnostic());
            $detail = 'نشانی امن سرویس گوگل قابل تأیید نیست. گواهی CA هاست یا تنظیمات CA Bundle را بررسی کنید.';
        } else {
            $detail=$curlError!==''?'خطای cURL شماره '.$curlNo.': '.$curlError:($message!==''?'Google: '.$message.' [HTTP '.$status.']':google_reports_google_error_detail($data,$contentType,$status));
        }
        throw new RuntimeException('ارتباط با سرویس گوگل ناموفق بود. '.$detail);
    }
    return $data;
}
function google_reports_token_request(array $fields): array {
    $c=google_reports_config();$client=(string)($c['oauth_client_id']??'');$secret=(string)($c['oauth_client_secret']??'');
    if($client===''||$secret==='')throw new RuntimeException('تنظیمات OAuth گوگل کامل نیست.');
    $url='https://oauth2.googleapis.com/token';
    if (!google_reports_cloudflare_proxy_enabled()) throw new RuntimeException('برای اتصال OAuth گوگل، ابتدا آدرس Worker و کلید مشترک Gateway را در تنظیمات اتصالات ذخیره کنید.');
    return cms_google_proxy_request($url, 'POST', null, '', $fields + ['client_id'=>$client,'client_secret'=>$secret]);
    $raw='';$max=1048576;
    $ch=curl_init($url);if($ch===false)throw new RuntimeException('ساخت درخواست دریافت مجوز گوگل ناموفق بود.');
    $tokenOptions=[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($fields+['client_id'=>$client,'client_secret'=>$secret]),CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>35,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],CURLOPT_MAXFILESIZE=>$max,CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$raw,$max){if(strlen($raw)+strlen($chunk)>$max)return 0;$raw.=$chunk;return strlen($chunk);}];
    $tokenOptions = array_replace($tokenOptions, google_reports_curl_tls_options());
    curl_setopt_array($ch,$tokenOptions);
    $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$curlError=curl_error($ch);$curlNo=(int)curl_errno($ch);curl_close($ch);$data=$ok===true?json_decode($raw,true):null;
    if($ok!==true||$status!==200||!is_array($data)||empty($data['access_token'])){
        $googleError=is_array($data)?(string)($data['error_description']??$data['error']??''):'';
        if ($curlNo === 60) {
            error_log('[Google Reports OAuth TLS] '.$curlError.'; '.google_reports_curl_tls_diagnostic());
            $detail = 'نشانی امن سرویس گوگل قابل تأیید نیست. گواهی CA هاست یا تنظیمات CA Bundle را بررسی کنید.';
        } else {
            $detail=$curlError!==''?'خطای ارتباط با گوگل (cURL '.$curlNo.'): '.$curlError:($googleError!==''?'Google OAuth: '.$googleError:'پاسخ نامعتبر از گوگل (HTTP '.$status.').');
        }
        throw new RuntimeException('دریافت یا تمدید مجوز گوگل ناموفق بود. '.$detail);
    }
    return $data;
}
function google_reports_store_tokens_unlocked(array $tokens): void {
    $path=google_reports_config_path();$raw=google_reports_json_read($path,['schema'=>1]);
    if(isset($tokens['access_token'])&&is_string($tokens['access_token']))$raw['access_token']=google_reports_encrypt($tokens['access_token']);
    if(isset($tokens['refresh_token'])&&is_string($tokens['refresh_token'])&&$tokens['refresh_token']!=='')$raw['refresh_token']=google_reports_encrypt($tokens['refresh_token']);
    $expires=filter_var($tokens['expires_in']??3600,FILTER_VALIDATE_INT);$raw['token_expires_at']=(string)(time()+max(60,min(is_int($expires)?$expires:3600,86400)));
    $raw['google_connected_at']=(string)($raw['google_connected_at']??gmdate(DATE_ATOM));
    google_reports_json_write($path,$raw);
}
function google_reports_store_tokens(array $tokens): void {
    $lock=google_reports_open_private_lock(google_reports_root().'/config.lock');
    if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('قفل تنظیمات Google Reports در دسترس نیست.');}
    try{google_reports_store_tokens_unlocked($tokens);}
    finally{flock($lock,LOCK_UN);fclose($lock);}
}
function google_reports_access_token(): string {
    $config=google_reports_config();
    $access=google_reports_decrypt(is_array($config['access_token']??null)?$config['access_token']:[]);
    $refresh=google_reports_decrypt(is_array($config['refresh_token']??null)?$config['refresh_token']:[]);
    $expires=(int)($config['token_expires_at']??0);
    if($refresh!==''&&($access===''||$expires<time()+90)) {
        $lockPath=google_reports_root().'/token-refresh.lock';
        $lock=google_reports_open_private_lock($lockPath);
        if(!flock($lock,LOCK_EX)) { fclose($lock); throw new RuntimeException('قفل تمدید مجوز گوگل در دسترس نیست.'); }
        try {
            // Another request may have refreshed the token while this request waited.
            $config=google_reports_config();
            $access=google_reports_decrypt(is_array($config['access_token']??null)?$config['access_token']:[]);
            $refresh=google_reports_decrypt(is_array($config['refresh_token']??null)?$config['refresh_token']:[]);
            $expires=(int)($config['token_expires_at']??0);
            if($refresh!==''&&($access===''||$expires<time()+90)) {
                $token=google_reports_token_request(['refresh_token'=>$refresh,'grant_type'=>'refresh_token']);
                google_reports_store_tokens($token);
                $config=google_reports_config();
                $access=google_reports_decrypt(is_array($config['access_token']??null)?$config['access_token']:[]);
                $refresh=google_reports_decrypt(is_array($config['refresh_token']??null)?$config['refresh_token']:[]);
                $expires=(int)($config['token_expires_at']??0);
            }
        } finally {
            flock($lock,LOCK_UN);
            fclose($lock);
        }
    }
    if($access===''||($expires<time()+90&&$refresh===''))throw new RuntimeException('مجوز گوگل منقضی شده است؛ حساب را دوباره متصل کنید.');
    return $access;
}
function google_reports_oauth_transaction_path(string $state): string {
    if(preg_match('/\\A[a-f0-9]{64}\\z/D',$state)!==1)throw new RuntimeException('اعتبارسنجی امنیتی اتصال گوگل ناموفق بود.');
    $directory=google_reports_root().'/oauth';
    if(is_link($directory)||!is_dir($directory)||!is_readable($directory)||!is_writable($directory))throw new RuntimeException('فضای امن اتصال گوگل در دسترس نیست.');
    return $directory.'/'.hash('sha256',$state).'.json';
}
function google_reports_oauth_transaction_store(string $state,string $verifier): void {
    if(strlen($verifier)<43)throw new RuntimeException('اطلاعات شروع اتصال گوگل معتبر نیست.');
    $path=google_reports_oauth_transaction_path($state);
    google_reports_json_write($path,['state'=>$state,'verifier'=>$verifier,'created_at'=>time()]);
}
function google_reports_oauth_transaction_consume(string $state): string {
    if(preg_match('/\\A[a-f0-9]{64}\\z/D',$state)!==1)throw new RuntimeException('اعتبارسنجی امنیتی اتصال گوگل ناموفق بود.');
    $transaction=null;
    $path=google_reports_oauth_transaction_path($state);
    $claim=$path.'.claim.'.bin2hex(random_bytes(8));
    if(@rename($path,$claim)){
        try{$transaction=google_reports_json_read($claim);}
        finally{@unlink($claim);}
    }
    // Session fallback keeps the same proven browser-bound flow as the existing
    // GSC connector, while the private transaction file remains the primary store.
    if(!is_array($transaction)){
        $sessionState=$_SESSION['google_reports_oauth_state']??null;
        $sessionVerifier=$_SESSION['google_reports_oauth_verifier']??null;
        $sessionCreated=(int)($_SESSION['google_reports_oauth_created_at']??0);
        unset($_SESSION['google_reports_oauth_state'],$_SESSION['google_reports_oauth_verifier'],$_SESSION['google_reports_oauth_created_at']);
        if(is_string($sessionState)&&hash_equals($sessionState,$state)&&$sessionCreated>=time()-600&&$sessionCreated<=time()+60&&is_string($sessionVerifier)&&strlen($sessionVerifier)>=43){
            return $sessionVerifier;
        }
        throw new RuntimeException('تراکنش اتصال گوگل پیدا نشد یا منقضی شده است؛ اتصال را از همین صفحه دوباره شروع کنید.');
    }
    $expected=$transaction['state']??'';
    $verifier=$transaction['verifier']??'';
    $createdAt=(int)($transaction['created_at']??0);
    if(!is_string($expected)||!hash_equals($expected,$state)||$createdAt<time()-600||$createdAt>time()+60||!is_string($verifier)||strlen($verifier)<43) {
        throw new RuntimeException('اطلاعات تراکنش اتصال گوگل معتبر نیست؛ اتصال را دوباره شروع کنید.');
    }
    unset($_SESSION['google_reports_oauth_state'],$_SESSION['google_reports_oauth_verifier'],$_SESSION['google_reports_oauth_created_at']);
    return $verifier;
}
function google_reports_oauth_callback(string $code,string $state): void {
    if($code===''||strlen($code)>4096)throw new RuntimeException('کد تأیید گوگل معتبر نیست.');
    $lock=google_reports_open_private_lock(google_reports_root().'/token-refresh.lock');
    if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('قفل اتصال گوگل در دسترس نیست.');}
    try {
        $verifier=google_reports_oauth_transaction_consume($state);
        if(!is_string($verifier)||strlen($verifier)<43)throw new RuntimeException('کد تأیید گوگل معتبر نیست.');
        $c=google_reports_config();$redirect=(string)($c['redirect_uri']??'');
        $token=google_reports_token_request(['code'=>$code,'code_verifier'=>$verifier,'redirect_uri'=>$redirect,'grant_type'=>'authorization_code']);
        google_reports_store_tokens($token);
        $stored=google_reports_json_read(google_reports_config_path(),['schema'=>1]);
        if(empty($stored['refresh_token']['value']))throw new RuntimeException('گوگل مجوز ماندگار صادر نکرد؛ دسترسی برنامه را از حساب گوگل لغو و دوباره با اجازه کامل متصل کنید.');
    } finally {flock($lock,LOCK_UN);fclose($lock);}
    try { google_reports_configure_sources(); }
    catch(Throwable $e) {
        error_log('Google Reports source configuration failed: '.get_class($e));
        throw new RuntimeException('حساب گوگل متصل شد، اما دسترسی هم‌زمان به Analytics و Search Console کامل نیست: '.$e->getMessage(),0,$e);
    }
}
function google_reports_disconnect(): void {
    $lock=google_reports_open_private_lock(google_reports_root().'/token-refresh.lock');
    if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('قفل قطع اتصال گوگل در دسترس نیست.');}
    try {
        google_reports_config_update(static function(array $config):array{
            foreach(['access_token','refresh_token','token_expires_at','google_connected_at','selected_ga4_property','selected_gsc_site','property_discovery_error','ga4_properties','gsc_sites','properties_checked_at','ga4_properties_checked_at','gsc_sites_checked_at','ga4_discovery_status','gsc_discovery_status','ga4_properties_error','gsc_sites_error'] as $key)unset($config[$key]);
            return $config;
        });
        unset($_SESSION['google_reports_oauth_state'],$_SESSION['google_reports_oauth_verifier'],$_SESSION['google_reports_oauth_created_at']);
    } finally {flock($lock,LOCK_UN);fclose($lock);}
}
function google_reports_discover_ga4_properties(?string $accessToken=null): array {
    $accessToken=$accessToken??google_reports_access_token();
    $properties=[];
    $pageToken='';
    $pages=0;
    do {
        $url='https://analyticsadmin.googleapis.com/v1beta/accountSummaries?pageSize=200';
        if($pageToken!=='')$url.='&pageToken='.rawurlencode($pageToken);
        $analytics=google_reports_http($url,'GET',null,$accessToken);
        foreach(($analytics['accountSummaries']??[]) as $account) {
            if(!is_array($account))continue;
            $accountName=(string)($account['displayName']??'');
            foreach(($account['propertySummaries']??[]) as $property) {
                if(!is_array($property))continue;
                $name=(string)($property['property']??'');
                if(preg_match('/\\Aproperties\\/([0-9]{5,20})\\z/D',$name,$matches)!==1)continue;
                $properties[]=['id'=>$matches[1],'display_name'=>(string)($property['displayName']??$matches[1]),'account'=>$accountName];
            }
        }
        $pageToken=(string)($analytics['nextPageToken']??'');
        $pages++;
    } while($pageToken!==''&&$pages<10&&count($properties)<2000);
    $unique=[];
    foreach($properties as $property)$unique[$property['id']]=$property;
    return array_values($unique);
}

function google_reports_gsc_permission_allows_read(mixed $permission): bool {
    return is_string($permission)&&in_array($permission,['siteOwner','siteFullUser'],true);
}

function google_reports_configure_sources(): void {
    $access=google_reports_access_token();
    $path=google_reports_config_path();
    $initial=google_reports_json_read($path,['schema'=>1]);
    $lookupSiteUrl=trim((string)($initial['site_url']??''));
    $lookupPropertyType=(string)($initial['gsc_property_type']??'url-prefix');
    $lookupClientId=(string)($initial['oauth_client_id']??'');
    $lookupConnectedAt=(string)($initial['google_connected_at']??'');

    // Keep discovery results separate from the config snapshot. Selection is
    // reconciled against the latest config only after the network requests finish.
    $ga4Properties=null;
    $ga4Error=null;
    try {
        $ga4Properties=google_reports_discover_ga4_properties($access);
    } catch(Throwable $error) {
        $ga4Error=$error->getMessage();
    }

    $gscSelected=null;
    $gscError=null;
    try {
        $sitesResponse=google_reports_http('https://www.googleapis.com/webmasters/v3/sites','GET',null,$access);
        if($lookupSiteUrl==='')throw new RuntimeException('ابتدا آدرس سایت را در تنظیمات اتصال وارد و ذخیره کنید.');
        if($lookupPropertyType==='domain') {
            $host=strtolower(trim(preg_replace('~^https?://~i','',$lookupSiteUrl)??$lookupSiteUrl,'/'));
            $target='sc-domain:'.preg_replace('/^www\\./i','',$host);
        } else {
            $target=$lookupSiteUrl;
        }
        foreach(($sitesResponse['siteEntry']??[]) as $entry) {
            if(!is_array($entry)||!google_reports_gsc_permission_allows_read($entry['permissionLevel']??null))continue;
            $candidate=$entry['siteUrl']??null;
            if(is_string($candidate)&&$candidate===$target){$gscSelected=$candidate;break;}
        }
        if($gscSelected===null)throw new RuntimeException('حساب گوگل به آدرس واردشده در Search Console دسترسی گزارش‌گیری ندارد. سطح دسترسی باید مالک یا کاربر کامل باشد و آدرس دقیقاً مطابق Property کنسول وارد شود.');
    } catch(Throwable $error) {
        $gscError=$error->getMessage();
    }

    google_reports_config_update(static function(array $latest)use($ga4Properties,$ga4Error,$gscSelected,$gscError,$lookupSiteUrl,$lookupPropertyType,$lookupClientId,$lookupConnectedAt):array{
        $sameGoogleConnection=(string)($latest['oauth_client_id']??'')===$lookupClientId
            &&(string)($latest['google_connected_at']??'')===$lookupConnectedAt;
        if($sameGoogleConnection&&is_array($ga4Properties)){
            $latest['ga4_properties']=$ga4Properties;
            $latest['ga4_discovery_status']=$ga4Properties?'ok':'error';
            $latest['ga4_properties_checked_at']=gmdate(DATE_ATOM);
            $latest['properties_checked_at']=$latest['ga4_properties_checked_at'];
            if(!$ga4Properties){
                unset($latest['selected_ga4_property']);
                $latest['ga4_properties_error']='این حساب گوگل هیچ Property قابل دسترسی در Google Analytics 4 ندارد.';
            }else{
                $selected=(string)($latest['selected_ga4_property']??'');
                $selectionStillValid=false;
                foreach($ga4Properties as $item){
                    if(is_array($item)&&(string)($item['id']??'')===$selected){$selectionStillValid=true;break;}
                }
                if(!$selectionStillValid){
                    if(count($ga4Properties)===1)$latest['selected_ga4_property']=(string)$ga4Properties[0]['id'];
                    else unset($latest['selected_ga4_property']);
                }
                unset($latest['ga4_properties_error'],$latest['property_discovery_error']);
            }
        }elseif($sameGoogleConnection&&is_string($ga4Error)){
            $latest['ga4_discovery_status']='error';
            $latest['ga4_properties_error']=$ga4Error;
        }

        // Do not apply a Search Console result for credentials/site settings
        // that changed while the external discovery request was in flight.
        $sameGscConfiguration=$sameGoogleConnection
            &&trim((string)($latest['site_url']??''))===$lookupSiteUrl
            &&(string)($latest['gsc_property_type']??'url-prefix')===$lookupPropertyType;
        if($sameGscConfiguration){
            if(is_string($gscSelected)){
                $latest['selected_gsc_site']=$gscSelected;
                $latest['gsc_discovery_status']='ok';
                $latest['gsc_sites_checked_at']=gmdate(DATE_ATOM);
                unset($latest['gsc_sites_error']);
            }elseif(is_string($gscError)){
                $latest['gsc_discovery_status']='error';
                $latest['gsc_sites_error']=$gscError;
                if($lookupSiteUrl==='')unset($latest['selected_gsc_site']);
            }
        }
        return $latest;
    });
}
function google_reports_run_ga4(string $propertyId,string $start,string $end,string $access,string $site=''): array {
    if(!preg_match('/\A[0-9]{5,20}\z/D',$propertyId))throw new InvalidArgumentException('شناسه GA4 معتبر نیست.');
    $base='https://analyticsdata.googleapis.com/v1beta/properties/'.$propertyId.':runReport';
    $reports=[
        'summary'=>['dateRanges'=>[['startDate'=>$start,'endDate'=>$end]],'metrics'=>array_map(static fn($v)=>['name'=>$v],['totalUsers','activeUsers','newUsers','sessions','engagedSessions','engagementRate','bounceRate','screenPageViews','eventCount','keyEvents']),'limit'=>1],
        'summary_extra'=>['dateRanges'=>[['startDate'=>$start,'endDate'=>$end]],'metrics'=>array_map(static fn($v)=>['name'=>$v],['averageSessionDuration','totalRevenue']),'limit'=>1],
        'daily'=>['dateRanges'=>[['startDate'=>$start,'endDate'=>$end]],'dimensions'=>[['name'=>'date']],'metrics'=>array_map(static fn($v)=>['name'=>$v],['totalUsers','sessions','screenPageViews','engagedSessions','eventCount']),'orderBys'=>[['dimension'=>['dimensionName'=>'date']]],'limit'=>90],
        'landing_pages'=>['dateRanges'=>[['startDate'=>$start,'endDate'=>$end]],'dimensions'=>[['name'=>'landingPagePlusQueryString'],['name'=>'pageTitle']],'metrics'=>array_map(static fn($v)=>['name'=>$v],['sessions','totalUsers','engagedSessions','bounceRate','keyEvents','totalRevenue']),'orderBys'=>[['metric'=>['metricName'=>'sessions'],'desc'=>true]],'limit'=>1000],
        'channels'=>['dateRanges'=>[['startDate'=>$start,'endDate'=>$end]],'dimensions'=>[['name'=>'sessionDefaultChannelGroup']],'metrics'=>array_map(static fn($v)=>['name'=>$v],['sessions','totalUsers','keyEvents','totalRevenue']),'orderBys'=>[['metric'=>['metricName'=>'sessions'],'desc'=>true]],'limit'=>30],
        'sources'=>['dateRanges'=>[['startDate'=>$start,'endDate'=>$end]],'dimensions'=>[['name'=>'sessionSourceMedium']],'metrics'=>array_map(static fn($v)=>['name'=>$v],['sessions','totalUsers','keyEvents','totalRevenue']),'orderBys'=>[['metric'=>['metricName'=>'sessions'],'desc'=>true]],'limit'=>30],
        'cities'=>['dateRanges'=>[['startDate'=>$start,'endDate'=>$end]],'dimensions'=>[['name'=>'city']],'metrics'=>array_map(static fn($v)=>['name'=>$v],['totalUsers','sessions','engagedSessions']),'orderBys'=>[['metric'=>['metricName'=>'sessions'],'desc'=>true]],'limit'=>1000],
        'browsers'=>['dateRanges'=>[['startDate'=>$start,'endDate'=>$end]],'dimensions'=>[['name'=>'browser']],'metrics'=>array_map(static fn($v)=>['name'=>$v],['totalUsers','sessions']),'orderBys'=>[['metric'=>['metricName'=>'sessions'],'desc'=>true]],'limit'=>20],
        'operating_systems'=>['dateRanges'=>[['startDate'=>$start,'endDate'=>$end]],'dimensions'=>[['name'=>'operatingSystem']],'metrics'=>array_map(static fn($v)=>['name'=>$v],['totalUsers','sessions']),'orderBys'=>[['metric'=>['metricName'=>'sessions'],'desc'=>true]],'limit'=>20],
        'events'=>['dateRanges'=>[['startDate'=>$start,'endDate'=>$end]],'dimensions'=>[['name'=>'eventName']],'metrics'=>array_map(static fn($v)=>['name'=>$v],['eventCount','totalUsers','keyEvents','totalRevenue']),'orderBys'=>[['metric'=>['metricName'=>'eventCount'],'desc'=>true]],'limit'=>50],
    ];
    $limits=['summary'=>1,'summary_extra'=>1,'daily'=>90,'landing_pages'=>5000,'channels'=>30,'sources'=>30,'cities'=>5000,'browsers'=>20,'operating_systems'=>20,'events'=>50];
    $requests=[];
    foreach($reports as $name=>$body)$requests[$name]=['url'=>$base,'method'=>'POST','body'=>$body];
    $responses=google_reports_http_multi($requests,$access,5);
    $out=[];$successful=0;
    foreach($reports as $name=>$body) {
        $response=$responses[$name]??['_error'=>'پاسخی از Google Analytics دریافت نشد.'];
        if(!empty($response['_error'])) {
            $out[$name]=['rows'=>[],'_error'=>mb_substr((string)$response['_error'],0,500),'_meta'=>['row_limit'=>$limits[$name],'returned_rows'=>0,'reported_rows'=>0,'truncated'=>false]];
            continue;
        }
        $rows=is_array($response['rows']??null)?$response['rows']:[];
        $reported=(int)($response['rowCount']??count($rows));
        if(in_array($name,['landing_pages','cities'],true)&&$reported>count($rows)) {
            $pageSize=1000;
            while(count($rows)<min($reported,$limits[$name])) {
                $pageBody=$body;
                $pageBody['offset']=(string)count($rows);
                $pageBody['limit']=$pageSize;
                try {
                    $pageResponse=google_reports_http($base,'POST',$pageBody,$access);
                } catch(Throwable $pageError) {
                    error_log('Google Reports GA4 pagination failed for '.$name.': '.get_class($pageError));
                    break;
                }
                $pageRows=is_array($pageResponse['rows']??null)?$pageResponse['rows']:[];
                if(!$pageRows)break;
                $rows=array_merge($rows,$pageRows);
                $reported=max($reported,(int)($pageResponse['rowCount']??$reported));
            }
        }
        $out[$name]=$response;
        $out[$name]['rows']=$rows;
        $out[$name]['_meta']=['row_limit'=>$limits[$name],'returned_rows'=>count($rows),'reported_rows'=>$reported,'truncated'=>$reported>count($rows)];
        $successful++;
    }
    if($successful===0)throw new RuntimeException('هیچ‌یک از گزارش‌های GA4 دریافت نشد.');
    $landingRows=is_array($out['landing_pages']['rows']??null)?$out['landing_pages']['rows']:[];
    if($site!==''&&$landingRows) {
        $baseUrl=str_starts_with($site,'sc-domain:')?'https://'.substr($site,10):$site;
        $pageUrls=[];
        foreach(array_slice($landingRows,0,20) as $row) {
            $path=(string)($row['dimensionValues'][0]['value']??'');
            if($path==='')continue;
            $pageUrls[]=(preg_match('#\\Ahttps?://#i',$path)===1)?$path:rtrim($baseUrl,'/').'/'.ltrim($path,'/');
        }
        $headings=[];
        try{google_reports_fetch_page_titles($pageUrls,$site,$headings,20);}catch(Throwable $headingError){$headings=[];error_log('Google Reports GA4 heading enrichment failed: '.get_class($headingError));}
        if($headings) {
            $out['landing_pages']['dimensionHeaders'][]=['name'=>'pageHeading'];
            foreach($out['landing_pages']['rows'] as &$landingRow) {
                $path=(string)($landingRow['dimensionValues'][0]['value']??'');
                $url=$path!==''&&preg_match('#\\Ahttps?://#i',$path)!==1?rtrim($baseUrl,'/').'/'.ltrim($path,'/'):$path;
                $landingRow['dimensionValues'][]=['value'=>(string)($headings[$url]??'')];
            }
            unset($landingRow);
        }
    }
    return $out;
}
function google_reports_public_host_resolve(string $host,int $port): array {
    static $cache=[];
    $host=strtolower(rtrim(trim($host),'.'));
    $cacheKey=$host.':'.$port;
    if(isset($cache[$cacheKey]))return $cache[$cacheKey];
    if($host===''||$port<1||$port>65535||preg_match('/\\A[a-z0-9.-]+\\z/D',$host)!==1||!str_contains($host,'.')||filter_var($host,FILTER_VALIDATE_IP)!==false) {
        throw new RuntimeException('دامنه صفحه برای بررسی عنوان معتبر نیست.');
    }
    $records=@dns_get_record($host,DNS_A|DNS_AAAA);
    $resolve=[];
    foreach(is_array($records)?$records:[] as $record) {
        $ip=(string)($record['ip']??$record['ipv6']??'');
        if($ip==='')continue;
        $packed=@inet_pton($ip);
        if($packed===false||(strlen($packed)===16&&substr($packed,0,12)===str_repeat("\0",10)."\xff\xff")) {
            throw new RuntimeException('نشانی IP صفحه معتبر نیست.');
        }
        $flags=(strlen($packed)===16?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE;
        if(!filter_var($ip,FILTER_VALIDATE_IP,$flags))throw new RuntimeException('دامنه صفحه به IP خصوصی یا رزروشده متصل است.');
        $address=str_contains($ip,':')?'['.$ip.']':$ip;
        $resolve[]=$host.':'.$port.':'.$address;
    }
    $resolve=array_values(array_unique($resolve));
    if(!$resolve)throw new RuntimeException('IP عمومی صفحه قابل تأیید نیست.');
    $cache[$cacheKey]=$resolve;
    return $resolve;
}

function google_reports_http_multi(array $requests,string $access,int $concurrency=8): array {
    if(!$requests)return [];
    if (google_reports_cloudflare_proxy_enabled()) {
        $proxied=[];
        foreach ($requests as $key=>$request) {
            try { $proxied[$key]=google_reports_http((string)($request['url']??''),(string)($request['method']??(isset($request['body'])?'POST':'GET')),is_array($request['body']??null)?$request['body']:null,$access); }
            catch (Throwable $error) { $proxied[$key]=['_error'=>mb_substr($error->getMessage(),0,500)]; }
        }
        return $proxied;
    }
    $concurrency=max(1,min(10,$concurrency));
    if(!function_exists('curl_multi_init')) {
        $results=[];
        foreach($requests as $key=>$request) {
            try {
                $results[$key]=google_reports_http((string)($request['url']??''),(string)($request['method']??'GET'),is_array($request['body']??null)?$request['body']:null,$access);
            } catch(Throwable $error) {
                $results[$key]=['_error'=>mb_substr($error->getMessage(),0,500)];
            }
        }
        return $results;
    }
    $allowed=['www.googleapis.com','analyticsadmin.googleapis.com','analyticsdata.googleapis.com','searchconsole.googleapis.com'];
    $results=[];
    foreach(array_chunk($requests,$concurrency,true) as $batch) {
        $multi=curl_multi_init();
        if($multi===false) {
            foreach($batch as $key=>$request) {
                try {
                    $results[$key]=google_reports_http((string)($request['url']??''),(string)($request['method']??'GET'),is_array($request['body']??null)?$request['body']:null,$access);
                } catch(Throwable $error) {
                    $results[$key]=['_error'=>mb_substr($error->getMessage(),0,500)];
                }
            }
            continue;
        }
        $handles=[];$buffers=[];
        foreach($batch as $key=>$request) {
            try {
                $url=(string)($request['url']??'');
                $method=strtoupper((string)($request['method']??(isset($request['body'])?'POST':'GET')));
                $parts=parse_url($url);
                $host=strtolower((string)($parts['host']??''));
                if(!is_array($parts)||($parts['scheme']??'')!=='https'||(int)($parts['port']??443)!==443||isset($parts['user'])||isset($parts['pass'])||!in_array($host,$allowed,true)||!in_array($method,['GET','POST'],true)) {
                    throw new RuntimeException('نشانی یا روش درخواست گروهی Google معتبر نیست.');
                }
                $buffers[$key]='';$max=8*1024*1024;
                $headers=['Accept: application/json'];
                if($access!=='')$headers[]='Authorization: Bearer '.$access;
                $options=[
                    CURLOPT_RETURNTRANSFER=>false,
                    CURLOPT_CUSTOMREQUEST=>$method,
                    CURLOPT_HTTPHEADER=>$headers,
                    CURLOPT_CONNECTTIMEOUT=>15,
                    CURLOPT_TIMEOUT=>45,
                    CURLOPT_FOLLOWLOCATION=>false,
                    CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                    CURLOPT_SSL_VERIFYPEER=>true,
                    CURLOPT_SSL_VERIFYHOST=>2,
                    CURLOPT_MAXFILESIZE=>$max,
                    CURLOPT_WRITEFUNCTION=>static function($handle,$chunk)use(&$buffers,$key,$max):int {
                        $length=strlen($chunk);
                        if(strlen($buffers[$key])+$length>$max)return 0;
                        $buffers[$key].=$chunk;
                        return $length;
                    }
                ];
                if(isset($request['body'])) {
                    if(!is_array($request['body']))throw new InvalidArgumentException('بدنه درخواست Google باید آرایه باشد.');
                    $options[CURLOPT_POSTFIELDS]=json_encode($request['body'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
                    $headers[]='Content-Type: application/json';
                    $options[CURLOPT_HTTPHEADER]=$headers;
                }
                $options=array_replace($options,google_reports_curl_tls_options());
                $handle=curl_init($url);
                if($handle===false)throw new RuntimeException('ساخت یکی از درخواست‌های گروهی گوگل ناموفق بود.');
                curl_setopt_array($handle,$options);
                curl_multi_add_handle($multi,$handle);
                $handles[$key]=$handle;
            } catch(Throwable $error) {
                $results[$key]=['_error'=>mb_substr($error->getMessage(),0,500)];
            }
        }
        $running=0;$multiStatus=CURLM_OK;
        do {
            $multiStatus=curl_multi_exec($multi,$running);
            if($running&&$multiStatus===CURLM_OK) {
                $selected=curl_multi_select($multi,0.5);
                if($selected===-1)usleep(1000);
            }
        } while($running&&$multiStatus===CURLM_OK);
        foreach($handles as $key=>$handle) {
            $status=(int)curl_getinfo($handle,CURLINFO_HTTP_CODE);
            $contentType=(string)curl_getinfo($handle,CURLINFO_CONTENT_TYPE);
            $curlError=curl_error($handle);$curlNo=(int)curl_errno($handle);
            $raw=$buffers[$key]??'';
            $data=$curlNo===0?json_decode($raw,true):null;
            if($status===0&&$curlNo===0&&$multiStatus===CURLM_OK) {
                // A completed multi handle with no HTTP status can occur with some
                // Windows/libcurl proxy and TLS stacks. Retry this request through
                // the single-request transport to obtain a real status or cURL error.
                try {
                    $results[$key]=google_reports_http((string)($batch[$key]['url']??''),(string)($batch[$key]['method']??'GET'),is_array($batch[$key]['body']??null)?$batch[$key]['body']:null,$access);
                    curl_multi_remove_handle($multi,$handle);
                    curl_close($handle);
                    continue;
                } catch(Throwable $retryError) {
                    $results[$key]=['_error'=>mb_substr('تلاش مجدد تک‌درخواستی: '.$retryError->getMessage(),0,500)];
                    curl_multi_remove_handle($multi,$handle);
                    curl_close($handle);
                    continue;
                }
            }
            if($multiStatus!==CURLM_OK||$curlNo!==0||$status<200||$status>=300||!is_array($data)) {
                if($curlNo===60)error_log('[Google Reports TLS multi] '.$curlError.'; '.google_reports_curl_tls_diagnostic());
                if($curlError!=='') {
                    $detail='cURL '.$curlNo.': '.$curlError;
                } elseif($multiStatus!==CURLM_OK) {
                    $detail='خطای گروه‌بندی cURL: '.$multiStatus;
                } elseif(is_array($data)) {
                    $detail=google_reports_google_error_detail($data,$contentType,$status);
                } else {
                    $snippet=trim(preg_replace('/\\s+/u',' ',strip_tags(substr($raw,0,1200)))??substr($raw,0,300));
                    $snippet=mb_substr($snippet,0,300);
                    $detail='Google API HTTP '.$status.($contentType!==''?'؛ Content-Type: '.mb_substr($contentType,0,100):'').($snippet!==''?'؛ پاسخ: '.$snippet:'؛ بدنه پاسخ خالی یا غیرقابل‌خواندن است.');
                }
                $results[$key]=['_error'=>mb_substr($detail,0,500)];
            } else {
                $results[$key]=$data;
            }
            curl_multi_remove_handle($multi,$handle);
            curl_close($handle);
        }
        curl_multi_close($multi);
    }
    return $results;
}

function google_reports_fetch_page_titles(array $urls,string $site,?array &$headings=null,int $limit=10): array {
    if($headings===null)$headings=[];
    if(!function_exists('curl_init')||!function_exists('curl_multi_init'))return [];
    $domainProperty=str_starts_with($site,'sc-domain:');
    if($domainProperty) {
        $expectedHost=strtolower(substr($site,10));
        $expectedScheme='';
        $expectedPort=0;
    } else {
        $siteParts=parse_url($site);
        if(!is_array($siteParts)||empty($siteParts['host']))return [];
        $expectedHost=strtolower((string)$siteParts['host']);
        $expectedScheme=strtolower((string)($siteParts['scheme']??'https'));
        $expectedPort=(int)($siteParts['port']??($expectedScheme==='https'?443:80));
    }
    $multi=curl_multi_init();
    if($multi===false)return [];
    $buffers=[];$handles=[];
    foreach(array_slice(array_values(array_unique($urls)),0,max(1,min(20,$limit))) as $url) {
        if(!is_string($url)||strlen($url)>2048||filter_var($url,FILTER_VALIDATE_URL)===false)continue;
        $parts=parse_url($url);
        if(!is_array($parts)||!is_string($parts['host']??null)||isset($parts['user'])||isset($parts['pass'])||isset($parts['fragment']))continue;
        $scheme=strtolower((string)($parts['scheme']??''));
        $host=strtolower((string)$parts['host']);
        $port=(int)($parts['port']??($scheme==='https'?443:80));
        $hostAllowed=$domainProperty
            ? ($host===$expectedHost||str_ends_with($host,'.'.$expectedHost))
            : $host===$expectedHost;
        if(!$hostAllowed||!in_array($scheme,['http','https'],true)||$port!==($scheme==='https'?443:80))continue;
        if(!$domainProperty&&($scheme!==$expectedScheme||$port!==$expectedPort))continue;
        try{$resolve=google_reports_public_host_resolve($host,$port);}catch(Throwable $error){continue;}
        $buffers[$url]='';$max=1048576;
        $handle=curl_init($url);
        if($handle===false)continue;
        $options=[
            CURLOPT_RETURNTRANSFER=>false,
            CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>4,
            CURLOPT_TIMEOUT=>8,
            CURLOPT_MAXFILESIZE=>$max,
            CURLOPT_PROTOCOLS=>$scheme==='https'?CURLPROTO_HTTPS:CURLPROTO_HTTP,
            CURLOPT_RESOLVE=>$resolve,
            CURLOPT_RANGE=>'0-262143',
            CURLOPT_ENCODING=>'',
            CURLOPT_HTTPHEADER=>['Accept: text/html,application/xhtml+xml'],
            CURLOPT_USERAGENT=>'CMS-GoogleReports-PageTitle/1.0',
            CURLOPT_WRITEFUNCTION=>static function($curl,$chunk)use(&$buffers,$url,$max):int {
                $length=strlen($chunk);
                if(strlen($buffers[$url])+$length>$max)return 0;
                $buffers[$url].=$chunk;
                return $length;
            }
        ];
        if($scheme==='https') {
            $options=array_replace($options,google_reports_curl_tls_options());
        }
        curl_setopt_array($handle,$options);
        curl_multi_add_handle($multi,$handle);
        $handles[$url]=$handle;
    }
    $running=0;$multiStatus=CURLM_OK;
    do {
        $multiStatus=curl_multi_exec($multi,$running);
        if($running&&$multiStatus===CURLM_OK) {
            $selected=curl_multi_select($multi,0.5);
            if($selected===-1)usleep(1000);
        }
    } while($running&&$multiStatus===CURLM_OK);
    $titles=[];
    foreach($handles as $url=>$handle) {
        $status=(int)curl_getinfo($handle,CURLINFO_HTTP_CODE);
        $ok=curl_errno($handle)===0&&$multiStatus===CURLM_OK;
        $html=$buffers[$url]??'';
        if($ok&&$status>=200&&$status<300&&$html!==''&&preg_match('~<title[^>]*>(.*?)</title>~is',$html,$match)) {
            $title=trim(html_entity_decode(strip_tags($match[1]),ENT_QUOTES|ENT_HTML5,'UTF-8'));
            $title=trim(preg_replace('/\\s+/u',' ',$title)??$title);
            if($title!=='')$titles[$url]=mb_substr($title,0,500);
        }
        if($ok&&$status>=200&&$status<300&&$html!==''&&preg_match('~<h1\\b[^>]*>(.*?)</h1>~is',$html,$headingMatch)) {
            $heading=trim(html_entity_decode(strip_tags($headingMatch[1]),ENT_QUOTES|ENT_HTML5,'UTF-8'));
            $heading=trim(preg_replace('/\\s+/u',' ',$heading)??$heading);
            if($heading!=='')$headings[$url]=mb_substr($heading,0,500);
        }
        curl_multi_remove_handle($multi,$handle);
        curl_close($handle);
    }
    curl_multi_close($multi);
    return $titles;
}
function google_reports_assert_gsc_analytics_available(int $successfulQueries,int $totalQueries,array $failures=[]): void {
    if($totalQueries<1||$successfulQueries<1) {
        $detail=$failures?(' جزئیات درخواست‌ها: '.implode(' | ',array_slice($failures,0,4))):'';
        throw new RuntimeException('هیچ‌یک از گزارش‌های آماری Search Console دریافت نشد؛ بسته به‌عنوان گزارش موفق ثبت نشد.'.$detail);
    }
}
function google_reports_run_gsc(string $site,string $start,string $end,string $access): array {
    if($site===''||strlen($site)>2048)throw new InvalidArgumentException('شناسه Search Console معتبر نیست.');
    $base='https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/searchAnalytics/query';
    $queries=[
        'summary'=>['startDate'=>$start,'endDate'=>$end,'rowLimit'=>1],
        'daily'=>['startDate'=>$start,'endDate'=>$end,'dimensions'=>['date'],'rowLimit'=>90],
        'pages'=>['startDate'=>$start,'endDate'=>$end,'dimensions'=>['page'],'rowLimit'=>50],
        'queries'=>['startDate'=>$start,'endDate'=>$end,'dimensions'=>['query'],'rowLimit'=>100],
        'devices'=>['startDate'=>$start,'endDate'=>$end,'dimensions'=>['device'],'rowLimit'=>20],
        'countries'=>['startDate'=>$start,'endDate'=>$end,'dimensions'=>['country'],'rowLimit'=>30],
        'search_appearance'=>['startDate'=>$start,'endDate'=>$end,'dimensions'=>['searchAppearance'],'rowLimit'=>20],
        'page_queries'=>['startDate'=>$start,'endDate'=>$end,'dimensions'=>['page','query'],'rowLimit'=>100],
    ];
    $limits=['summary'=>1,'daily'=>90,'pages'=>50,'queries'=>100,'devices'=>20,'countries'=>30,'search_appearance'=>20,'page_queries'=>100];
    $requests=[];
    foreach($queries as $name=>$body)$requests[$name]=['url'=>$base,'method'=>'POST','body'=>$body];
    $responses=google_reports_http_multi($requests,$access,8);
    $out=[];$successfulQueries=0;$failedQueries=[];
    foreach($queries as $name=>$body) {
        $response=$responses[$name]??['_error'=>'پاسخی از Search Console دریافت نشد.'];
        if(!empty($response['_error'])) {
            $failure=mb_substr((string)$response['_error'],0,350);
            $failedQueries[]=$name.': '.$failure;
            $out[$name]=['rows'=>[],'_error'=>$failure,'_meta'=>['row_limit'=>$limits[$name],'returned_rows'=>0,'truncated'=>false]];
            continue;
        }
        $rows=is_array($response['rows']??null)?$response['rows']:[];
        $out[$name]=$response;
        $out[$name]['_meta']=['row_limit'=>$limits[$name],'returned_rows'=>count($rows),'truncated'=>$name==='summary'?false:count($rows)>=$limits[$name]];
        $successfulQueries++;
    }

    google_reports_assert_gsc_analytics_available($successfulQueries,count($queries),$failedQueries);
    $pageRowsForTitles=is_array($out['pages']['rows']??null)?$out['pages']['rows']:[];
    if(!isset($out['pages']['rows'])||!is_array($out['pages']['rows']))$out['pages']['rows']=[];
    $pageUrlsForTitles=[];
    foreach($pageRowsForTitles as $pageRow) {
        $pageUrl=(string)($pageRow['keys'][0]??'');
        if($pageUrl!=='')$pageUrlsForTitles[]=$pageUrl;
    }
    try{$pageTitles=google_reports_fetch_page_titles($pageUrlsForTitles,$site);}catch(Throwable $titleError){$pageTitles=[];error_log('Google Reports Search Console page-title enrichment failed: '.get_class($titleError));}
    foreach($out['pages']['rows'] as &$pageRow) {
        $pageUrl=(string)($pageRow['keys'][0]??'');
        if(isset($pageTitles[$pageUrl]))$pageRow['pageTitle']=$pageTitles[$pageUrl];
    }
    unset($pageRow);

    // Sitemap inventory is fetched from Search Console itself; failures remain
    // isolated from Search Analytics so a partial report is still useful.
    $sitemapData=['items'=>[],'errors'=>[],'submitted_urls'=>0,'indexed_urls'=>0,'total_items'=>0,'truncated'=>false];
    try {
        $sitemapUrl='https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/sitemaps';
        $sitemapResponse=google_reports_http($sitemapUrl,'GET',null,$access);
        $allSitemaps=is_array($sitemapResponse['sitemap']??null)?$sitemapResponse['sitemap']:[];
        $sitemapData['total_items']=count($allSitemaps);
        $sitemapData['truncated']=count($allSitemaps)>100;
        foreach(array_slice($allSitemaps,0,100) as $item) {
            if(!is_array($item))continue;
            $contents=[];
            foreach(array_slice(is_array($item['contents']??null)?$item['contents']:[],0,20) as $content) {
                if(!is_array($content))continue;
                $submitted=max(0,(int)($content['submitted']??0));
                $indexed=max(0,(int)($content['indexed']??0));
                $sitemapData['submitted_urls']+=$submitted;
                $sitemapData['indexed_urls']+=$indexed;
                $contents[]=['type'=>(string)($content['type']??''),'submitted'=>$submitted,'indexed'=>$indexed];
            }
            $sitemapData['items'][]=[
                'path'=>(string)($item['path']??''),
                'last_submitted'=>(string)($item['lastSubmitted']??''),
                'last_downloaded'=>(string)($item['lastDownloaded']??''),
                'is_pending'=>(bool)($item['isPending']??false),
                'is_sitemap_index'=>(bool)($item['isSitemapsIndex']??false),
                'type'=>(string)($item['type']??''),
                'errors'=>max(0,(int)($item['errors']??0)),
                'warnings'=>max(0,(int)($item['warnings']??0)),
                'contents'=>$contents
            ];
        }
    } catch(Throwable $error) {
        $sitemapData['errors'][]=mb_substr($error->getMessage(),0,500);
    }

    // URL Inspection API is quota-sensitive. Inspect a bounded sample of the
    // highest-traffic URLs and retain per-URL errors without failing the report.
    $indexing=['inspections'=>[],'errors'=>[],'discovered_urls'=>count(is_array($out['pages']['rows']??null)?$out['pages']['rows']:[]),'checked_urls'=>0,'indexed_urls'=>$sitemapData['indexed_urls'],'submitted_urls'=>$sitemapData['submitted_urls']];
    $pageRows=is_array($out['pages']['rows']??null)?$out['pages']['rows']:[];
    $inspectionUrls=[];
    foreach($pageRows as $row) {
        $url=(string)($row['keys'][0]??'');
        if($url!==''&&filter_var($url,FILTER_VALIDATE_URL)!==false)$inspectionUrls[$url]=true;
        if(count($inspectionUrls)>=12)break;
    }
    $inspectionRequests=[];
    foreach(array_keys($inspectionUrls) as $inspectionUrl) {
        $inspectionRequests[$inspectionUrl]=['url'=>'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect','method'=>'POST','body'=>[
            'inspectionUrl'=>$inspectionUrl,'siteUrl'=>$site,'languageCode'=>'fa'
        ]];
    }
    try{$inspectionResponses=google_reports_http_multi($inspectionRequests,$access,6);}catch(Throwable $inspectionError){$inspectionResponses=[];error_log('Google Reports URL Inspection batch failed: '.get_class($inspectionError));}
    foreach($inspectionRequests as $inspectionUrl=>$request) {
        $inspection=$inspectionResponses[$inspectionUrl]??['_error'=>'پاسخی از URL Inspection دریافت نشد.'];
        if(!empty($inspection['_error'])) {
            $indexing['errors'][]=['url'=>$inspectionUrl,'error'=>mb_substr((string)$inspection['_error'],0,300)];
            continue;
        }
        $result=is_array($inspection['inspectionResult']['indexStatusResult']??null)?$inspection['inspectionResult']['indexStatusResult']:[];
        $indexing['inspections'][]=[
            'url'=>$inspectionUrl,
            'verdict'=>(string)($result['verdict']??''),
            'coverage_state'=>(string)($result['coverageState']??''),
            'indexing_state'=>(string)($result['indexingState']??''),
            'robots_txt_state'=>(string)($result['robotsTxtState']??''),
            'page_fetch_state'=>(string)($result['pageFetchState']??''),
            'last_crawl_time'=>(string)($result['lastCrawlTime']??''),
            'google_canonical'=>(string)($result['googleCanonical']??''),
            'user_canonical'=>(string)($result['userCanonical']??''),
            'sitemaps'=>array_values(array_filter(is_array($result['sitemap']??null)?$result['sitemap']:[],'is_string')),
            'referring_urls'=>array_slice(array_values(array_filter(is_array($result['referringUrls']??null)?$result['referringUrls']:[],'is_string')),0,10)
        ];
        $indexing['checked_urls']++;
    }
    $out['sitemaps']=$sitemapData;
    $out['indexing']=$indexing;
    $out['_meta']=['search_analytics_queries_succeeded'=>$successfulQueries,'search_analytics_queries_total'=>count($queries)];
    return $out;
}

function google_reports_snapshot_warnings(array $data): array {
    $warnings=[];
    foreach(['ga4'=>'GA4','gsc'=>'Search Console'] as $key=>$label) {
        $reports=is_array($data[$key]['reports']??null)?$data[$key]['reports']:[];
        foreach($reports as $name=>$report) {
            if(!is_array($report))continue;
            if(!empty($report['_error']))$warnings[]=$label.' / '.$name.': '.(string)$report['_error'];
            if(!empty($report['_meta']['truncated']))$warnings[]=$label.' / '.$name.': خروجی به سقف ردیف محدود شده است.';
        }
        if($key==='gsc') {
            $sitemapErrors=is_array($reports['sitemaps']['errors']??null)?$reports['sitemaps']['errors']:[];
            foreach($sitemapErrors as $message)$warnings[]='Search Console / Sitemap: '.(string)$message;
            if(!empty($reports['sitemaps']['truncated']))$warnings[]='Search Console / Sitemap: تعداد نقشه‌های سایت از سقف ۱۰۰ مورد بیشتر است.';
            $inspectionErrors=is_array($reports['indexing']['errors']??null)?$reports['indexing']['errors']:[];
            if($inspectionErrors)$warnings[]='Search Console / URL Inspection: خطای بررسی '.count($inspectionErrors).' صفحه؛ نتایج موفق دیگر حفظ شده‌اند.';
        }
    }
    return array_values(array_unique($warnings));
}

function google_reports_collect_source_snapshot(string $source,string $trigger='manual'): array {
    if(!in_array($source,['ga4','gsc'],true))throw new InvalidArgumentException('منبع گزارش معتبر نیست.');
    $config=google_reports_config();
    $property=(string)($config['selected_ga4_property']??'');
    $site=(string)($config['selected_gsc_site']??'');
    if($source==='ga4'&&$property==='')throw new RuntimeException('ابتدا شناسه Property گوگل آنالیتیکس را انتخاب و ذخیره کنید.');
    if($source==='gsc'&&$site==='')throw new RuntimeException('ابتدا اتصال Search Console و شناسه سایت را تکمیل کنید.');
    $access=google_reports_access_token();
    $schedule=google_reports_schedule();
    $zone=new DateTimeZone('Asia/Tehran');
    $end=new DateTimeImmutable('yesterday',$zone);
    $days=max(1,min(90,(int)($schedule['report_days']??60)));
    $start=$end->modify('-'.($days-1).' days');
    $period=['start_date'=>$start->format('Y-m-d'),'end_date'=>$end->format('Y-m-d'),'days'=>$days,'timezone'=>'Asia/Tehran'];
    $data=[
        'ga4'=>['status'=>'skipped','message'=>'در این نوبت گزارش آنالیتیکس درخواست نشده است.'],
        'gsc'=>['status'=>'skipped','message'=>'در این نوبت گزارش Search Console درخواست نشده است.']
    ];
    if($source==='ga4')$data['ga4']=['status'=>'ok','property_id'=>$property,'reports'=>google_reports_run_ga4($property,$period['start_date'],$period['end_date'],$access,$site)];
    else $data['gsc']=['status'=>'ok','property'=>$site,'reports'=>google_reports_run_gsc($site,$period['start_date'],$period['end_date'],$access)];
    $snapshot=['schema_version'=>1,'module'=>'google_reports','snapshot_id'=>'snap-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)),'created_at'=>gmdate(DATE_ATOM),'trigger'=>$trigger,'site'=>['url'=>(string)($config['site_url']??''),'ga4_property'=>$property,'gsc_property'=>$site],'period'=>$period,'data'=>$data,'collection_warnings'=>google_reports_snapshot_warnings($data)];
    google_reports_json_write(google_reports_root().'/snapshots/'.$snapshot['snapshot_id'].'.json',$snapshot);
    google_reports_snapshot_archive(5);
    return $snapshot;
}

function google_reports_collect_snapshot(string $trigger='manual'): array {
    $config=google_reports_config();
    $property=(string)($config['selected_ga4_property']??'');
    $site=(string)($config['selected_gsc_site']??'');
    if($property===''||$site==='')throw new RuntimeException('اتصال گوگل باید به هر دو منبع Analytics و Search Console دسترسی داشته باشد؛ حساب گوگل را دوباره متصل کنید.');
    $access=google_reports_access_token();
    $schedule=google_reports_schedule();
    $zone=new DateTimeZone('Asia/Tehran');
    $end=new DateTimeImmutable('yesterday',$zone);
    $reportDays=max(1,min(90,(int)($schedule['report_days']??60)));
    $start=$end->modify('-'.($reportDays-1).' days');
    $period=['start_date'=>$start->format('Y-m-d'),'end_date'=>$end->format('Y-m-d'),'days'=>$reportDays,'timezone'=>'Asia/Tehran'];
    $errors=[];
    try{$ga4=google_reports_run_ga4($property,$period['start_date'],$period['end_date'],$access,$site);}
    catch(Throwable $error){$errors[]='GA4: '.$error->getMessage();}
    try{$gsc=google_reports_run_gsc($site,$period['start_date'],$period['end_date'],$access);}
    catch(Throwable $error){$errors[]='Search Console: '.$error->getMessage();}
    if($errors)throw new RuntimeException('گزارش کامل هر دو منبع دریافت نشد؛ بسته ناقص ساخته نشد. '.implode(' | ',$errors));
    $data=[
        'ga4'=>['status'=>'ok','property_id'=>$property,'reports'=>$ga4],
        'gsc'=>['status'=>'ok','property'=>$site,'reports'=>$gsc],
    ];
    $snapshot=['schema_version'=>1,'module'=>'google_reports','snapshot_id'=>'snap-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)),'created_at'=>gmdate(DATE_ATOM),'trigger'=>$trigger,'site'=>['url'=>(string)($config['site_url']??''),'ga4_property'=>$property,'gsc_property'=>$site],'period'=>$period,'data'=>$data,'collection_warnings'=>google_reports_snapshot_warnings($data)];
    google_reports_json_write(google_reports_root().'/snapshots/'.$snapshot['snapshot_id'].'.json',$snapshot);
    google_reports_snapshot_archive(5);
    return $snapshot;
}
