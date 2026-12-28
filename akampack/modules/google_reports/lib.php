<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/app/content_admin.php';
require_once dirname(__DIR__,2).'/app/order_chatgpt.php';

const GOOGLE_REPORTS_VERSION = 1;
const GOOGLE_REPORTS_MAX_JSON_BYTES = 12582912;
const GOOGLE_REPORTS_GITHUB_API = 'https://api.github.com';

function google_reports_base_root(): string {
    if (!defined('CMS_PRIVATE_PATH')) throw new RuntimeException('فضای خصوصی در دسترس نیست.');
    return CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'google_reports';
}
function google_reports_root(): string {
    return google_reports_base_root();
}

function google_reports_manual_job_path(string $jobId): string {
    if(preg_match('/\\Agrj-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\z/D',$jobId)!==1)throw new InvalidArgumentException('شناسه کار گزارش معتبر نیست.');
    return google_reports_root().'/queue/manual-'.$jobId.'.json';
}
function google_reports_manual_job_prune_unlocked(int $retentionDays=30): int {
    $retentionDays=max(7,min(365,$retentionDays));
    $cutoff=time()-($retentionDays*86400);
    $removed=0;
    foreach(glob(google_reports_root().'/queue/manual-grj-*.json')?:[] as $file){
        if(is_link($file)||!is_file($file))continue;
        try{$job=google_reports_json_read($file,[]);}catch(Throwable $readError){
            error_log('Google Reports terminal job cleanup skipped an unreadable record: '.basename($file));
            continue;
        }
        if(!in_array((string)($job['status']??''),['completed','failed'],true))continue;
        $finished=strtotime((string)($job['completed_at']??$job['updated_at']??''));
        if($finished===false||$finished>=$cutoff)continue;
        if(@unlink($file))$removed++;
        elseif(is_file($file))error_log('Google Reports terminal job cleanup could not remove: '.basename($file));
    }
    return $removed;
}
function google_reports_manual_job_prune(int $retentionDays=30): int {
    $lock=google_reports_open_private_lock(google_reports_root().'/queue/manual-jobs.lock');
    if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('قفل صف گزارش‌گیری برای پاک‌سازی سوابق در دسترس نیست.');}
    try{return google_reports_manual_job_prune_unlocked($retentionDays);}
    finally{flock($lock,LOCK_UN);fclose($lock);}
}
function google_reports_manual_job_create(string $action,int $ownerUserId,array $payload=[]): array {
    if($ownerUserId<1)throw new InvalidArgumentException('شناسه کاربر ثبت‌کننده معتبر نیست.');
    $allowedActions=['collect_ga4_report','collect_gsc_report','collect_report','collect_and_send','send_analysis_order','retry_request','sync_analysis_status'];
    if(!in_array($action,$allowedActions,true))throw new InvalidArgumentException('نوع کار گزارش پشتیبانی نمی‌شود.');
    if($action==='send_analysis_order'){
        $snapshotId=$payload['snapshot_id']??'';
        if(!is_string($snapshotId)||preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D',$snapshotId)!==1)throw new InvalidArgumentException('شناسه گزارش برای ثبت سفارش معتبر نیست.');
        $payload=['snapshot_id'=>$snapshotId];
    }elseif($action==='retry_request'){
        $requestId=$payload['request_id']??'';
        if(!is_string($requestId)||preg_match('/\\A(?:google-reports-[1-5]|gr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8})\\z/D',$requestId)!==1)throw new InvalidArgumentException('شناسه درخواست برای ارسال مجدد معتبر نیست.');
        $payload=['request_id'=>$requestId];
    }else{
        if($payload!==[])throw new InvalidArgumentException('اطلاعات اضافی برای این نوع کار مجاز نیست.');
        $payload=[];
    }
    google_reports_storage_bootstrap();
    $lock=google_reports_open_private_lock(google_reports_root().'/queue/manual-jobs.lock');
    if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('صف گزارش‌گیری در دسترس نیست.');}
    try{
        google_reports_manual_job_prune_unlocked(30);
        $now=time();
        foreach(glob(google_reports_root().'/queue/manual-grj-*.json')?:[] as $file){
            if(is_link($file)||!is_file($file))continue;
            $job=google_reports_json_read($file,[]);
            $sameRequest=($job['action']??'')===$action
                &&(int)($job['owner_user_id']??0)===$ownerUserId
                &&($job['payload']??[])===$payload;
            if($sameRequest&&in_array((string)($job['status']??''),['pending','processing'],true)){
                // Reuse the durable active job. Repeated form submissions become
                // a safe resume action instead of trapping the user behind a
                // duplicate-request error while the internal runner is pending.
                return $job;
            }
        }
        $jobId='grj-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));
        $job=['schema'=>1,'job_id'=>$jobId,'action'=>$action,'owner_user_id'=>$ownerUserId,'payload'=>$payload,'status'=>'pending','stage'=>'queued','progress'=>0,'created_at'=>gmdate(DATE_ATOM),'updated_at'=>gmdate(DATE_ATOM),'started_at'=>null,'completed_at'=>null,'attempts'=>0];
        google_reports_json_write(google_reports_manual_job_path($jobId),$job);
        return $job;
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function google_reports_manual_job_claim(): ?array {
    $lock=google_reports_open_private_lock(google_reports_root().'/queue/manual-jobs.lock');
    if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('قفل صف گزارش‌گیری در دسترس نیست.');}
    try{
        google_reports_manual_job_prune_unlocked(30);
        $files=glob(google_reports_root().'/queue/manual-grj-*.json')?:[];
        sort($files,SORT_STRING);
        foreach($files as $file){
            if(is_link($file)||!is_file($file))continue;
            $job=google_reports_json_read($file,[]);
            $status=(string)($job['status']??'');
            $updated=strtotime((string)($job['updated_at']??$job['created_at']??''))?:0;
            $staleBefore=time()-3600;
            if($status==='processing'&&$updated>$staleBefore)continue;
            if(!in_array($status,['pending','processing'],true))continue;
            if(($job['attempts']??0)>=2){$job['status']='failed';$job['stage']='retry_limit';$job['completed_at']=gmdate(DATE_ATOM);$job['updated_at']=gmdate(DATE_ATOM);google_reports_json_write($file,$job);continue;}
            $job['status']='processing';$isCollection=in_array((string)($job['action']??''),['collect_ga4_report','collect_gsc_report','collect_report','collect_and_send'],true);$isSync=(string)($job['action']??'')==='sync_analysis_status';$job['stage']=$isCollection?'collecting':($isSync?'synchronizing':'submitting');$job['progress']=$isCollection?10:80;$job['started_at']=$job['started_at']??gmdate(DATE_ATOM);$job['attempts']=(int)($job['attempts']??0)+1;$job['updated_at']=gmdate(DATE_ATOM);
            google_reports_json_write($file,$job);
            return $job;
        }
        return null;
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function google_reports_manual_job_update(string $jobId,string $stage,int $progress,?string $snapshotId=null): void {
    if(!in_array($stage,['collecting','saving','submitting','synchronizing'],true)||$progress<1||$progress>99)throw new InvalidArgumentException('مرحله پیشرفت کار گزارش معتبر نیست.');
    $lock=google_reports_open_private_lock(google_reports_root().'/queue/manual-jobs.lock');
    if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('قفل صف گزارش‌گیری در دسترس نیست.');}
    try{
        $path=google_reports_manual_job_path($jobId);$job=google_reports_json_read($path,[]);
        if(($job['job_id']??'')!==$jobId||($job['status']??'')!=='processing')throw new RuntimeException('وضعیت کار گزارش برای به‌روزرسانی معتبر نیست.');
        $job['stage']=$stage;$job['progress']=$progress;$job['updated_at']=gmdate(DATE_ATOM);
        if($snapshotId!==null){if(preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D',$snapshotId)!==1)throw new InvalidArgumentException('شناسه گزارش ذخیره‌شده معتبر نیست.');$job['snapshot_id']=$snapshotId;}
        google_reports_json_write($path,$job);
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function google_reports_manual_job_status(string $jobId,int $ownerUserId): ?array {
    if($ownerUserId<1)throw new InvalidArgumentException('شناسه کاربر معتبر نیست.');
    $job=google_reports_json_read(google_reports_manual_job_path($jobId),[]);
    if(($job['job_id']??'')!==$jobId||(int)($job['owner_user_id']??0)!==$ownerUserId)return null;
    $status=(string)($job['status']??'unknown');
    $stage=(string)($job['stage']??'queued');
    $messages=['queued'=>'در صف انتظار برای شروع','collecting'=>'در حال دریافت آمار از گوگل','saving'=>'داده‌ها دریافت شد؛ در حال نهایی‌سازی گزارش','submitting'=>'گزارش آماده شد؛ در حال ثبت سفارش تحلیل','synchronizing'=>'در حال بررسی وضعیت سفارش‌ها و دریافت تحویل‌ها','saved'=>'گزارش دریافت و ذخیره شد','submitted'=>'سفارش تحلیل ثبت شد','synchronized'=>'وضعیت سفارش‌ها و تحویل‌ها همگام‌سازی شد','failed'=>'پردازش با خطا متوقف شد','retry_limit'=>'تلاش مجدد به سقف مجاز رسید'];
    $createdAt=(string)($job['created_at']??'');
    $createdTimestamp=$createdAt!==''?strtotime($createdAt):false;
    $queuedSeconds=$createdTimestamp===false?0:max(0,time()-$createdTimestamp);
    $workerCheckRequired=$status==='pending'&&$stage==='queued'&&$queuedSeconds>=600;
    $message=$workerCheckRequired?'پردازشگر داخلی هنوز این درخواست را اجرا نکرده است؛ صفحه گزارش‌گیری را باز نگه دارید تا پردازش خودکار شروع شود.':($messages[$stage]??'وضعیت پردازش');
    return ['job_id'=>$jobId,'status'=>$status,'stage'=>$stage,'progress'=>max(0,min(100,(int)($job['progress']??0))),'message'=>$message,'worker_check_required'=>$workerCheckRequired,'queued_seconds'=>$queuedSeconds,'created_at'=>$createdAt,'updated_at'=>(string)($job['updated_at']??''),'completed_at'=>(string)($job['completed_at']??''),'request_id'=>(string)($job['request_id']??''),'snapshot_id'=>(string)($job['snapshot_id']??'')];
}
function google_reports_manual_job_finish(string $jobId,string $status,string $stage,?string $snapshotId=null,?string $requestId=null,?string $errorClass=null): void {
    if(!in_array($status,['completed','failed'],true))throw new InvalidArgumentException('وضعیت نهایی کار گزارش معتبر نیست.');
    $lock=google_reports_open_private_lock(google_reports_root().'/queue/manual-jobs.lock');
    if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('قفل صف گزارش‌گیری در دسترس نیست.');}
    try{
        $path=google_reports_manual_job_path($jobId);$job=google_reports_json_read($path,[]);
        if(($job['job_id']??'')!==$jobId||($job['status']??'')!=='processing')throw new RuntimeException('وضعیت کار گزارش برای ثبت نتیجه معتبر نیست.');
        $job['status']=$status;$job['stage']=$stage;$job['progress']=$status==='completed'?100:(int)($job['progress']??0);$job['completed_at']=gmdate(DATE_ATOM);$job['updated_at']=gmdate(DATE_ATOM);
        if($snapshotId!==null)$job['snapshot_id']=$snapshotId;
        if($requestId!==null)$job['request_id']=$requestId;
        if($errorClass!==null)$job['error_class']=$errorClass;
        google_reports_json_write($path,$job);
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function google_reports_storage_bootstrap(): void {
    $private=(string)CMS_PRIVATE_PATH;
    if(is_link($private)||!is_dir($private)||realpath($private)===false)throw new RuntimeException('مسیر فضای خصوصی CMS معتبر نیست.');
    $privateReal=realpath($private);
    $documentRootRaw=(string)($_SERVER['DOCUMENT_ROOT']??'');
    $documentRoot=$documentRootRaw!==''?realpath($documentRootRaw):false;
    if($documentRoot!==false&&($privateReal===$documentRoot||str_starts_with($privateReal,$documentRoot.DIRECTORY_SEPARATOR)))throw new RuntimeException('فضای خصوصی ماژول باید خارج از DocumentRoot باشد.');
    $moduleParent=$private.DIRECTORY_SEPARATOR.'modules';
    $root=google_reports_root();
    foreach ([$moduleParent,$root,$root.'/snapshots',$root.'/requests',$root.'/history',$root.'/queue',$root.'/oauth'] as $dir) {
        if (is_link($dir)) throw new RuntimeException('مسیر ذخیره‌سازی ماژول امن نیست.');
        if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('ساخت فضای خصوصی ماژول ممکن نشد.');
        $real=realpath($dir);
        if ($real===false||is_link($dir)||!is_dir($real)||!is_readable($real)||!is_writable($real)) throw new RuntimeException('فضای خصوصی ماژول قابل دسترسی نیست.');
        if (PHP_OS_FAMILY!=='Windows') {
            if(!@chmod($dir,0700))throw new RuntimeException('محدودکردن دسترسی فضای خصوصی ممکن نشد.');
            clearstatcache(true,$dir);
            $directoryStat=@lstat($dir);
            $permissions=@fileperms($dir);
            if(!is_array($directoryStat)||(($directoryStat['mode']&0170000)!==0040000)||is_link($dir)||!is_int($permissions)||(($permissions&0777)!==0700))throw new RuntimeException('مجوز نهایی پوشه خصوصی معتبر نیست.');
        }
    }
}

function google_reports_json_read(string $path, array $default = []): array {
    if (is_link($path)) throw new RuntimeException('فایل JSON ماژول معتبر نیست.');
    $directory=dirname($path);
    if(!is_dir($directory)||!is_readable($directory))throw new RuntimeException('پوشه فایل JSON ماژول قابل خواندن نیست.');
    clearstatcache(true,$path);
    $before=@lstat($path);
    if($before===false){
        if(!file_exists($path)&&!is_link($path))return $default;
        throw new RuntimeException('اطلاعات فایل JSON ماژول قابل بررسی نیست.');
    }
    if((($before['mode']&0170000)!==0100000)||is_link($path)||!is_int($before['size']??null)||$before['size']<0||$before['size']>GOOGLE_REPORTS_MAX_JSON_BYTES)throw new RuntimeException('حجم یا نوع فایل JSON ماژول معتبر نیست.');
    $handle=@fopen($path,'rb');
    if(!is_resource($handle))throw new RuntimeException('خواندن فایل JSON ماژول ممکن نیست.');
    try{
        $opened=fstat($handle);
        if(!is_array($opened)||(($opened['mode']&0170000)!==0100000)||($opened['dev']??null)!==($before['dev']??null)||($opened['ino']??null)!==($before['ino']??null)||($opened['size']??null)!==$before['size']||($opened['mtime']??null)!==($before['mtime']??null)||($opened['ctime']??null)!==($before['ctime']??null))throw new RuntimeException('هویت فایل JSON ماژول هنگام بازکردن تغییر کرده است.');
        $raw=stream_get_contents($handle,GOOGLE_REPORTS_MAX_JSON_BYTES+1);
        if(!is_string($raw)||strlen($raw)>GOOGLE_REPORTS_MAX_JSON_BYTES)throw new RuntimeException('حجم فایل JSON ماژول بیش از حد مجاز است.');
        $afterHandle=fstat($handle);clearstatcache(true,$path);$afterPath=@lstat($path);
        if(!is_array($afterHandle)||!is_array($afterPath)||is_link($path)||($afterHandle['dev']??null)!==($opened['dev']??null)||($afterHandle['ino']??null)!==($opened['ino']??null)||($afterPath['dev']??null)!==($opened['dev']??null)||($afterPath['ino']??null)!==($opened['ino']??null)||($afterHandle['size']??null)!==strlen($raw)||($afterPath['size']??null)!==strlen($raw)||($afterHandle['mtime']??null)!==($opened['mtime']??null)||($afterHandle['ctime']??null)!==($opened['ctime']??null)||($afterPath['mtime']??null)!==($opened['mtime']??null)||($afterPath['ctime']??null)!==($opened['ctime']??null))throw new RuntimeException('فایل JSON ماژول حین خواندن تغییر کرده است.');
    }finally{fclose($handle);}
    $value=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    if(!is_array($value)||array_is_list($value))throw new RuntimeException('ساختار JSON ماژول معتبر نیست.');
    return $value;
}
function google_reports_json_write(string $path, array $value): void {
    $dir=dirname($path);
    clearstatcache(true,$dir);
    $dirStat=@lstat($dir);
    if(!is_array($dirStat)||(($dirStat['mode']&0170000)!==0040000)||is_link($dir))throw new RuntimeException('مسیر پوشه JSON معتبر نیست.');
    clearstatcache(true,$path);
    $targetBefore=@lstat($path);
    if($targetBefore!==false&&((($targetBefore['mode']&0170000)!==0100000)||is_link($path)))throw new RuntimeException('فایل مقصد JSON معتبر نیست.');
    if($targetBefore===false&&(file_exists($path)||is_link($path)))throw new RuntimeException('وضعیت فایل مقصد JSON قابل بررسی نیست.');
    $json=json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    $length=strlen($json);
    if($length>GOOGLE_REPORTS_MAX_JSON_BYTES)throw new RuntimeException('حجم بسته از حد مجاز بیشتر است.');
    $tmp=$dir.DIRECTORY_SEPARATOR.'.'.basename($path).'.tmp.'.bin2hex(random_bytes(12));
    $handle=@fopen($tmp,'x+b');
    if(!is_resource($handle))throw new RuntimeException('فایل موقت ساخته نشد.');
    $tempStat=null;
    try{
        $tempStat=fstat($handle);
        if(!is_array($tempStat)||(($tempStat['mode']&0170000)!==0100000))throw new RuntimeException('هویت فایل موقت معتبر نیست.');
        if(PHP_OS_FAMILY!=='Windows'&&(!@chmod($tmp,0600)||((@fileperms($tmp)&0777)!==0600)))throw new RuntimeException('مجوز فایل موقت خصوصی تنظیم نشد.');
        $offset=0;
        while($offset<$length){
            $written=fwrite($handle,substr($json,$offset));
            if(!is_int($written)||$written<1)throw new RuntimeException('ذخیره فایل کامل نشد.');
            $offset+=$written;
        }
        if(!fflush($handle)||(function_exists('fsync')&&!@fsync($handle)))throw new RuntimeException('همگام‌سازی فایل JSON ناموفق بود.');
        $afterWrite=fstat($handle);
        clearstatcache(true,$tmp);
        $tempPath=@lstat($tmp);
        if(!is_array($afterWrite)||!is_array($tempPath)||(($afterWrite['mode']&0170000)!==0100000)||(($tempPath['mode']&0170000)!==0100000)||($afterWrite['dev']??null)!==($tempStat['dev']??null)||($afterWrite['ino']??null)!==($tempStat['ino']??null)||($tempPath['dev']??null)!==($tempStat['dev']??null)||($tempPath['ino']??null)!==($tempStat['ino']??null)||($afterWrite['size']??null)!==$length||($tempPath['size']??null)!==$length)throw new RuntimeException('تأیید هویت یا کامل‌بودن فایل JSON ناموفق بود.');
        if(PHP_OS_FAMILY!=='Windows'&&((@fileperms($tmp)&0777)!==0600))throw new RuntimeException('مجوز فایل موقت خصوصی معتبر نیست.');
    }catch(Throwable $e){
        fclose($handle);
        clearstatcache(true,$tmp);
        $current=@lstat($tmp);
        if(is_array($current)&&is_array($tempStat)&&($current['dev']??null)===($tempStat['dev']??null)&&($current['ino']??null)===($tempStat['ino']??null))@unlink($tmp);
        throw $e;
    }
    fclose($handle);
    clearstatcache(true,$path);
    $targetNow=@lstat($path);
    if(($targetBefore===false&&$targetNow!==false)||($targetBefore!==false&&(!is_array($targetNow)||is_link($path)||($targetNow['dev']??null)!==($targetBefore['dev']??null)||($targetNow['ino']??null)!==($targetBefore['ino']??null)))) {
        clearstatcache(true,$tmp);$current=@lstat($tmp);
        if(is_array($current)&&is_array($tempStat)&&($current['dev']??null)===($tempStat['dev']??null)&&($current['ino']??null)===($tempStat['ino']??null))@unlink($tmp);
        throw new RuntimeException('فایل مقصد هنگام ذخیره تغییر کرده است.');
    }
    if(!@rename($tmp,$path)){
        clearstatcache(true,$tmp);$current=@lstat($tmp);
        if(is_array($current)&&is_array($tempStat)&&($current['dev']??null)===($tempStat['dev']??null)&&($current['ino']??null)===($tempStat['ino']??null))@unlink($tmp);
        throw new RuntimeException('ذخیره اتمیک فایل ناموفق بود.');
    }
    clearstatcache(true,$path);
    $final=@lstat($path);
    if(!is_array($final)||is_link($path)||(($final['mode']&0170000)!==0100000)||($final['dev']??null)!==($tempStat['dev']??null)||($final['ino']??null)!==($tempStat['ino']??null)||($final['size']??null)!==$length)throw new RuntimeException('تأیید نهایی فایل JSON ناموفق بود.');
    if(PHP_OS_FAMILY!=='Windows'){
        if(!@chmod($path,0600))throw new RuntimeException('مجوز فایل JSON خصوصی تنظیم نشد.');
        clearstatcache(true,$path);
        $secured=@lstat($path);
        $permissions=@fileperms($path);
        if(!is_array($secured)||is_link($path)||(($secured['mode']&0170000)!==0100000)
            ||($secured['dev']??null)!==($tempStat['dev']??null)||($secured['ino']??null)!==($tempStat['ino']??null)
            ||($secured['size']??null)!==$length||!is_int($permissions)||(($permissions&0777)!==0600)){
            throw new RuntimeException('تأیید نهایی هویت، اندازه یا مجوز فایل JSON خصوصی ناموفق بود.');
        }
    }
}
function google_reports_open_private_lock(string $path) {
    $directory=dirname($path);
    clearstatcache(true,$directory);
    $directoryStat=@lstat($directory);
    if(!is_array($directoryStat)||(($directoryStat['mode']&0170000)!==0040000)||is_link($directory))throw new RuntimeException('پوشه قفل خصوصی معتبر نیست.');
    clearstatcache(true,$path);
    $before=@lstat($path);
    if($before===false){
        if(file_exists($path)||is_link($path))throw new RuntimeException('وضعیت فایل قفل قابل بررسی نیست.');
        $handle=@fopen($path,'x+b');
    }else{
        if((($before['mode']&0170000)!==0100000)||is_link($path))throw new RuntimeException('فایل قفل خصوصی معتبر نیست.');
        $handle=@fopen($path,'r+b');
    }
    if(!is_resource($handle))throw new RuntimeException('فایل قفل خصوصی باز نشد.');
    $opened=@fstat($handle);
    clearstatcache(true,$path);
    $after=@lstat($path);
    if(!is_array($opened)||!is_array($after)||(($opened['mode']&0170000)!==0100000)||(($after['mode']&0170000)!==0100000)||is_link($path)
        ||($opened['dev']??null)!==($after['dev']??null)||($opened['ino']??null)!==($after['ino']??null)
        ||($before!==false&&(($before['dev']??null)!==($opened['dev']??null)||($before['ino']??null)!==($opened['ino']??null)))){
        fclose($handle);
        throw new RuntimeException('هویت فایل قفل خصوصی معتبر نیست.');
    }
    if(PHP_OS_FAMILY!=='Windows'&&(!@chmod($path,0600)||((@fileperms($path)&0777)!==0600))){
        fclose($handle);
        throw new RuntimeException('مجوز فایل قفل خصوصی معتبر نیست.');
    }
    return $handle;
}

function google_reports_key(): string {
    $path=google_reports_root().'/secret.key';
    $lockPath=$path.'.lock';
    if(is_link($path))throw new RuntimeException('کلید رمزنگاری معتبر نیست.');
    $lock=google_reports_open_private_lock($lockPath);
    if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('قفل کلید رمزنگاری در دسترس نیست.');}
    try {
        clearstatcache(true,$path);
        $existing=@lstat($path);
        if($existing===false){
            if(file_exists($path)||is_link($path))throw new RuntimeException('وضعیت فایل کلید قابل بررسی نیست.');
            $create=@fopen($path,'x+b');
            if(!is_resource($create))throw new RuntimeException('ساخت کلید رمزنگاری ناموفق بود.');
            $createdStat=null;
            try {
                $createdStat=fstat($create);
                clearstatcache(true,$path);
                $createdPath=@lstat($path);
                if(!is_array($createdStat)||!is_array($createdPath)||(($createdStat['mode']&0170000)!==0100000)||(($createdPath['mode']&0170000)!==0100000)||($createdStat['dev']??null)!==($createdPath['dev']??null)||($createdStat['ino']??null)!==($createdPath['ino']??null)||is_link($path))throw new RuntimeException('هویت فایل کلید رمزنگاری معتبر نیست.');
                if(PHP_OS_FAMILY!=='Windows'&&(!@chmod($path,0600)||((@fileperms($path)&0777)!==0600)))throw new RuntimeException('مجوز کلید خصوصی تنظیم نشد.');
                $key=random_bytes(32);
                $offset=0;
                while($offset<32){
                    $written=fwrite($create,substr($key,$offset));
                    if(!is_int($written)||$written<1)throw new RuntimeException('ذخیره کلید رمزنگاری ناموفق بود.');
                    $offset+=$written;
                }
                if(!fflush($create)||(function_exists('fsync')&&!@fsync($create)))throw new RuntimeException('همگام‌سازی کلید رمزنگاری ناموفق بود.');
                $afterWrite=fstat($create);
                clearstatcache(true,$path);
                $afterPath=@lstat($path);
                if(!is_array($afterWrite)||!is_array($afterPath)||($afterWrite['dev']??null)!==($createdStat['dev']??null)||($afterWrite['ino']??null)!==($createdStat['ino']??null)||($afterPath['dev']??null)!==($createdStat['dev']??null)||($afterPath['ino']??null)!==($createdStat['ino']??null)||($afterWrite['size']??null)!==32||($afterPath['size']??null)!==32||is_link($path))throw new RuntimeException('تأیید فایل کلید رمزنگاری ناموفق بود.');
                if(PHP_OS_FAMILY!=='Windows'&&((@fileperms($path)&0777)!==0600))throw new RuntimeException('مجوز کلید خصوصی معتبر نیست.');
            } catch(Throwable $error) {
                fclose($create);
                clearstatcache(true,$path);
                $current=@lstat($path);
                if(is_array($current)&&is_array($createdStat)&&($current['dev']??null)===($createdStat['dev']??null)&&($current['ino']??null)===($createdStat['ino']??null))@unlink($path);
                throw $error;
            }
            fclose($create);
        }
        $handle=@fopen($path,'rb');
        if(!is_resource($handle))throw new RuntimeException('خواندن کلید رمزنگاری ناموفق بود.');
        try {
            $before=@fstat($handle);
            clearstatcache(true,$path);
            $pathStat=@lstat($path);
            if(!is_array($before)||!is_array($pathStat)||is_link($path)||(($before['mode']&0170000)!==0100000)||(($pathStat['mode']&0170000)!==0100000)||($before['size']??null)!==32||($before['dev']??null)!==($pathStat['dev']??null)||($before['ino']??null)!==($pathStat['ino']??null)||($before['mtime']??null)!==($pathStat['mtime']??null)||($before['ctime']??null)!==($pathStat['ctime']??null))throw new RuntimeException('فایل کلید رمزنگاری معتبر نیست.');
            $key=stream_get_contents($handle,33);
            $after=@fstat($handle);
            clearstatcache(true,$path);
            $pathAfter=@lstat($path);
            if(!is_string($key)||strlen($key)!==32||!is_array($after)||!is_array($pathAfter)||($after['dev']??null)!==($before['dev']??null)||($after['ino']??null)!==($before['ino']??null)||($pathAfter['dev']??null)!==($before['dev']??null)||($pathAfter['ino']??null)!==($before['ino']??null)||($after['size']??null)!==32||($pathAfter['size']??null)!==32||($after['mtime']??null)!==($before['mtime']??null)||($after['ctime']??null)!==($before['ctime']??null)||($pathAfter['mtime']??null)!==($before['mtime']??null)||($pathAfter['ctime']??null)!==($before['ctime']??null)||is_link($path))throw new RuntimeException('فایل کلید هنگام خواندن تغییر کرد.');
            if(PHP_OS_FAMILY!=='Windows'&&(!@chmod($path,0600)||((@fileperms($path)&0777)!==0600)))throw new RuntimeException('مجوز کلید خصوصی معتبر نیست.');
            return $key;
        } finally {
            fclose($handle);
        }
    } finally {
        flock($lock,LOCK_UN);
        fclose($lock);
    }
}
function google_reports_encrypt(string $plain): array {
    if ($plain === '') return [];
    $iv = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', google_reports_key(), OPENSSL_RAW_DATA, $iv, $tag, 'google-reports-v1', 16);
    if (!is_string($cipher)) throw new RuntimeException('رمزنگاری اطلاعات محرمانه ناموفق بود.');
    return ['iv'=>base64_encode($iv), 'tag'=>base64_encode($tag), 'value'=>base64_encode($cipher)];
}
function google_reports_decrypt(array $box): string {
    if (empty($box['value'])) return '';
    $iv = base64_decode((string)($box['iv']??''), true); $tag = base64_decode((string)($box['tag']??''), true); $cipher = base64_decode((string)$box['value'], true);
    if (!is_string($iv) || strlen($iv)!==12 || !is_string($tag) || strlen($tag)!==16 || !is_string($cipher)) throw new RuntimeException('اطلاعات رمزنگاری‌شده معتبر نیست.');
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', google_reports_key(), OPENSSL_RAW_DATA, $iv, $tag, 'google-reports-v1');
    if (!is_string($plain)) throw new RuntimeException('رمزگشایی اطلاعات محرمانه ناموفق بود.');
    return $plain;
}
function google_reports_redirect_uri_is_valid(string $redirectUri): bool {
    $redirectUri = trim(html_entity_decode($redirectUri, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($redirectUri === '' || strlen($redirectUri) > 2048 || preg_match('/[\\x00-\\x20\\x7f]/', $redirectUri)) return false;
    $parts = parse_url($redirectUri);
    if (!is_array($parts)
        || !is_string($parts['host'] ?? null)
        || $parts['host'] === ''
        || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['fragment'])
        || !in_array((string)($parts['path'] ?? ''), [CMS_BASE_PATH.'/admin/modules.php'], true)) return false;
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = strtolower((string)$parts['host']);
    $isLocalhost = $host === 'localhost';
    if (($isLocalhost && $scheme !== 'http' && $scheme !== 'https')
        || (!$isLocalhost && $scheme !== 'https')) return false;
    if (!$isLocalhost && (filter_var($host, FILTER_VALIDATE_IP) !== false || !str_contains($host, '.') || str_ends_with($host, '.local')
        || preg_match('/\\A(?=.{1,253}\\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\z/D', $host) !== 1)) return false;
    $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
    if ($port < 1 || $port > 65535) return false;
    parse_str((string)($parts['query'] ?? ''), $query);
    return is_array($query)
        && ($query['module'] ?? null) === 'google_reports'
        && ($query['oauth_callback'] ?? null) === '1';
}
function google_reports_expected_redirect_uri(string $siteUrl): string {
    $parts = parse_url($siteUrl);
    if (!is_array($parts)
        || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || !is_string($parts['host'] ?? null)
        || $parts['host'] === ''
        || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])
        || !in_array((string) ($parts['path'] ?? ''), ['', '/'], true)) {
        return '';
    }
    $host = strtolower((string) $parts['host']);
    if (filter_var($host, FILTER_VALIDATE_IP) !== false
        || !str_contains($host, '.')
        || $host === 'localhost'
        || str_ends_with($host, '.localhost')
        || str_ends_with($host, '.local')
        || preg_match('/\\A(?=.{1,253}\\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\z/D', $host) !== 1) {
        return '';
    }
    $port = isset($parts['port']) ? (int) $parts['port'] : 443;
    if ($port < 1 || $port > 65535) return '';
    $origin = 'https://' . $host . ($port !== 443 ? ':' . $port : '');
    return $origin . CMS_BASE_PATH . '/admin/modules.php?module=google_reports&oauth_callback=1';
}
function google_reports_config_path(): string { return google_reports_root().'/config.json'; }
function google_reports_config_migrate_legacy_unlocked(array $config): array {
    $legacyToken = google_reports_decrypt(is_array($config['github_token'] ?? null) ? $config['github_token'] : []);
    if ($legacyToken !== '') cms_github_import_legacy_token($legacyToken);
    // Repository and branch are now fixed centrally; discard obsolete module-local copies.
    unset($config['github_token'], $config['repository'], $config['branch']);
    google_reports_json_write(google_reports_config_path(), $config);
    return $config;
}
function google_reports_config(): array {
    $config = google_reports_json_read(google_reports_config_path(), ['schema'=>1]);
    $legacyFieldsPresent = array_key_exists('github_token',$config) || array_key_exists('repository',$config) || array_key_exists('branch',$config);
    if($legacyFieldsPresent) {
        $lock=google_reports_open_private_lock(google_reports_root().'/config.lock');
        if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('قفل تنظیمات Google Reports در دسترس نیست.');}
        try {
            // Re-read after acquiring the lock so concurrent settings/token writes
            // cannot be replaced with the stale snapshot observed before locking.
            $config=google_reports_json_read(google_reports_config_path(), ['schema'=>1]);
            if(array_key_exists('github_token',$config) || array_key_exists('repository',$config) || array_key_exists('branch',$config)) {
                $config=google_reports_config_migrate_legacy_unlocked($config);
            }
        } finally {flock($lock,LOCK_UN);fclose($lock);}
    }
    $currentRedirect = CMS_BASE_PATH . '/admin/module.php';
    $legacyRedirect = CMS_BASE_PATH . '/admin/modules.php';
    $storedRedirect = is_string($config['redirect_uri'] ?? null) ? $config['redirect_uri'] : '';
    if ($storedRedirect !== '' && str_contains($storedRedirect, $currentRedirect)) {
        $migratedRedirect = str_replace($currentRedirect, $legacyRedirect, $storedRedirect);
        google_reports_config_update(static function (array $current) use ($migratedRedirect): array {
            $current['redirect_uri'] = $migratedRedirect;
            return $current;
        });
        $config['redirect_uri'] = $migratedRedirect;
    }
    $config['oauth_client_secret'] = google_reports_decrypt(is_array($config['oauth_client_secret'] ?? null) ? $config['oauth_client_secret'] : []);
    return $config;
}
function google_reports_config_update(callable $mutator): array {
    $lock=google_reports_open_private_lock(google_reports_root().'/config.lock');
    if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('قفل تنظیمات Google Reports در دسترس نیست.');}
    try{
        $current=google_reports_json_read(google_reports_config_path(),['schema'=>1]);
        if(array_key_exists('github_token',$current)||array_key_exists('repository',$current)||array_key_exists('branch',$current)){
            $current=google_reports_config_migrate_legacy_unlocked($current);
        }
        $updated=$mutator($current);
        if(!is_array($updated))throw new RuntimeException('نتیجه به‌روزرسانی تنظیمات معتبر نیست.');
        unset($updated['github_token'],$updated['repository'],$updated['branch']);
        google_reports_json_write(google_reports_config_path(),$updated);
        return $updated;
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function google_reports_config_save_unlocked(array $input): array {
    // The caller holds config.lock; migrate legacy fields from a fresh read without reacquiring it.
    $legacyConfig=google_reports_json_read(google_reports_config_path(),['schema'=>1]);
    if(array_key_exists('github_token',$legacyConfig)||array_key_exists('repository',$legacyConfig)||array_key_exists('branch',$legacyConfig))google_reports_config_migrate_legacy_unlocked($legacyConfig);
    foreach (['oauth_client_id','redirect_uri','oauth_client_secret','site_url'] as $field) {
        if (array_key_exists($field,$input) && !is_string($input[$field])) {
            throw new InvalidArgumentException('یکی از مقادیر تنظیمات معتبر نیست.');
        }
    }

    $old = google_reports_json_read(google_reports_config_path(), ['schema'=>1]);
    $clientId = trim((string)(array_key_exists('oauth_client_id',$input)?$input['oauth_client_id']:($old['oauth_client_id']??'')));
    $redirectUriWasProvided = array_key_exists('redirect_uri',$input);
    $redirectUri = trim((string)($redirectUriWasProvided?$input['redirect_uri']:($old['redirect_uri']??'')));
    $siteUrl = trim((string)(array_key_exists('site_url',$input)?$input['site_url']:($old['site_url']??'')));
    $propertyType = trim((string)(array_key_exists('gsc_property_type',$input)?$input['gsc_property_type']:($old['gsc_property_type']??'url-prefix')));
    $siteConfigurationChanged = false;
    $googleEmail = trim((string)(array_key_exists('google_email',$input)?$input['google_email']:($old['google_email']??'')));
    $secret = trim((string)($input['oauth_client_secret']??''));

    if ($siteUrl!=='') {
        // Domain properties use a bare domain; URL-prefix properties use one HTTPS URL.
        $siteUrl = preg_replace('~https?://~i', '', $siteUrl) ?? $siteUrl;
        $siteUrl = trim($siteUrl, " \\t\\n\\r\\0\\x0B/");
        if ($propertyType === 'domain') {
            if (str_contains($siteUrl, '/') || str_contains($siteUrl, ':')) {
                throw new InvalidArgumentException('برای مالکیت Domain فقط نام دامنه را وارد کنید؛ نمونه: akampack.com');
            }
        } else {
            $siteUrl = 'https://' . $siteUrl;
        }
        $siteParts=parse_url($propertyType === 'domain' ? 'https://' . $siteUrl : $siteUrl);
        if(!is_array($siteParts)||!in_array(strtolower((string)($siteParts['scheme']??'')),['http','https'],true)||empty($siteParts['host'])||isset($siteParts['user'])||isset($siteParts['pass'])||isset($siteParts['query'])||isset($siteParts['fragment'])||filter_var('https://'.(string)($siteParts['host']??''),FILTER_VALIDATE_URL)===false) throw new InvalidArgumentException('آدرس سایت معتبر نیست؛ نمونه: akampack.com');
    }
    if(!in_array($propertyType,['domain','url-prefix'],true)) throw new InvalidArgumentException('نوع مالکیت Search Console معتبر نیست.');
    if($siteUrl!==''&&$propertyType==='url-prefix'&&!str_ends_with($siteUrl,'/')) $siteUrl.='/';
    $siteConfigurationChanged = $siteUrl !== trim((string)($old['site_url']??'')) || $propertyType !== (string)($old['gsc_property_type']??'url-prefix');
    if($googleEmail!==''&&!filter_var($googleEmail,FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('ایمیل حساب گوگل معتبر نیست.');
    if ($clientId!=='' && (strlen($clientId)>512 || !preg_match('/\\A[0-9]+-[a-zA-Z0-9-]+\\.apps\\.googleusercontent\\.com\\z/D',$clientId))) {
        throw new InvalidArgumentException('شناسه OAuth گوگل معتبر نیست.');
    }
    $redirectSiteUrl = preg_match('~\\Ahttps?://~i', $siteUrl) === 1 ? $siteUrl : ($siteUrl !== '' ? 'https://' . $siteUrl : '');
    $redirect = $redirectSiteUrl !== '' ? google_reports_expected_redirect_uri($redirectSiteUrl) : '';
    if ($redirect !== '') {
        if ($redirectUriWasProvided && $redirectUri !== '' && !hash_equals($redirectUri, $redirect)) {
            throw new InvalidArgumentException('نشانی بازگشت OAuth باید از نشانی اصلی سایت ساخته شود.');
        }
        $redirectUri = $redirect;
    }
    if ($redirectUri!=='' && !google_reports_redirect_uri_is_valid($redirectUri)) {
        throw new InvalidArgumentException('Authorized Redirect URI باید نشانی معتبر همین مسیر بازگشت گوگل باشد؛ برای localhost استفاده از HTTP مجاز است.');
    }
    if (strlen($secret)>4096) {
        throw new InvalidArgumentException('یکی از کلیدهای محرمانه بیش از حد مجاز است.');
    }

    // Preserve OAuth tokens, selected sources, and schedule state when saving settings.
    $saved = $old;
    $saved['schema'] = 1;
    $saved['oauth_client_id'] = $clientId;
    $saved['site_url'] = $siteUrl;
    $saved['gsc_property_type'] = $propertyType;
    $saved['google_email'] = $googleEmail;
    $saved['redirect_uri'] = $redirectUri;
    $saved['oauth_client_secret'] = is_array($old['oauth_client_secret']??null) ? $old['oauth_client_secret'] : [];
    unset($saved['github_token'], $saved['repository'], $saved['branch']);

    $oldClientId = (string)($old['oauth_client_id']??'');
    $oldSecret = google_reports_decrypt($saved['oauth_client_secret']);
    $credentialsChanged = $clientId !== $oldClientId || ($secret !== '' && !hash_equals($oldSecret,$secret));

    if ($credentialsChanged || $clientId === '') {
        foreach (['access_token','refresh_token','token_expires_at','google_connected_at','selected_ga4_property','selected_gsc_site','property_discovery_error','ga4_properties','gsc_sites','ga4_properties_error','gsc_sites_error','properties_checked_at','ga4_properties_checked_at','gsc_sites_checked_at','ga4_discovery_status','gsc_discovery_status'] as $key) {
            unset($saved[$key]);
        }
        if ($clientId === '' || $secret === '') {
            $saved['oauth_client_secret'] = [];
        }
    }
    if ($siteConfigurationChanged) {
        foreach (['selected_gsc_site','gsc_sites','gsc_discovery_status','gsc_sites_checked_at','gsc_sites_error'] as $key) unset($saved[$key]);
    }

    if ($secret !== '') {
        $saved['oauth_client_secret'] = google_reports_encrypt($secret);
    }
    $saved['updated_at'] = gmdate(DATE_ATOM);
    google_reports_json_write(google_reports_config_path(),$saved);
    return google_reports_config();
}
function google_reports_config_save(array $input): array {
    $lock=google_reports_open_private_lock(google_reports_root().'/config.lock');
    if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('قفل تنظیمات Google Reports در دسترس نیست.');}
    try{return google_reports_config_save_unlocked($input);}
    finally{flock($lock,LOCK_UN);fclose($lock);}
}
function google_reports_jalali_date_from_gregorian(mixed $value): string {
    if (!is_string($value) || preg_match('/\\A([0-9]{4})-([0-9]{2})-([0-9]{2})\\z/D', $value, $matches) !== 1) return '';
    try {
        [$year, $month, $day] = cms_content_admin_gregorian_to_jalali((int)$matches[1], (int)$matches[2], (int)$matches[3]);
        return strtr(sprintf('%04d/%02d/%02d', $year, $month, $day), ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    } catch (Throwable) { return ''; }
}
function google_reports_jalali_date_to_gregorian(mixed $value): string {
    if (!is_string($value) || strlen($value) > 40 || preg_match('//u', $value) !== 1) throw new InvalidArgumentException('تاریخ شروع شمسی معتبر نیست.');
    $digits = strtr(trim($value), ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    if (preg_match('/\\A([0-9]{4})\\/([0-9]{2})\\/([0-9]{2})\\z/D', $digits, $matches) !== 1) throw new InvalidArgumentException('تاریخ شروع را به شکل سال/ماه/روز شمسی وارد کنید.');
    [$year, $month, $day] = cms_content_admin_jalali_to_gregorian((int)$matches[1], (int)$matches[2], (int)$matches[3]);
    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}
function google_reports_schedule_path(): string { return google_reports_root().'/schedule.json'; }
function google_reports_schedule_timestamp_is_valid(string $value): bool {
    if($value==='')return true;
    if(preg_match('/\\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-][0-9]{2}:[0-9]{2})\\z/D',$value)!==1)return false;
    try{$date=new DateTimeImmutable($value);$errors=DateTimeImmutable::getLastErrors();}
    catch(Throwable){return false;}
    if(is_array($errors)&&($errors['warning_count']>0||$errors['error_count']>0))return false;
    $normalized=str_ends_with($value,'Z')?substr($value,0,-1).'+00:00':$value;
    return $date->format('Y-m-d\\TH:i:sP')===$normalized;
}
function google_reports_schedule(): array {
    $zone=new DateTimeZone('Asia/Tehran');
    $defaults=['schema'=>1,'enabled'=>false,'interval_days'=>30,'report_days'=>60,'start_date'=>(new DateTimeImmutable('now',$zone))->format('Y-m-d'),'last_run_at'=>'','next_run_at'=>''];
    $schedule=array_replace($defaults,google_reports_json_read(google_reports_schedule_path(),$defaults));
    if(($schedule['schema']??null)!==1)throw new RuntimeException('نسخه تنظیمات زمان‌بندی گزارش معتبر نیست.');
    $enabled=$schedule['enabled']??false;
    if(!in_array($enabled,[true,false,1,0,'1','0'],true))throw new RuntimeException('وضعیت زمان‌بندی گزارش معتبر نیست.');
    $schedule['enabled']=in_array($enabled,[true,1,'1'],true);
    $interval=filter_var($schedule['interval_days']??null,FILTER_VALIDATE_INT);
    $reportDays=filter_var($schedule['report_days']??null,FILTER_VALIDATE_INT);
    if(!is_int($interval)||$interval<1||$interval>90||!is_int($reportDays)||$reportDays<1||$reportDays>90)throw new RuntimeException('فاصله اجرا یا بازه گزارش در تنظیمات ذخیره‌شده معتبر نیست.');
    $schedule['interval_days']=$interval;
    $schedule['report_days']=$reportDays;
    $start=$schedule['start_date']??null;
    if(!is_string($start)||preg_match('/\\A[0-9]{4}-[0-9]{2}-[0-9]{2}\\z/D',$start)!==1)throw new RuntimeException('تاریخ شروع گزارش معتبر نیست.');
    $startDate=DateTimeImmutable::createFromFormat('!Y-m-d',$start,$zone);$startErrors=DateTimeImmutable::getLastErrors();
    if(!$startDate||($startErrors!==false&&($startErrors['warning_count']>0||$startErrors['error_count']>0))||$startDate->format('Y-m-d')!==$start)throw new RuntimeException('تاریخ شروع گزارش معتبر نیست.');
    foreach(['last_run_at','next_run_at'] as $field){
        if(!is_string($schedule[$field]??null)||!google_reports_schedule_timestamp_is_valid($schedule[$field]))throw new RuntimeException('زمان ذخیره‌شده زمان‌بندی گزارش معتبر نیست.');
    }
    unset($schedule['timezone']);
    return google_reports_schedule_validate_candidate($schedule);
}
function google_reports_schedule_validate_candidate(array $schedule): array {
    $allowed=['schema','enabled','interval_days','report_days','start_date','last_run_at','next_run_at','updated_at','last_request_id','last_error_class','last_failed_at'];
    if(array_diff(array_keys($schedule),$allowed))throw new RuntimeException('فیلد ناشناخته در زمان‌بندی جدید وجود دارد.');
    if(($schedule['schema']??null)!==1||!is_bool($schedule['enabled']??null))throw new RuntimeException('ساختار زمان‌بندی جدید معتبر نیست.');
    foreach(['interval_days'=>[1,90],'report_days'=>[1,90]] as $field=>$bounds){
        $value=$schedule[$field]??null;
        if(!is_int($value)||$value<$bounds[0]||$value>$bounds[1])throw new RuntimeException('محدوده یکی از مقادیر زمان‌بندی جدید معتبر نیست.');
    }
    $start=$schedule['start_date']??null;
    if(!is_string($start)||preg_match('/\\A[0-9]{4}-[0-9]{2}-[0-9]{2}\\z/D',$start)!==1)throw new RuntimeException('تاریخ شروع زمان‌بندی جدید معتبر نیست.');
    $zone=new DateTimeZone('Asia/Tehran');
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$start,$zone);$errors=DateTimeImmutable::getLastErrors();
    if(!$date||($errors!==false&&($errors['warning_count']>0||$errors['error_count']>0))||$date->format('Y-m-d')!==$start)throw new RuntimeException('تاریخ شروع زمان‌بندی جدید معتبر نیست.');
    foreach(['last_run_at','next_run_at'] as $field){
        if(!is_string($schedule[$field]??null)||!google_reports_schedule_timestamp_is_valid($schedule[$field]))throw new RuntimeException('زمان اجرای زمان‌بندی جدید معتبر نیست.');
    }
    foreach(['updated_at','last_failed_at'] as $field){
        if(array_key_exists($field,$schedule)&&(!is_string($schedule[$field])||!google_reports_schedule_timestamp_is_valid($schedule[$field])||$schedule[$field]===''))throw new RuntimeException('زمان تکمیلی زمان‌بندی جدید معتبر نیست.');
    }
    if(array_key_exists('last_request_id',$schedule)&&(!is_string($schedule['last_request_id'])||($schedule['last_request_id']!==''&&preg_match('/\\A(?:google-reports-[1-5]|gr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8})\\z/D',$schedule['last_request_id'])!==1)))throw new RuntimeException('شناسه آخرین درخواست زمان‌بندی معتبر نیست.');
    if(array_key_exists('last_error_class',$schedule)&&(!is_string($schedule['last_error_class'])||strlen($schedule['last_error_class'])>512||preg_match('/\\A[A-Za-z_][A-Za-z0-9_\\\\]{0,511}\\z/D',$schedule['last_error_class'])!==1))throw new RuntimeException('نوع خطای زمان‌بندی معتبر نیست.');
    return $schedule;
}
function google_reports_schedule_update(callable $mutator): array {
    $lock=google_reports_open_private_lock(google_reports_root().'/schedule.lock');
    if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('قفل زمان‌بندی Google Reports در دسترس نیست.');}
    try{
        $current=google_reports_schedule();
        $updated=$mutator($current);
        if(!is_array($updated))throw new RuntimeException('نتیجه به‌روزرسانی زمان‌بندی معتبر نیست.');
        $updated=google_reports_schedule_validate_candidate($updated);
        google_reports_json_write(google_reports_schedule_path(),$updated);
        return $updated;
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function google_reports_schedule_save(array $input): array {
    foreach (['interval_days','report_days','start_date','enabled'] as $field) if (array_key_exists($field,$input) && !is_string($input[$field])) throw new InvalidArgumentException('یکی از مقادیر زمان‌بندی معتبر نیست.');
    $enabledRaw=$input['enabled']??'0';if(!in_array($enabledRaw,['0','1'],true))throw new InvalidArgumentException('وضعیت زمان‌بندی معتبر نیست.');$enabled=$enabledRaw==='1';
    $interval=filter_var($input['interval_days']??30,FILTER_VALIDATE_INT);
    $reportDays=filter_var($input['report_days']??60,FILTER_VALIDATE_INT);
    $start=google_reports_jalali_date_to_gregorian($input['start_date']??'');
    if(!is_int($interval)||$interval<1||$interval>90) throw new InvalidArgumentException('فاصله اجرای خودکار باید بین ۱ تا ۹۰ روز باشد.');
    if(!is_int($reportDays)||$reportDays<1||$reportDays>90) throw new InvalidArgumentException('بازه گزارش باید بین ۱ تا ۹۰ روز باشد.');
    $zone=new DateTimeZone('Asia/Tehran');
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$start,$zone);$errors=DateTimeImmutable::getLastErrors();
    if(!$date||($errors!==false&&($errors['warning_count']||$errors['error_count']))||$date->format('Y-m-d')!==$start)throw new InvalidArgumentException('تاریخ شروع معتبر نیست.');
    return google_reports_schedule_update(static function(array $old)use($enabled,$interval,$reportDays,$start,$date):array{
        $next=(string)($old['next_run_at']??'');
        if($next===''||$enabled!==!empty($old['enabled'])||$interval!==(int)($old['interval_days']??30)||$start!==(string)($old['start_date']??''))$next=$date->setTime(8,0)->format(DATE_ATOM);
        return ['schema'=>1,'enabled'=>$enabled,'interval_days'=>$interval,'report_days'=>$reportDays,'start_date'=>$start,'last_run_at'=>(string)($old['last_run_at']??''),'next_run_at'=>$next,'updated_at'=>gmdate(DATE_ATOM),'last_request_id'=>(string)($old['last_request_id']??'')];
    });
}
function google_reports_remote_order_directory(): string {
    return cms_order_chatgpt_remote_directory('google_reports', 'orders');
}
function google_reports_remote_delivery_directory(): string {
    return cms_order_chatgpt_remote_directory('google_reports', 'deliveries');
}
function google_reports_github_list_optional(string $path): array {
    try {
        return google_reports_github_list($path);
    } catch(CmsGitHubNotFoundException) {
        return [];
    }
}
function google_reports_github_request(string $method,string $path,array $payload=[]): array {
    return cms_github_workspace_request($method, $path, $payload);
}
function google_reports_github_list(string $path): array {
    $data=google_reports_github_request('GET',$path);
    return array_values(array_filter(is_array($data)?$data:[],static fn($v)=>is_array($v)&&($v['type']??'')==='file'));
}
function google_reports_github_read(string $path): array {
    $data=google_reports_github_request('GET',$path);
    if(!is_array($data)||!isset($data['content']))throw new RuntimeException('فایل GitHub قابل خواندن نیست.');
    $raw=base64_decode(str_replace("\n",'',(string)$data['content']),true);
    if(!is_string($raw)||strlen($raw)>GOOGLE_REPORTS_MAX_JSON_BYTES)throw new RuntimeException('محتوای فایل GitHub معتبر نیست.');
    $decoded=json_decode($raw,true);
    if(!is_array($decoded)||array_is_list($decoded))throw new RuntimeException('ساختار بسته GitHub معتبر نیست.');
    return $decoded;
}
function google_reports_github_write(string $path,array $data,string $message): array {
    $siteId=cms_order_chatgpt_site_id();
    if(preg_match('#\\Asites/'.preg_quote($siteId,'#').'/order-chatgpt/google_reports/(?:orders|status|deliveries|shared)/[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}\\.json\\z#D',$path)!==1
        ||($data['site_id']??null)!==$siteId||($data['module']??null)!=='google_reports')throw new InvalidArgumentException('ثبت فایل Google Reports فقط برای هویت نصب جاری مجاز است.');
    $existing=google_reports_github_request('GET',$path);
    if($existing!==[]){
        $current=google_reports_github_read($path);
        if(($current['site_id']??null)!==$siteId||($current['module']??null)!=='google_reports')throw new RuntimeException('فایل موجود Google Reports متعلق به نصب جاری نیست؛ بازنویسی متوقف شد.');
    }
    $json=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    if(strlen($json)>GOOGLE_REPORTS_MAX_JSON_BYTES)throw new RuntimeException('حجم بسته از حد مجاز بیشتر است.');
    $payload=['message'=>$message,'content'=>base64_encode($json)];
    if(isset($existing['sha']))$payload['sha']=$existing['sha'];
    return google_reports_github_request('PUT',$path,$payload);
}
/**
 * Resolve a manager-facing label without mutating the source value.
 * Dictionary keys may use their canonical spelling; matching is tolerant of
 * surrounding/repeated whitespace and ASCII letter casing.
 */
function google_reports_display_lookup(mixed $value,array $dictionary,string $fallback='preserve'):string {
    if(!is_scalar($value)||is_bool($value))return 'نامشخص';
    $text=trim((string)$value);
    if($text==='')return 'نامشخص';
    if(array_key_exists($text,$dictionary)&&is_string($dictionary[$text]))return $dictionary[$text];
    $normalized=preg_replace('/\\s+/u',' ',$text);
    if(!is_string($normalized))$normalized=$text;
    $normalized=strtolower(trim($normalized));
    foreach($dictionary as $key=>$label){
        if(!is_string($key)||!is_string($label))continue;
        $candidate=preg_replace('/\\s+/u',' ',trim($key));
        if(!is_string($candidate))$candidate=trim($key);
        if(strtolower($candidate)===$normalized)return $label;
    }
    return $fallback==='unknown'?'نامشخص':$text;
}

function google_reports_translations_path():string {
    return google_reports_root().'/translations.json';
}
function google_reports_translation_map():array {
    $stored=google_reports_json_read(google_reports_translations_path(),['schema_version'=>1,'pairs'=>[]]);
    $pairs=is_array($stored['pairs']??null)?$stored['pairs']:[];
    $map=[];
    foreach($pairs as $pair){
        if(!is_array($pair)||!is_string($pair['source']??null)||!is_string($pair['target']??null))continue;
        $source=trim($pair['source']);$target=trim($pair['target']);
        if($source===''||$target==='')continue;
        $map[$source]=$target;
    }
    return $map;
}
function google_reports_translations_save(string $encoded):array {
    if(strlen($encoded)>1048576)throw new InvalidArgumentException('حجم واژه‌نامه بیش از حد مجاز است.');
    try{$decoded=json_decode($encoded,true,16,JSON_THROW_ON_ERROR);}
    catch(Throwable){throw new InvalidArgumentException('ساختار واژه‌نامه ترجمه معتبر نیست.');}
    if(!is_array($decoded)||!array_is_list($decoded)||count($decoded)>500)throw new InvalidArgumentException('حداکثر ۵۰۰ ردیف ترجمه قابل ذخیره است.');
    $pairs=[];$seen=[];
    foreach($decoded as $index=>$pair){
        if(!is_array($pair)||!is_string($pair['source']??null)||!is_string($pair['target']??null))throw new InvalidArgumentException('ساختار ردیف '.($index+1).' معتبر نیست.');
        $source=trim($pair['source']);$target=trim($pair['target']);
        if($source===''&&$target==='')continue;
        if($source===''||$target==='')throw new InvalidArgumentException('در ردیف '.($index+1).' هر دو ستون لاتین و فارسی را کامل کنید.');
        if(strlen($source)>1200||strlen($target)>1200||preg_match('//u',$source)!==1||preg_match('//u',$target)!==1||preg_match('/[\\x00-\\x1F\\x7F]/u',$source)||preg_match('/[\\x00-\\x1F\\x7F]/u',$target))throw new InvalidArgumentException('متن ردیف '.($index+1).' معتبر یا کوتاه نیست.');
        $normalized=strtolower(preg_replace('/\\s+/u',' ',$source)??$source);
        if(isset($seen[$normalized]))throw new InvalidArgumentException('عبارت لاتین تکراری است: '.$source);
        $seen[$normalized]=true;$pairs[]=['source'=>$source,'target'=>$target];
    }
    $lock=google_reports_open_private_lock(google_reports_root().'/translations.lock');
    if(!flock($lock,LOCK_EX)){fclose($lock);throw new RuntimeException('قفل واژه‌نامه ترجمه در دسترس نیست.');}
    try{google_reports_json_write(google_reports_translations_path(),['schema_version'=>1,'pairs'=>$pairs,'updated_at'=>gmdate(DATE_ATOM)]);}
    finally{flock($lock,LOCK_UN);fclose($lock);}
    $map=[];foreach($pairs as $pair)$map[$pair['source']]=$pair['target'];
    return $map;
}
function google_reports_display_manual_translation(mixed $value,array $dictionary):?string {
    if(!is_scalar($value)||is_bool($value))return null;
    $text=trim((string)$value);
    if($text===''||is_numeric($text)||in_array(strtoupper($text),['LDPE','LLDPE'],true))return null;
    $normalized=strtolower(preg_replace('/\\s+/u',' ',$text)??$text);
    foreach($dictionary as $source=>$target){
        if(!is_string($source)||!is_string($target))continue;
        $candidate=strtolower(preg_replace('/\\s+/u',' ',trim($source))??trim($source));
        if($candidate===$normalized){
            $translated=$target;
            foreach(['LDPE','LLDPE'] as $protectedAbbreviation){
                if(preg_match('/(?<![A-Z0-9])'.preg_quote($protectedAbbreviation,'/').'(?![A-Z0-9])/i',$text)
                    &&!preg_match('/(?<![A-Z0-9])'.preg_quote($protectedAbbreviation,'/').'(?![A-Z0-9])/i',$translated)){
                    $translated=trim($translated.' '.$protectedAbbreviation);
                }
            }
            return $translated;
        }
    }
    return null;
}

function google_reports_city_name_map():array {
    return [
        'Tehran'=>'تهران','Mashhad'=>'مشهد','Isfahan'=>'اصفهان','Shiraz'=>'شیراز','Tabriz'=>'تبریز','Karaj'=>'کرج','Qom'=>'قم','Ahvaz'=>'اهواز','Urmia'=>'ارومیه','Kerman'=>'کرمان','Yazd'=>'یزد','Rasht'=>'رشت','Sari'=>'ساری','Babol'=>'بابل',
        'Berlin'=>'برلین','Munich'=>'مونیخ','Hamburg'=>'هامبورگ','Frankfurt'=>'فرانکفورت','Frankfurt am Main'=>'فرانکفورت آم ماین','Paris'=>'پاریس','Puteaux'=>'پوتو','Fleury-Merogis'=>'فلوری-مروژی','London'=>'لندن','New York'=>'نیویورک','Los Angeles'=>'لس‌آنجلس','Toronto'=>'تورنتو','Vancouver'=>'ونکوور','Secaucus'=>'سیکاکوس','Waukesha'=>'واکیشا','Reston'=>'رستون','Frisco'=>'فریسکو',
        'Istanbul'=>'استانبول','Dubai'=>'دبی','Abu Dhabi'=>'ابوظبی','Doha'=>'دوحه','Riyadh'=>'ریاض','Tokyo'=>'توکیو','Seoul'=>'سئول','Singapore'=>'سنگاپور','Barcelona'=>'بارسلونا','Madrid'=>'مادرید','Rome'=>'رم','Amsterdam'=>'آمستردام','Vienna'=>'وین','Zurich'=>'زوریخ','Stockholm'=>'استکهلم','Moscow'=>'مسکو','Baku'=>'باکو','Yerevan'=>'ایروان','Tbilisi'=>'تفلیس',
        'Beijing'=>'پکن','Weihai'=>'ویهای','Kashgar Prefecture'=>'ناحیه کاشغر','Harbin'=>'هاربین','Suzhou'=>'سوژو','Joutsa'=>'یوتسا','Samara'=>'سامارا','Tallahassee'=>'تالاهسی','Teresina'=>'ترزینا','Taganrog'=>'تاگانروگ','Santa Cruz De La Sierra'=>'سانتا کروس د لا سیرا','Formosa'=>'فورموسا','(not set)'=>'نامشخص'
    ];
}
function google_reports_device_label_map():array {
    return [
        'Windows'=>'ویندوز','Macintosh'=>'مک','macOS'=>'مک','Mac OS'=>'مک','Android'=>'اندروید','iOS'=>'آی‌او‌اس','iPhone'=>'آیفون','iPad'=>'آیپد','Linux'=>'لینوکس','Chrome OS'=>'کروم‌اواس','(not set)'=>'نامشخص',
        'Chrome'=>'کروم','Safari'=>'سافاری','Samsung Internet'=>'مرورگر سامسونگ','Firefox'=>'فایرفاکس','Edge'=>'اِج','Opera'=>'اپرا','Android Webview'=>'مرورگر داخلی اندروید','Safari (in-app)'=>'سافاری داخل برنامه','YaBrowser'=>'یاندکس'
    ];
}
function google_reports_channel_label_map():array {
    return [
        'Organic Search'=>'جستجوی طبیعی','Direct'=>'ورود مستقیم','Referral'=>'ورود از وب‌سایت‌ها','Organic Social'=>'شبکه‌های اجتماعی','Paid Search'=>'جستجوی پولی','Cross-network'=>'تبلیغات چندشبکه‌ای','Display'=>'تبلیغات نمایشی','Email'=>'ایمیل','Affiliates'=>'همکاری در فروش','Organic Shopping'=>'خرید طبیعی','Paid Social'=>'شبکه‌های اجتماعی پولی','Paid Video'=>'ویدئوی پولی','Organic Video'=>'ویدئوی طبیعی','SMS'=>'پیامک','Audio'=>'تبلیغات صوتی','Mobile Push Notifications'=>'اعلان‌های موبایل','Unassigned'=>'منبع نامشخص','AI Assistant'=>'ابزارهای هوش مصنوعی','(not set)'=>'منبع نامشخص'
    ];
}
function google_reports_search_query_map():array {
    return [
        'stretch film supplier near me'=>'تأمین‌کننده فیلم استرچ در نزدیکی من',
        'stretch film'=>'فیلم استرچ','stretch film supplier'=>'تأمین‌کننده فیلم استرچ',
        'stretch film suppliers'=>'تأمین‌کنندگان فیلم استرچ','stretch film manufacturer'=>'تولیدکننده فیلم استرچ',
        'stretch film manufacturers'=>'تولیدکنندگان فیلم استرچ',
        'stretch film price'=>'قیمت فیلم استرچ','stretch film roll'=>'رول فیلم استرچ','stretch film near me'=>'فیلم استرچ در نزدیکی من',
        'industrial stretch film'=>'فیلم استرچ صنعتی','pallet stretch film'=>'فیلم استرچ پالت‌بندی',
        'hand stretch film'=>'فیلم استرچ دستی','machine stretch film'=>'فیلم استرچ ماشینی',
        'shrink film'=>'فیلم شرینک','shrink film supplier'=>'تأمین‌کننده فیلم شرینک',
        'shrink film manufacturer'=>'تولیدکننده فیلم شرینک','shrink wrap film'=>'فیلم شرینک بسته‌بندی',
        'polyethylene film'=>'فیلم پلی‌اتیلن','polyethylene film manufacturer'=>'تولیدکننده فیلم پلی‌اتیلن',
        'silage stretch film'=>'فیلم استرچ سیلاژ','silage film supplier'=>'تأمین‌کننده فیلم سیلاژ',
        'stretch wrap'=>'فیلم بسته‌بندی استرچ','plastic packaging'=>'بسته‌بندی پلاستیکی','packaging film'=>'فیلم بسته‌بندی',
        'lldpe stretch film'=>'فیلم استرچ LLDPE','ldpe stretch film'=>'فیلم استرچ LDPE',
        'lldpe film'=>'فیلم LLDPE','ldpe film'=>'فیلم LDPE','ldpe'=>'LDPE','lldpe'=>'LLDPE'
    ];
}
function google_reports_display_search_query(mixed $value):string {
    return google_reports_display_lookup($value,google_reports_search_query_map());
}
function google_reports_display_city_name(mixed $value):string {
    return google_reports_display_lookup($value,google_reports_city_name_map());
}
function google_reports_display_source_label(mixed $value,array $manualTranslations=[]):string {
    if(!is_scalar($value)||is_bool($value))return 'منبع نامشخص';
    $raw=trim((string)$value);
    if($raw==='')return 'منبع نامشخص';
    $manual=google_reports_display_manual_translation($raw,$manualTranslations);
    if($manual!==null)return $manual;
    $parts=preg_split('/\\s*\\/\\s*/u',$raw,2);
    $source=trim((string)($parts[0]??$raw));
    $sourceHost=strtolower((string)(parse_url(str_contains($source,'://')?$source:'https://'.$source,PHP_URL_HOST)?:$source));
    $sourceHost=preg_replace('/^www\\./i','',$sourceHost)??$sourceHost;
    foreach(array_unique([$source,$sourceHost,'www.'.$sourceHost]) as $candidate){
        $manual=google_reports_display_manual_translation($candidate,$manualTranslations);
        if($manual!==null)return $manual;
    }
    $key=strtolower(preg_replace('/\\s+/u',' ',$raw)??$raw);
    $labels=[
        '(direct) / (none)'=>'ورود مستقیم','direct / (none)'=>'ورود مستقیم','(direct) / none'=>'ورود مستقیم',
        'google / organic'=>'گوگل','google / cpc'=>'تبلیغات گوگل','google / referral'=>'گوگل',
        'bing / organic'=>'بینگ','yandex / organic'=>'یاندکس','yandex.ru / referral'=>'یاندکس',
        'e-estekhdam.com / referral'=>'سایت ای‌استخدام','l.wl.co / referral'=>'لینک کوتاه خارجی',
        'ig / social'=>'اینستاگرام','instagram / social'=>'اینستاگرام','instagram.com / referral'=>'اینستاگرام',
        'alikave.ir / referral'=>'سایت آلیکَوه','chatgpt.com / ai-assistant'=>'چت‌جی‌پی‌تی',
        't.co / referral'=>'ایکس','twitter / social'=>'ایکس','twitter.com / referral'=>'ایکس','x / social'=>'ایکس','x.com / referral'=>'ایکس',
        '(not set)'=>'منبع نامشخص','(not set) / (not set)'=>'منبع نامشخص'
    ];
    if(isset($labels[$key]))return $labels[$key];
    $parts=preg_split('/\\s*\\/\\s*/u',$raw,2);
    $source=trim((string)($parts[0]??$raw));
    $medium=strtolower(trim((string)($parts[1]??'')));
    if($medium==='(none)'||$medium==='none'||$source==='(direct)')return 'ورود مستقیم';
    if($source===''||strtolower($source)==='(not set)')return 'منبع نامشخص';
    $sourceLabels=[
        'google'=>'گوگل','bing'=>'بینگ','yandex'=>'یاندکس','yandex.ru'=>'یاندکس','yahoo'=>'یاهو',
        'duckduckgo'=>'داک‌داک‌گو','baidu'=>'بایدو','ecosia'=>'اکوسیا','brave'=>'بریو',
        'chatgpt'=>'چت‌جی‌پی‌تی','chatgpt.com'=>'چت‌جی‌پی‌تی','perplexity'=>'پرپلکسیتی','perplexity.ai'=>'پرپلکسیتی',
        'facebook'=>'فیسبوک','facebook.com'=>'فیسبوک','instagram'=>'اینستاگرام','instagram.com'=>'اینستاگرام',
        'linkedin'=>'لینکدین','linkedin.com'=>'لینکدین','pinterest'=>'پینترست','pinterest.com'=>'پینترست',
        'reddit'=>'ردیت','reddit.com'=>'ردیت','youtube'=>'یوتیوب','youtube.com'=>'یوتیوب',
        't.co'=>'ایکس','twitter'=>'ایکس','twitter.com'=>'ایکس','x'=>'ایکس','x.com'=>'ایکس',
        'telegram'=>'تلگرام','t.me'=>'تلگرام','whatsapp'=>'واتساپ','wa.me'=>'واتساپ'
    ];
    $sourceKey=strtolower($source);
    if($medium==='referral')return isset($sourceLabels[$sourceKey])?$sourceLabels[$sourceKey]:'سایت '.$source;
    return $sourceLabels[$sourceKey]??$source;
}
function google_reports_display_number(mixed $value):string {
    if(!is_numeric($value))return '—';
    $formatted=number_format((float)$value,0,'.',',');
    return strtr($formatted,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
}
function google_reports_round_display_decimals(string $text):string {
    $digits=['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'];
    $ascii=strtr($text,$digits);
    $protected=[];
    $ascii=preg_replace_callback('/(?<![\\p{L}\\d])(?:v\\d+(?:\\.\\d+)+|\\/\\d+(?:\\.\\d+)+)/iu',static function(array $match)use(&$protected):string {
        $key='KAVEHPROTECTED'.str_repeat('X',count($protected)+1).'TOKEN';
        $protected[$key]=$match[0];
        return $key;
    },$ascii)??$ascii;
    $rounded=preg_replace_callback('/(?<![\\p{L}\\d\\/])([+-]?\\d+)[.٫](\\d+)(?!\\d)/u',static function(array $match):string {
        return (string)(int)round((float)($match[1].'.'.$match[2]),0,PHP_ROUND_HALF_UP);
    },$ascii);
    if(!is_string($rounded))return $text;
    $rounded=strtr($rounded,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    return $protected?strtr($rounded,$protected):$rounded;
}
function google_reports_analysis_package_build(array $snapshot,string $id,string $trigger):array {
    if(!in_array($trigger,['manual','scheduled'],true))throw new InvalidArgumentException('منشأ سفارش تحلیل معتبر نیست.');
    return ['schema_version'=>1,'module'=>'google_reports','package_type'=>'analysis_request','request_id'=>$id,'created_at'=>gmdate(DATE_ATOM),'trigger'=>$trigger,'site'=>$snapshot['site']??[],'period'=>$snapshot['period']??[],'data'=>$snapshot['data']??[],'collection_warnings'=>$snapshot['collection_warnings']??[],'analysis_contract'=>['language'=>'fa','requirements'=>['فقط از داده‌های همین بسته استفاده کن.','عدد، روند، علت یا صفحه‌ای را حدس نزن.','برای هر نتیجه به شواهد و بازه زمانی اشاره کن.','داده ناقص یا محدودشده را صریح اعلام کن.','خروجی را به شکل JSON مطابق delivery.schema.json بساز.','گزارش را برای مدیر غیرمتخصص بنویس: هر نکته باید روشن کند چه اتفاقی افتاده و این موضوع چه معنایی برای کسب‌وکار دارد؛ اصطلاحات تخصصی را به زبان ساده توضیح بده.','در متن نهایی فقط از نام‌های فارسی «گوگل آنالیتیکس» و «گوگل کنسول» استفاده کن و عبارت‌های لاتین GA4، GSC و Search Console را ننویس.','تمام درصدها و اعداد اعشاری را پیش از نمایش به نزدیک‌ترین عدد صحیح با قاعده نیم‌به‌بالا گرد کن؛ در متن نهایی هیچ ممیز اعشاری یا عدد اعشاری باقی نماند. اعداد صحیح، شناسه‌ها و URLها را تغییر نده.','یافته‌ها را کوتاه و قابل فهم بنویس؛ هر یافته حداکثر دو جمله و بدون اصطلاحات فنی غیرضروری باشد. اقدام‌ها فقط در فهرست پیشنهادهای اجرایی بیایند و هر مورد یک اقدام روشن باشد.','برای عنوان کارت نگاه کلی، در صورت تناسب با یافته‌های گزارش فیلد analysis.overview_title را با یک عنوان فارسی کوتاه و اختصاصی پر کن؛ عنوان «نگاه کلی» فقط مقدار پیش‌فرض رابط است و عنوان اجباری نیست. عنوان کارت هم می‌تواند از گزارشی به گزارش دیگر تغییر کند. بخش overview باید در کارت «نگاه کلی» دقیقاً سه تکه محتواییِ قابل تشخیص داشته باشد: (۱) یک جمع‌بندی کوتاه و مستند در ابتدای کارت، بدون تیتر داخلی؛ (۲) یک زیربخش تحلیلی با تیتر مستقل و پاراگراف توضیحی؛ (۳) یک زیربخش تحلیلی دوم با تیتر مستقل و پاراگراف توضیحی. این سه تکه باید با فاصله و سلسله‌مراتب روشن از هم جدا باشند و هرگز همه تحلیل را در یک تیتر یا یک پاراگراف یکپارچه نریز. تصویر akampack/modules/google_reports/nemune.webp فقط مرجع چیدمان و استایل همین ساختار سه‌تکه است، نه قالب محتوایی. دو تیتر تحلیلی را آزادانه و فقط بر اساس مهم‌ترین یافته‌های واقعی همین گزارش انتخاب کن؛ عنوان‌هایی مانند «بازدید از صفحات کلیدی» یا «کلیدواژه‌های دیده‌شده» صرفاً مثال‌اند و نباید ثابت یا تکراری باشند. موضوع و عنوان دو زیربخش می‌توانند در هر گزارش کاملاً متفاوت باشند. اگر داده‌های یک موضوع کافی نیست، آن را مطرح نکن و دو موضوع مستقلِ قابل پشتیبانی دیگر از داده‌های موجود انتخاب کن؛ هیچ ادعا یا موضوعی را جعل نکن. متن، تیترها، ترتیب موضوعات، اعداد و مثال‌های تصویر یا گزارش‌های قبلی را کپی یا با تغییر عدد بازتولید نکن. هر زیربخش باید تیتر واقعی HTML داشته باشد؛ در JSON تیتر را در خط مستقل با پیشوند ### مشخص کن و زیر آن پاراگراف(های) کوتاه و راست‌چین بیاور. ظاهر تیترها بنفش و دارای جداکننده ظریف باشد. برچسب آزمایشی، مقدمه متا، متن عمومی و پیشنهاد اجرایی را در کارت نگاه کلی نیاور.','در کارت «نگاه کلی»، مهم‌ترین یافته‌ها و موضوعات را از نو و متناسب با داده‌های همین دوره کشف و اولویت‌بندی کن. موضوعاتی مانند صفحات، عبارت‌های جست‌وجو، رفتار کاربران، منابع ورودی، روندها، فرصت‌های رشد یا محدودیت داده فقط وقتی مطرح شوند که شواهد همان گزارش پشتیبانی‌شان کند. هیچ تیتر، تعداد بخش، ترتیب یا زاویه تحلیلی را به‌صورت پیش‌فرض از گزارش‌های قبلی تکرار نکن.','فقط از داده‌های همین سفارش استفاده کن. هر ادعا را با عدد، صفحه، عبارت یا بازه مرتبط پشتیبانی کن؛ اگر داده‌ای وجود ندارد، صریحاً محدودیت را بگو و هیچ نتیجه‌ای نساز. تحلیل باید برای مدیر غیرمتخصص قابل فهم و در عین حال برای تصمیم‌گیری سئو دقیق و کاربردی باشد.','بخش actions فقط برای ناحیه جداگانه «پیشنهادهای اجرایی» است. به تعداد اقدام‌های واقعاً مفید، مستند و قابل انجام بسنده کن؛ تعداد ثابتی تحمیل نکن و فهرست را با توصیه‌های عمومی یا تکراری پر نکن. فیلد title باید به‌تنهایی یک جمله کامل، روشن و اجرایی باشد؛ فیلد reason فقط برای اعتبارسنجی و زمینه داخلی داده است و نباید در رابط نهایی زیر عنوان اقدام نمایش داده شود. اقدام‌ها را مطابق تصویر مرجع به شکل ردیف‌های شماره‌دار مستقل با جداکننده ظریف بنویس. ترتیب بر اساس اهمیت و امکان اجرا باشد و متن آن‌ها با کارت نگاه کلی تکرار نشود.'],'sections'=>['overview','findings','actions'],'metric_notes'=>['نرخ تعامل و نرخ خروج در داده خام به‌صورت نسبت اعشاری هستند؛ برای نمایش درصد در ۱۰۰ ضرب و سپس به نزدیک‌ترین عدد صحیح گرد شوند.','نرخ کلیک در داده خام به‌صورت نسبت اعشاری است؛ برای نمایش درصد در ۱۰۰ ضرب و سپس به نزدیک‌ترین عدد صحیح گرد شود. میانگین جایگاه رتبه ثابت نیست. داده‌های گوگل کنسول معمولاً با تأخیر چندروزه به‌روز می‌شوند؛ روزهای انتهایی بازه را قطعی و کامل فرض نکن.','GA4 pageTitle از Analytics و pageHeading از نخستین H1 صفحه در صورت دسترسی امن به HTML می‌آید؛ خالی بودن pageHeading به معنی نبود عنوان صفحه نیست.'],'row_limits'=>['GA4 summary'=>1,'GA4 summary_extra'=>1,'GA4 daily'=>90,'GA4 landing_pages'=>50,'GA4 page headings'=>20,'GA4 channels'=>30,'GA4 sources'=>30,'GA4 cities'=>30,'GA4 browsers'=>20,'GA4 operating_systems'=>20,'GA4 events'=>50,'GSC daily'=>90,'GSC pages'=>50,'GSC queries'=>1000,'GSC devices'=>20,'GSC countries'=>30,'GSC search_appearance'=>20,'GSC page_queries'=>1000,'GSC sitemaps'=>100,'GSC URL inspections'=>12],'gsc_completeness'=>'Search Console ممکن است فقط ردیف‌های برتر را برگرداند؛ این فهرست‌ها را کل داده‌های سایت معرفی نکن. ترکیب page و query می‌تواند بخشی از داده را حذف کند. searchAppearance در این بسته فقط نوع ظاهر را فهرست می‌کند و برای جزئیات هر نوع به درخواست جداگانه با فیلتر همان appearance نیاز است. URL Inspection حداکثر ۱۲ صفحه برتر را نمونه‌گیری می‌کند و نماینده همه URLهای سایت نیست؛ آمار Sitemap از اطلاعات ثبت‌شده خود Search Console می‌آید.','report_layout'=>['چیدمان گزارش از تصویر akampack/modules/google_reports/nemune.webp فقط از نظر ظاهر و ترکیب‌بندی الهام بگیرد. خروجی نمایشی شامل دو کارت مستقل باشد: کارت «نگاه کلی» و کارت «پیشنهادهای اجرایی». محتوای کارت نگاه کلی دقیقاً سه تکه داشته باشد: یک جمع‌بندی آغازین بدون تیتر داخلی، سپس دو زیربخش تحلیلی مستقل که هرکدام تیتر پویا و پاراگراف(های) خود را دارند. هر دو تیتر را بر اساس داده‌های همان گزارش انتخاب کن؛ نمونه‌هایی مثل «بازدید از صفحات کلیدی» و «کلیدواژه‌های دیده‌شده» فقط مثال‌اند و نباید ثابت، اجباری یا تکرارشونده باشند. هیچ‌گاه همه تحلیل را زیر یک تیتر یا در یک متن پیوسته ادغام نکن. در مقابل، متن و اعداد و تیترهای خود تصویر یا گزارش‌های قبل را کپی نکن. تیترهای دو زیربخش در HTML واقعی، بنفش و با جداکننده ظریف نمایش داده شوند؛ در JSON با ### در ابتدای خط مشخص شوند. کارت پیشنهادهای اجرایی جداگانه با ردیف‌های شماره‌دار، نشانگر دایره‌ای کم‌رنگ، متن راست‌چین و جداکننده‌های ظریف نمایش داده شود. عنوان اقدام نمایش داده شود و reason فقط داده پشتیبان داخلی باقی بماند.','هیچ تصویر نمودار، فایل PNG یا artifact تصویری برای این گزارش تولید نکن. داده‌ها و روندها را در متن تحلیلی توضیح بده.'], 'no_openai_api'=>true]];
}
function google_reports_create_analysis_package(array $snapshot,string $trigger='manual'):array {
    $snapshotId=$snapshot['snapshot_id']??'';
    if(($snapshot['module']??'')!=='google_reports'||!is_string($snapshotId)||preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D',$snapshotId)!==1)throw new InvalidArgumentException('شناسه یا مالکیت Snapshot برای ثبت سفارش معتبر نیست.');
    $root=google_reports_root();
    $snapshotLock=google_reports_open_private_lock($root.'/snapshot-'.$snapshotId.'.lock');
    if(!flock($snapshotLock,LOCK_EX|LOCK_NB)){fclose($snapshotLock);throw new RuntimeException('برای این گزارش سفارش دیگری در حال ثبت است؛ کمی بعد دوباره تلاش کنید.');}
    $slotLock=null;$requestLock=null;$slotLockHeld=false;$requestLockHeld=false;
    try {
        $snapshotPath=$root.'/snapshots/'.$snapshotId.'.json';
        if(is_link($snapshotPath)||!is_file($snapshotPath))throw new RuntimeException('فایل آمار اصلی برای ثبت یا ارسال مجدد سفارش در دسترس نیست.');
        $storedSnapshot=google_reports_json_read($snapshotPath);
        if(($storedSnapshot['module']??'')!=='google_reports'||($storedSnapshot['snapshot_id']??'')!==$snapshotId)throw new RuntimeException('مالکیت یا شناسه فایل آمار اصلی معتبر نیست.');
        $snapshot=$storedSnapshot;
        foreach(array_merge(google_reports_requests(),google_reports_history()) as $existing){
            if(($existing['snapshot_id']??'')===$snapshotId)throw new RuntimeException('برای این گزارش قبلاً درخواست تحلیل ثبت شده است؛ وضعیت همان درخواست را بررسی یا در صورت شکست آن را مجدداً ارسال کنید.');
        }
        // One global allocator prevents different snapshots from reserving the same
        // reusable google-reports-N slot at the same time.
        $slotLock=google_reports_open_private_lock($root.'/request-slots.lock');
        if(!flock($slotLock,LOCK_EX|LOCK_NB)){fclose($slotLock);$slotLock=null;throw new RuntimeException('جایگاه‌های سفارش در حال تخصیص هستند؛ کمی بعد دوباره تلاش کنید.');}
        $slotLockHeld=true;
        $slot=0;
        for($candidate=1;$candidate<=5;$candidate++){
            $candidateId='google-reports-'.$candidate;
            $candidatePath=$root.'/requests/'.$candidateId.'.json';
            if(!is_file($candidatePath)){$slot=$candidate;break;}
            $candidateRequest=google_reports_json_read($candidatePath);
            if(($candidateRequest['request_id']??'')!==$candidateId)throw new RuntimeException('شناسه فایل یکی از جایگاه‌های سفارش با محتوای آن مطابقت ندارد.');
            if(($candidateRequest['imported']??false)===true){$slot=$candidate;break;}
        }
        if($slot===0)throw new RuntimeException('هر پنج جایگاه سفارش تحلیل درگیر هستند؛ ابتدا سفارش‌های قبلی را همگام‌سازی کنید.');
        $id='gr-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));
        $requestId='google-reports-'.$slot;$file=$requestId.'.json';$local=$root.'/requests/'.$file;
        // The per-request lock is shared with delivery import and retry. Hold it
        // until the new durable reservation has been submitted and reconciled.
        $requestLock=google_reports_open_private_lock($root.'/request-'.$requestId.'.lock');
        if(!flock($requestLock,LOCK_EX|LOCK_NB)){fclose($requestLock);$requestLock=null;throw new RuntimeException('جایگاه انتخاب‌شده هم‌زمان در حال همگام‌سازی است؛ کمی بعد دوباره تلاش کنید.');}
        $requestLockHeld=true;
        $archivePreviousSlot = false;
        $archivePreviousOrderId = null;
        if(is_file($local)){
            $oldRequest=google_reports_json_read($local);
            if(($oldRequest['request_id']??'')!==$requestId||($oldRequest['imported']??false)!==true)throw new RuntimeException('جایگاه سفارش پیش از استفاده مجدد دیگر آزاد نیست.');
            $oldInternalId = (string) ($oldRequest['internal_order_id'] ?? $oldRequest['order_id'] ?? '');
            if (preg_match('/\\Agr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\z/D', $oldInternalId) === 1) {
                google_reports_json_write($root.'/history/archive-'.$oldInternalId.'.json', $oldRequest);
            }
            $archivePreviousSlot = true;
            $archivePreviousOrderId = $oldInternalId;
        }
        $package=google_reports_analysis_package_build($snapshot,$requestId,$trigger);
        $package['remote_order_filename']=$file;
        $package['internal_order_id']=$id;
        if ($archivePreviousSlot) {
            $package['_kaveh_archive_previous_slot'] = true;
            $package['_kaveh_archive_previous_order_id'] = $archivePreviousOrderId;
        }
        $request=['request_id'=>$requestId,'order_id'=>$requestId,'internal_order_id'=>$id,'remote_order_filename'=>$file,'github_path'=>google_reports_remote_order_directory().'/'.$file,'status'=>'queued','created_at'=>gmdate(DATE_ATOM),'trigger'=>$trigger,'snapshot_id'=>$snapshotId];
        google_reports_json_write($local,$request);
        flock($slotLock,LOCK_UN);$slotLockHeld=false;fclose($slotLock);$slotLock=null;
        try {
            $order=cms_order_chatgpt_submit('google_reports', $id, $package, [
                'title' => 'تحلیل گزارش تلفیقی گوگل',
                'instructions' => 'ابتدا docs-cms/website-development/php-managed-website/modules/google_reports/CHATGPT_WORKFLOW.md و AI-ANALYSIS-GUIDE.md و سپس docs-cms/website-development/php-managed-website/order-chatgpt/google_reports/README.md و akampack/modules/google_reports/delivery.schema.json را بخوان؛ گزارش‌های گوگل آنالیتیکس و گوگل کنسول را فقط بر اساس داده‌های همین سفارش و با زبان فارسی ساده تحلیل کن و خروجی معتبر را در مسیر تحویل سفارش ثبت کن.',
            ]);
        } catch(Throwable $error) {
            $request['status']='send_failed';$request['failed_at']=gmdate(DATE_ATOM);
            try{google_reports_json_write($local,$request);}catch(Throwable $stateError){error_log('Google Reports request state could not be updated: '.get_class($stateError));}
            throw $error;
        }
        // The order is only in the private outbox here; GitHub publication
        // happens later from the central dashboard button.
        $request['status']='queued';
        $request['queued_at']=gmdate(DATE_ATOM);
        google_reports_json_write($local,$request);
        return ['request_id'=>$requestId,'order_id'=>$requestId,'internal_order_id'=>$id,'file'=>$file,'path'=>$request['github_path']];
    } finally {
        if($requestLockHeld){flock($requestLock,LOCK_UN);fclose($requestLock);}
        if($slotLockHeld){flock($slotLock,LOCK_UN);fclose($slotLock);}
        flock($snapshotLock,LOCK_UN);
        fclose($snapshotLock);
    }
}

function google_reports_update_order_transport(string $orderId, string $transportStatus): bool {
    if (!in_array($transportStatus, ['sent', 'send_failed'], true)
        || !cms_order_chatgpt_id_valid($orderId)) return false;
    $orderPath = cms_order_chatgpt_local_path('orders', 'google_reports', $orderId);
    if (is_link($orderPath) || !is_file($orderPath)) return false;
    $order = cms_order_chatgpt_json_read($orderPath);
    $filename = $order['remote_order_filename'] ?? null;
    if (!is_string($filename) || preg_match('/\\Agoogle-reports-[1-5]\\.json\\z/D', $filename) !== 1) return false;
    $requestPath = google_reports_root() . '/requests/' . $filename;
    if (is_link($requestPath) || !is_file($requestPath)) return false;
    $request = google_reports_json_read($requestPath);
    if (($request['internal_order_id'] ?? '') !== $orderId
        || ($request['request_id'] ?? '') !== basename($filename, '.json')) return false;
    $request['status'] = $transportStatus;
    if ($transportStatus === 'sent') {
        $request['sent_at'] = gmdate(DATE_ATOM);
        $request['github_path'] = (string) ($order['order_path'] ?? $request['github_path'] ?? '');
        unset($request['send_error'], $request['failed_at']);
    } else {
        $request['failed_at'] = gmdate(DATE_ATOM);
        $request['send_error'] = substr((string) ($order['send_error'] ?? 'ارسال به GitHub ناموفق بود.'), 0, 1000);
    }
    google_reports_json_write($requestPath, $request);
    return true;
}

function google_reports_retry_analysis_package(string $id):array {
    $readable=preg_match('/\\Agoogle-reports-[1-5]\\z/D',$id)===1;$legacy=preg_match('/\\Agr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\z/D',$id)===1;if(!$readable&&!$legacy)throw new InvalidArgumentException('شناسه درخواست معتبر نیست.');
    $root=google_reports_root();
    $lock=google_reports_open_private_lock($root.'/request-'.$id.'.lock');
    if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);throw new RuntimeException('ارسال مجدد این درخواست در حال اجراست؛ کمی بعد دوباره تلاش کنید.');}
    try {
        $localPath=$root.'/requests/'.$id.'.json';
        $request=google_reports_json_read($localPath);
        if(($request['request_id']??'')!==$id)throw new RuntimeException('شناسه درخواست با فایل محلی مطابقت ندارد.');
        $orderId=$readable?($request['internal_order_id']??$request['order_id']??''):$id;if(!is_string($orderId)||!cms_order_chatgpt_id_valid($orderId))throw new RuntimeException('شناسه داخلی سفارش معتبر نیست.');$path=google_reports_remote_order_directory().'/'.$id.'.json';
        $status=(string)($request['status']??'');
        if($status==='sending'){
            $started=strtotime((string)($request['retry_started_at']??$request['created_at']??''));
            if($started===false||$started>time()-900)throw new RuntimeException('درخواست هنوز در حال ثبت است؛ کمی بعد دوباره بررسی کنید.');
        }elseif($status!=='send_failed')throw new RuntimeException('فقط بسته‌های ناموفق یا نیمه‌کاره قابل ارسال مجدد هستند.');
        $retryCount=filter_var($request['retry_count']??0,FILTER_VALIDATE_INT);
        if(!is_int($retryCount)||$retryCount<0||$retryCount>=3)throw new RuntimeException('سقف تلاش‌های مجدد این درخواست تکمیل شده است.');
        $snapshotId=(string)($request['snapshot_id']??'');
        if(preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D',$snapshotId)!==1)throw new RuntimeException('نسخه آمار اصلی برای ارسال مجدد پیدا نشد.');
        // Match archive pruning and initial package creation: the snapshot must
        // remain present and unchanged for the entire retry submission.
        $snapshotLock=google_reports_open_private_lock($root.'/snapshot-'.$snapshotId.'.lock');
        if(!flock($snapshotLock,LOCK_EX|LOCK_NB)){fclose($snapshotLock);throw new RuntimeException('نسخه آمار برای عملیات دیگری قفل شده است؛ کمی بعد دوباره تلاش کنید.');}
        try {
        $snapshot=google_reports_json_read($root.'/snapshots/'.$snapshotId.'.json');
        if(($snapshot['module']??'')!=='google_reports'||($snapshot['snapshot_id']??'')!==$snapshotId)throw new RuntimeException('مالکیت یا شناسه نسخه آمار اصلی معتبر نیست.');
        $request['status']='sending';
        $request['retry_started_at']=gmdate(DATE_ATOM);
        $request['retry_count']=$retryCount+1;
        unset($request['failed_at']);
        google_reports_json_write($localPath,$request);
        try {
            $order=cms_order_chatgpt_submit('google_reports', $orderId, array_merge(google_reports_analysis_package_build($snapshot,$id,(string)($request['trigger']??'manual')),['internal_order_id'=>$orderId],$readable?['remote_order_filename'=>$id.'.json']:[]), [
                'title' => 'تحلیل گزارش تلفیقی گوگل',
                'instructions' => 'ابتدا docs-cms/website-development/php-managed-website/modules/google_reports/CHATGPT_WORKFLOW.md و AI-ANALYSIS-GUIDE.md و سپس docs-cms/website-development/php-managed-website/order-chatgpt/google_reports/README.md و akampack/modules/google_reports/delivery.schema.json را بخوان؛ گزارش‌های گوگل آنالیتیکس و گوگل کنسول را فقط بر اساس داده‌های همین سفارش و با زبان فارسی ساده تحلیل کن و خروجی معتبر را در مسیر تحویل سفارش ثبت کن.',
            ]);
        } catch(Throwable $error) {
            $request['status']='send_failed';
            $request['failed_at']=gmdate(DATE_ATOM);
            unset($request['retry_started_at']);
            try{google_reports_json_write($localPath,$request);}catch(Throwable $stateError){error_log('Google Reports retry state could not be updated: '.get_class($stateError));}
            throw $error;
        }
        // A local status-write failure after remote acceptance must remain recoverable as sending.
        $request['status']='queued';
        $request['queued_at']=gmdate(DATE_ATOM);
        unset($request['retry_started_at'],$request['failed_at']);
        google_reports_json_write($localPath,$request);
        return ['request_id'=>$id,'order_id'=>$id,'internal_order_id'=>$orderId,'path'=>$request['github_path']];
        } finally {
            flock($snapshotLock,LOCK_UN);
            fclose($snapshotLock);
        }
    } finally {
        flock($lock,LOCK_UN);
        fclose($lock);
    }
}

function google_reports_retry_local_order(string $internalOrderId): array {
    if (!cms_order_chatgpt_id_valid($internalOrderId)) throw new InvalidArgumentException('شناسه داخلی سفارش گزارش معتبر نیست.');
    foreach (google_reports_requests() as $request) {
        $requestInternalId = (string) ($request['internal_order_id'] ?? $request['order_id'] ?? '');
        $requestId = (string) ($request['request_id'] ?? '');
        if ($requestInternalId !== $internalOrderId) continue;
        if ($requestId === '') break;
        return google_reports_retry_analysis_package($requestId);
    }
    return google_reports_retry_analysis_package($internalOrderId);
}

function google_reports_json_files(string $directory): array {
    clearstatcache(true,$directory);
    $directoryStat=@lstat($directory);
    if(!is_array($directoryStat)||(($directoryStat['mode']&0170000)!==0040000)||is_link($directory)||!is_readable($directory))throw new RuntimeException('پوشه فهرست فایل‌های گزارش معتبر یا قابل خواندن نیست.');
    $names=@scandir($directory);
    if(!is_array($names))throw new RuntimeException('خواندن فهرست فایل‌های گزارش ناموفق بود.');
    $files=[];
    foreach($names as $name){
        if($name==='.'||$name==='..'||!str_ends_with($name,'.json'))continue;
        if(preg_match('/\\A[a-zA-Z0-9._-]{1,180}\\.json\\z/D',$name)!==1)throw new RuntimeException('نام فایل JSON در فضای گزارش معتبر نیست.');
        $path=$directory.DIRECTORY_SEPARATOR.$name;
        clearstatcache(true,$path);
        $stat=@lstat($path);
        if(!is_array($stat)||(($stat['mode']&0170000)!==0100000)||is_link($path))throw new RuntimeException('فایل JSON در فهرست گزارش regular یا امن نیست.');
        $files[]=$path;
    }
    return $files;
}
function google_reports_requests(): array {
    $items=[];foreach(google_reports_json_files(google_reports_root().'/requests') as $path){$items[]=google_reports_json_read($path);}
    usort($items,static fn(array $a,array $b):int=>strcmp((string)($b['created_at']??''),(string)($a['created_at']??'')));return $items;
}
function google_reports_history(): array {
    $items=[];foreach(google_reports_json_files(google_reports_root().'/history') as $path){$items[]=google_reports_json_read($path);}
    usort($items,static fn(array $a,array $b):int=>strcmp((string)($b['created_at']??''),(string)($a['created_at']??'')));return $items;
}
function google_reports_snapshot_archive(int $limit=5): array {
    // The raw snapshot archive has a strict five-file retention limit.
    // Analysis requests and delivered analysis history are stored separately.
    $limit=max(1,min(5,$limit));
    $files=[];
    foreach(google_reports_json_files(google_reports_root().'/snapshots') as $path){$files[]=$path;}
    // A single damaged snapshot must not make every other archived report inaccessible.
    // Validate each file independently and leave invalid files untouched for diagnosis.
    $validSnapshots=[];
    foreach($files as $path){
        $id=basename($path,'.json');
        try{
            $snapshot=google_reports_json_read($path);
            if(($snapshot['module']??'')!=='google_reports'||($snapshot['snapshot_id']??'')!==$id)throw new RuntimeException('شناسه یا مالکیت snapshot آرشیو معتبر نیست.');
            $validSnapshots[$path]=$snapshot;
        }catch(Throwable $snapshotError){
            error_log('Google Reports archive skipped invalid snapshot ['.$id.']: '.get_class($snapshotError).' / '.$snapshotError->getMessage());
        }
    }
    $files=array_keys($validSnapshots);
    usort($files,static function(string $a,string $b):int {
        $timeA=(int)(filemtime($a)?:0);
        $timeB=(int)(filemtime($b)?:0);
        return $timeB<=>$timeA ?: strcmp(basename($b),basename($a));
    });
    $visibleSnapshotIds=[];
    foreach(array_slice($files,0,$limit) as $visiblePath)$visibleSnapshotIds[basename($visiblePath,'.json')]=true;
    // The visible archive is always the newest five snapshots, regardless of
    // whether an older snapshot is temporarily retained for an in-flight order.
    $keep=$visibleSnapshotIds;

    // Hold the queue lock through pruning so a new queued order cannot acquire
    // a snapshot reference between the reference scan and deletion.
    $queueLock=google_reports_open_private_lock(google_reports_root().'/queue/manual-jobs.lock');
    if(!flock($queueLock,LOCK_EX)){fclose($queueLock);throw new RuntimeException('قفل صف گزارش‌گیری برای نگهداری آرشیو در دسترس نیست.');}
    try {
        // Keep source snapshots for every analysis request until its delivery is imported.
        // These dependencies are private working data, not entries in the five-item UI archive.
        foreach(google_reports_requests() as $request){
            $referencedId=$request['snapshot_id']??null;
            if(($request['imported']??false)!==true&&is_string($referencedId)&&preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D',$referencedId)===1){
                $keep[$referencedId]=true;
            }
        }
        // A queued order can reference a snapshot before its request file exists.
        // Protect both the original order payload and any snapshot captured during recovery.
        foreach(google_reports_json_files(google_reports_root().'/queue') as $jobPath){
            $job=google_reports_json_read($jobPath,[]);
            if(!in_array((string)($job['status']??''),['pending','processing'],true))continue;
            foreach([$job['snapshot_id']??null,is_array($job['payload']??null)?($job['payload']['snapshot_id']??null):null] as $referencedId){
                if(is_string($referencedId)&&preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D',$referencedId)===1)$keep[$referencedId]=true;
            }
        }
        $archive=[];
        foreach($files as $path){
            $id=basename($path,'.json');
            if(isset($visibleSnapshotIds[$id])){
                $archive[]=$validSnapshots[$path];
                continue;
            }
            // Older snapshots referenced by pending work remain private dependencies;
            // they must never occupy a slot in the five-report visible archive.
            if(isset($keep[$id])){
                // Validated above; keep private dependencies out of the visible archive.
                continue;
            }
            // Coordinate pruning with package creation/retry for this exact snapshot.
            $snapshotLock=google_reports_open_private_lock(google_reports_root().'/snapshot-'.$id.'.lock');
            if(!flock($snapshotLock,LOCK_EX|LOCK_NB)){fclose($snapshotLock);continue;}
            try{
                $stillReferenced=false;
                foreach(google_reports_requests() as $request){
                    if(($request['snapshot_id']??null)===$id&&($request['imported']??false)!==true){$stillReferenced=true;break;}
                }
                if($stillReferenced)continue;
                // Do not silently leave old JSON files behind when pruning fails.
                if(!@unlink($path)&&is_file($path))throw new RuntimeException('حذف گزارش خام قدیمی از آرشیو ممکن نشد: '.$id);
            }finally{flock($snapshotLock,LOCK_UN);fclose($snapshotLock);}
        }
        // Rotate the analysis history with the same five visible source reports.
        // Pending/unimported orders retain their source snapshot as a private dependency,
        // but an older report is no longer available to the archive or future consumers.
        foreach(google_reports_json_files(google_reports_root().'/history') as $historyPath){
            $history=google_reports_json_read($historyPath,[]);
            $historySnapshotId=$history['snapshot_id']??null;
            if(!is_string($historySnapshotId)||preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D',$historySnapshotId)!==1||isset($visibleSnapshotIds[$historySnapshotId]))continue;
            $internalOrderId=$history['internal_order_id']??null;
            if(is_string($internalOrderId)&&cms_order_chatgpt_id_valid($internalOrderId)&&function_exists('cms_order_chatgpt_artifact_path')){
                foreach(is_array($history['artifacts']??null)?$history['artifacts']:[] as $artifact){
                    $artifactName=is_array($artifact)?($artifact['name']??null):null;
                    if(!is_string($artifactName)||preg_match('/\\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}\\\\.(png|jpg|jpeg|webp)\\z/D',$artifactName)!==1)continue;
                    $artifactPath=cms_order_chatgpt_artifact_path('google_reports',$internalOrderId,$artifactName);
                    if(!is_link($artifactPath)&&is_file($artifactPath)&&!@unlink($artifactPath))throw new RuntimeException('حذف فایل پیوست گزارش خارج از پنج گزارش آخر ممکن نشد.');
                }
            }
            if(!@unlink($historyPath)&&is_file($historyPath))throw new RuntimeException('حذف تحلیل قدیمی خارج از پنج گزارش آخر ممکن نشد.');
        }
        usort($archive,static fn(array $a,array $b):int=>strcmp((string)($b['created_at']??''),(string)($a['created_at']??'')));
        return array_slice($archive,0,$limit);
    } finally {
        flock($queueLock,LOCK_UN);
        fclose($queueLock);
    }
}

/**
 * Return the single, bounded Google Reports context shared by SEO and Content Studio.
 * reports[0] is always the newest report; the other four are comparison-only context.
 */
/**
 * Derive a reusable SEO keyword brief from every query row in the newest saved
 * Google Search Console snapshot. No keyword volume, intent, or cause is invented.
 */
function google_reports_seo_keyword_analysis(array $snapshot): array {
    $snapshotId=(string)($snapshot['snapshot_id']??'');
    $period=is_array($snapshot['period']??null)?$snapshot['period']:[];
    $data=is_array($snapshot['data']??null)?$snapshot['data']:[];
    $gsc=is_array($data['gsc']??null)?$data['gsc']:[];
    $reports=is_array($gsc['reports']??null)?$gsc['reports']:[];
    $queryReport=is_array($reports['queries']??null)?$reports['queries']:[];
    $dimensions=is_array($queryReport['dimensionHeaders']??null)?$queryReport['dimensionHeaders']:[];
    $metrics=is_array($queryReport['metricHeaders']??null)?$queryReport['metricHeaders']:[];
    $dimensionIndex=0;
    foreach($dimensions as $index=>$header){if(is_array($header)&&strtolower((string)($header['name']??''))==='query'){$dimensionIndex=$index;break;}}
    $metricIndexes=[];
    foreach($metrics as $index=>$header){if(is_array($header)&&is_string($header['name']??null))$metricIndexes[strtolower($header['name'])]=$index;}
    $rows=is_array($queryReport['rows']??null)&&array_is_list($queryReport['rows'])?$queryReport['rows']:[];
    $queryMeta=is_array($queryReport['_meta']??null)?$queryReport['_meta']:[];
    $queryRowsTruncated=!empty($queryMeta['truncated'])||count($rows)>2000;
    $keywords=[];
    $number=static function(mixed $value):float {
        if(!is_scalar($value)||!is_numeric((string)$value))return 0.0;
        $number=(float)$value;
        return is_finite($number)&&$number>=0?$number:0.0;
    };
    foreach($rows as $row){
        if(!is_array($row))continue;
        $keys=is_array($row['keys']??null)?$row['keys']:[];
        $query=$keys[$dimensionIndex]??($keys[0]??null);
        if(!is_string($query)||trim($query)==='')continue;
        $metricValues=is_array($row['metrics']??null)?$row['metrics']:[];
        $readMetric=static function(string $name)use($metricIndexes,$metricValues,$number,$row):float{
            $index=$metricIndexes[$name]??null;
            $value=is_int($index)&&array_key_exists($index,$metricValues)
                ?(is_array($metricValues[$index])?($metricValues[$index]['value']??null):$metricValues[$index])
                :($row[$name]??null);
            return $number($value);
        };
        $clicks=$readMetric('clicks');
        $impressions=$readMetric('impressions');
        $ctrRaw=$readMetric('ctr');
        $ctrPercent=$ctrRaw<=1.0?$ctrRaw*100:$ctrRaw;
        $position=$readMetric('position');
        // Query-level metrics support conservative opportunity labels, not a definitive relevance or conversion diagnosis.
        $opportunity='داده محدود؛ نیازمند پایش';$priority='low';$status='monitor';$statusLabel='پایش';
        if($impressions>=100&&$clicks<=0){
            $opportunity='نمایش قابل‌توجه بدون کلیک؛ بررسی صفحه و هدف جست‌وجو';
            $priority='high';$status='opportunity';$statusLabel='فرصت مهم';
        }elseif($impressions>=20&&$clicks<=0){
            $opportunity=$position>20?'نیازمند بهبود جایگاه و ارتباط محتوا':'نیازمند بهبود جذب کلیک';
            $priority='medium';$status='improve';$statusLabel='نیازمند بهبود';
        }elseif($clicks>0&&$position>20&&$impressions>=20){
            $opportunity='دریافت کلیک با وجود جایگاه ضعیف؛ ظرفیت بهبود رتبه';
            $priority='medium';$status='improve';$statusLabel='نیازمند بهبود';
        }elseif($clicks>0&&$position>10&&$impressions>=20){
            $opportunity='عملکرد دارای کلیک؛ پایش فرصت بهبود جایگاه';
            $priority='low';$status='monitor';$statusLabel='پایش';
        }elseif($clicks>0&&$position>0&&$position<=10){
            $opportunity='دریافت کلیک در جایگاه مناسب';
            $priority='low';$status='good';$statusLabel='عملکرد خوب';
        }
        $keywords[]=['query'=>trim($query),'clicks'=>(int)round($clicks),'impressions'=>(int)round($impressions),'ctr_percent'=>round($ctrPercent,2),'average_position'=>round($position,2),'opportunity'=>$opportunity,'priority'=>$priority,'status'=>$status,'status_label'=>$statusLabel];
    }
    usort($keywords,static function(array $a,array $b):int{
        $priority=['high'=>3,'medium'=>2,'low'=>1];
        return ($priority[$b['priority']]??0)<=>($priority[$a['priority']]??0)
            ?:($b['impressions']<=>$a['impressions'])
            ?:($b['clicks']<=>$a['clicks']);
    });
    $high=count(array_filter($keywords,static fn(array $item):bool=>$item['status']==='opportunity'));
    $medium=count(array_filter($keywords,static fn(array $item):bool=>$item['status']==='improve'));
    $good=count(array_filter($keywords,static fn(array $item):bool=>$item['status']==='good'));
    $monitor=count(array_filter($keywords,static fn(array $item):bool=>$item['status']==='monitor'));
    $pagesReport=is_array($reports['pages']??null)?$reports['pages']:[];
    $pageCount=is_array($pagesReport['rows']??null)?count($pagesReport['rows']):0;
    $pageQueryReport=is_array($reports['page_queries']??null)?$reports['page_queries']:[];
    $pageQueryDimensions=is_array($pageQueryReport['dimensionHeaders']??null)?$pageQueryReport['dimensionHeaders']:[];
    $pageQueryMetrics=is_array($pageQueryReport['metricHeaders']??null)?$pageQueryReport['metricHeaders']:[];
    $pageIndex=0;$pageQueryIndex=1;
    foreach($pageQueryDimensions as $index=>$header){
        $dimension=strtolower((string)($header['name']??''));
        if($dimension==='page')$pageIndex=$index;
        elseif($dimension==='query')$pageQueryIndex=$index;
    }
    $pageMetricIndexes=[];
    foreach($pageQueryMetrics as $index=>$header){
        if(is_array($header)&&is_string($header['name']??null))$pageMetricIndexes[strtolower($header['name'])]=$index;
    }
    $pageQuerySourceRows=is_array($pageQueryReport['rows']??null)&&array_is_list($pageQueryReport['rows'])?$pageQueryReport['rows']:[];
    $pageQueryMeta=is_array($pageQueryReport['_meta']??null)?$pageQueryReport['_meta']:[];
    $pageQueryRowsTruncated=count($pageQuerySourceRows)>5000||!empty($pageQueryMeta['truncated']);
    $pageQueryRows=[];
    foreach(array_slice($pageQuerySourceRows,0,5000) as $pageQueryRow){
        if(!is_array($pageQueryRow))continue;
        $keys=is_array($pageQueryRow['keys']??null)?$pageQueryRow['keys']:[];
        $pageUrl=$keys[$pageIndex]??null;
        $pageQuery=$keys[$pageQueryIndex]??null;
        if(!is_string($pageUrl)||trim($pageUrl)===''||!is_string($pageQuery)||trim($pageQuery)==='')continue;
        $metricValues=is_array($pageQueryRow['metrics']??null)?$pageQueryRow['metrics']:[];
        $readPageMetric=static function(string $name)use($pageMetricIndexes,$metricValues,$number,$pageQueryRow):float{
            $index=$pageMetricIndexes[$name]??null;
            $value=is_int($index)&&array_key_exists($index,$metricValues)
                ?(is_array($metricValues[$index])?($metricValues[$index]['value']??null):$metricValues[$index])
                :($pageQueryRow[$name]??null);
            return $number($value);
        };
        $pageClicks=$readPageMetric('clicks');
        $pageImpressions=$readPageMetric('impressions');
        $pageCtrRaw=$readPageMetric('ctr');
        $pageQueryRows[]=[
            'page_url'=>trim($pageUrl),
            'query'=>trim($pageQuery),
            'clicks'=>(int)round($pageClicks),
            'impressions'=>(int)round($pageImpressions),
            'ctr_percent'=>round($pageCtrRaw<=1.0?$pageCtrRaw*100:$pageCtrRaw,2),
            'average_position'=>round($readPageMetric('position'),2),
        ];
    }
    usort($pageQueryRows,static fn(array $a,array $b):int=>($b['impressions']<=>$a['impressions'])?:($b['clicks']<=>$a['clicks']));
    $pageQueryError=is_string($pageQueryReport['_error']??null)?substr($pageQueryReport['_error'],0,500):'';
    $queryError=is_string($queryReport['_error']??null)?substr($queryReport['_error'],0,500):null;
    return [
        'schema_version'=>1,'source'=>'google_search_console','available'=>$keywords!==[]&&$queryError===null,
        'snapshot_id'=>$snapshotId,'report_created_at'=>(string)($snapshot['created_at']??''),'period'=>$period,
        'query_rows_received'=>count($rows),'keywords_analyzed'=>count($keywords),'query_rows_truncated'=>$queryRowsTruncated,
        'high_priority_count'=>$high,'medium_priority_count'=>$medium,'good_performance_count'=>$good,'monitor_count'=>$monitor,'page_rows_available'=>$pageCount,
        'page_query_rows_received'=>count($pageQuerySourceRows),
        'page_query_rows_analyzed'=>count($pageQueryRows),
        'page_query_rows_truncated'=>$pageQueryRowsTruncated,
        'page_query_rows'=>$pageQueryRows,
        'page_query_error'=>$pageQueryError,
        'keywords'=>$keywords,
        'limitations'=>array_values(array_filter([
            $queryError,$keywords===[]?'گزارش عبارت‌های جست‌وجو در این snapshot داده قابل پردازشی ندارد.':null,
            $queryRowsTruncated?'ردیف‌های عبارت جست‌وجو به سقف دریافت گزارش رسیده‌اند؛ تمام داده‌های موجود در snapshot پردازش شده، اما ممکن است عبارت‌های بیشتری در Search Console وجود داشته باشد.':null,
            $pageQueryError!==''?$pageQueryError:null,
            $pageQueryRows===[]?'گزارش ترکیبی صفحه و عبارت جست‌وجو داده قابل تطبیق برای لینک‌سازی داخلی ندارد.':null,
            $pageQueryRowsTruncated?'بیش از ۵۰۰۰ ردیف صفحه و عبارت دریافت شده است؛ فقط ۵۰۰۰ ردیف نخست در بسته تحلیلی نگه داشته شد.':null,
            'فهرست کلیدواژه‌ها فقط ردیف‌هایی را پوشش می‌دهد که خود گزارش ذخیره‌شده گوگل ارائه کرده است؛ این داده تمام جست‌وجوهای واقعی کاربران را تضمین نمی‌کند.',
            'اولویت‌ها غربال‌گری داخلی بر اساس نمایش، کلیک، نرخ کلیک و موقعیت گزارش‌شده‌اند؛ برآورد حجم جست‌وجو یا قصد جست‌وجو نیستند.',
        ],static fn($value):bool=>is_string($value)&&$value!==''))
    ];
}

function google_reports_recent_context(int $limit=5): array {
    $limit=max(1,min(5,$limit));
    $snapshotDirectory=google_reports_root().'/snapshots';
    if(!is_dir($snapshotDirectory)||is_link($snapshotDirectory)){
        return ['schema_version'=>1,'source'=>'google_reports','available'=>false,'report_count'=>0,'retention_limit'=>5,'reports'=>[],'seo_keyword_analysis'=>google_reports_seo_keyword_analysis([]),'message'=>'هنوز گزارش معتبری در دسترس نیست.'];
    }
    $snapshots=google_reports_snapshot_archive($limit);
    if($snapshots===[])return ['schema_version'=>1,'source'=>'google_reports','available'=>false,'report_count'=>0,'retention_limit'=>5,'reports'=>[],'seo_keyword_analysis'=>google_reports_seo_keyword_analysis([]),'message'=>'هنوز گزارش معتبری در دسترس نیست.'];
    $historyBySnapshot=[];
    foreach(google_reports_history() as $history){
        $snapshotId=$history['snapshot_id']??null;
        if(is_string($snapshotId)&&preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D',$snapshotId)===1&&!isset($historyBySnapshot[$snapshotId]))$historyBySnapshot[$snapshotId]=$history;
    }
    $compactSource=static function(array $source,array $keys):array{
        $reports=is_array($source['reports']??null)?$source['reports']:[];
        $selected=[];
        foreach($keys as $key){
            $report=is_array($reports[$key]??null)?$reports[$key]:[];
            $rowLimit=match($key){'daily'=>14,'landing_pages','pages'=>12,'queries','page_queries'=>15,'channels','events'=>10,default=>1};
            $selected[$key]=[
                'dimension_headers'=>array_slice(is_array($report['dimensionHeaders']??null)?$report['dimensionHeaders']:[],0,12),
                'metric_headers'=>array_slice(is_array($report['metricHeaders']??null)?$report['metricHeaders']:[],0,12),
                'rows'=>array_slice(is_array($report['rows']??null)?$report['rows']:[],0,$rowLimit),
                'error'=>is_string($report['_error']??null)?substr($report['_error'],0,500):null,
            ];
        }
        return ['status'=>(string)($source['status']??'unavailable'),'reports'=>$selected,'message'=>is_string($source['message']??null)?substr($source['message'],0,500):''];
    };
    $reports=[];
    foreach($snapshots as $index=>$snapshot){
        $snapshotId=(string)($snapshot['snapshot_id']??'');
        $history=$historyBySnapshot[$snapshotId]??null;
        $data=is_array($snapshot['data']??null)?$snapshot['data']:[];
        $ga4=is_array($data['ga4']??null)?$data['ga4']:[];
        $gsc=is_array($data['gsc']??null)?$data['gsc']:[];
        $reports[]=[
            'snapshot_id'=>$snapshotId,
            'is_latest'=>$index===0,
            'created_at'=>(string)($snapshot['created_at']??''),
            'site'=>is_array($snapshot['site']??null)?$snapshot['site']:[],
            'period'=>is_array($snapshot['period']??null)?$snapshot['period']:[],
            'sources'=>[
                'google_analytics'=>$compactSource($ga4,['summary','summary_extra','daily','landing_pages','channels','events']),
                'google_search_console'=>$compactSource($gsc,['summary','daily','pages','queries','page_queries','devices','sitemaps']),
            ],
            'collection_warnings'=>array_slice(is_array($snapshot['collection_warnings']??null)?$snapshot['collection_warnings']:[],0,30),
            'analysis'=>is_array($history['analysis']??null)?$history['analysis']:null,
            'analysis_evidence'=>is_array($history['evidence']??null)?array_slice($history['evidence'],0,100):[],
            'analysis_actions'=>is_array($history['actions']??null)?array_slice($history['actions'],0,100):[],
            'analysis_received_at'=>is_string($history['received_at']??null)?$history['received_at']:null,
        ];
    }
    return [
        'schema_version'=>1,
        'source'=>'google_reports',
        'available'=>true,
        'retention_limit'=>5,
        'report_count'=>count($reports),
        'primary_report_id'=>(string)($reports[0]['snapshot_id']??''),
        'primary_report_created_at'=>(string)($reports[0]['created_at']??''),
        'reports'=>$reports,
        'seo_keyword_analysis'=>google_reports_seo_keyword_analysis($snapshots[0]),
        'usage_policy'=>[
            'primary'=>'فقط reports[0] جدیدترین گزارش و مبنای اصلی تصمیم‌گیری است.',
            'comparison'=>'گزارش‌های بعدی فقط برای مقایسه روند و تغییرات استفاده شوند.',
            'evidence'=>'هر پیشنهاد باید به snapshot_id، بازه زمانی و داده واقعی همین مجموعه متصل باشد.',
            'unknown'=>'اگر داده یا تحلیل برای یک موضوع موجود نیست، آن را نامشخص اعلام کن و حدس نزن.',
        ],
    ];
}

function google_reports_delivery_string_length(string $value): int {
    $matches=[];
    $length=preg_match_all('/./us',$value,$matches);
    return is_int($length)?$length:PHP_INT_MAX;
}
function google_reports_delivery_object_is_valid($value): bool {
    return is_array($value)&&($value===[]||!array_is_list($value));
}
function google_reports_delivery_datetime_is_valid(string $value): bool {
    if(preg_match('/\\A([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2})(?:\\.([0-9]+))?(Z|[+-][0-9]{2}:[0-9]{2})\\z/D',$value,$matches)!==1)return false;
    $zone=$matches[3]==='Z'?'+00:00':$matches[3];
    if($matches[3]!=='Z'&&((int)substr($zone,1,2)>23||(int)substr($zone,4,2)>59))return false;
    try{$date=DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:sP',$matches[1].$zone);$errors=DateTimeImmutable::getLastErrors();}
    catch(Throwable){return false;}
    if(!$date instanceof DateTimeImmutable||($errors!==false&&($errors['warning_count']>0||$errors['error_count']>0)))return false;
    return $date->format('Y-m-d\\TH:i:sP')===$matches[1].$zone;
}
function google_reports_delivery_is_valid(array $delivery,string $filename):bool {
    $allowedFields=['schema_version','module','package_type','request_id','site_id','created_at','site','period','analysis','evidence','actions','artifacts'];
    if(array_diff(array_keys($delivery),$allowedFields))return false;
    $id=$delivery['request_id']??null;
    $analysis=$delivery['analysis']??null;
    if(($delivery['schema_version']??null)!==1
        ||($delivery['module']??'')!=='google_reports'
        ||($delivery['package_type']??'')!=='analysis_delivery'
        ||!is_string($id)
        ||!is_string($delivery['site_id']??null)
        ||!hash_equals(cms_order_chatgpt_site_id(),$delivery['site_id'])
        ||!(preg_match('/\\Agoogle-reports-[1-5]\\z/D',$id)===1||preg_match('/\\Agr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\z/D',$id)===1)
        ||$id.'.json'!==$filename
        ||(array_key_exists('created_at',$delivery)&&(!is_string($delivery['created_at'])||!google_reports_delivery_datetime_is_valid($delivery['created_at'])))
        ||!google_reports_delivery_object_is_valid($analysis)
        ||!is_string($analysis['overview']??null)
        ||trim($analysis['overview'])===''
        ||google_reports_delivery_string_length($analysis['overview'])>12000
        ||!is_array($analysis['findings']??null)
        ||!array_is_list($analysis['findings'])
        ||count($analysis['findings'])>100
        ||!is_array($analysis['actions']??null)
        ||!array_is_list($analysis['actions'])
        ||count($analysis['actions'])>100
        ||!google_reports_delivery_object_is_valid($delivery['site']??null)
        ||!google_reports_delivery_object_is_valid($delivery['period']??null)
        ||!is_array($delivery['actions']??null)
        ||!array_is_list($delivery['actions'])
        ||count($delivery['actions'])>100
        ||(array_key_exists('evidence',$delivery)&&(!is_array($delivery['evidence'])||!array_is_list($delivery['evidence'])||count($delivery['evidence'])>500)))return false;
    foreach($analysis['findings'] as $finding) {
        if(!google_reports_delivery_object_is_valid($finding)
            ||!is_string($finding['title']??null)
            ||trim($finding['title'])===''
            ||!is_string($finding['interpretation']??null)
            ||trim($finding['interpretation'])===''
            ||google_reports_delivery_string_length($finding['title'])>500
            ||google_reports_delivery_string_length($finding['interpretation'])>4000
            ||(array_key_exists('source',$finding)&&!in_array($finding['source'],['ga4','gsc','combined'],true))
            ||(array_key_exists('metric',$finding)&&!is_string($finding['metric']))
            ||(array_key_exists('evidence',$finding)&&(!is_array($finding['evidence'])||!array_is_list($finding['evidence'])||count(array_filter($finding['evidence'],'is_string'))!==count($finding['evidence']))))return false;
    }
    foreach($analysis['actions'] as $action) {
        if(!google_reports_delivery_object_is_valid($action)
            ||!is_string($action['title']??null)
            ||trim($action['title'])===''
            ||!in_array($action['priority']??'', ['high','medium','low'],true)
            ||!is_string($action['reason']??null)
            ||trim($action['reason'])===''
            ||google_reports_delivery_string_length($action['title'])>1000
            ||google_reports_delivery_string_length($action['reason'])>4000)return false;
        if(array_key_exists('expected_effect',$action)&&!is_string($action['expected_effect']))return false;
        if(array_key_exists('owner',$action)&&!is_string($action['owner']))return false;
        if(array_key_exists('timeframe',$action)&&!is_string($action['timeframe']))return false;
    }
    foreach($delivery['actions'] as $action) {
        if(!google_reports_delivery_object_is_valid($action)
            ||!is_string($action['title']??null)
            ||trim($action['title'])===''
            ||!in_array($action['priority']??'', ['high','medium','low'],true)
            ||!is_string($action['reason']??null)
            ||trim($action['reason'])===''
            ||google_reports_delivery_string_length($action['title'])>1000
            ||google_reports_delivery_string_length($action['reason'])>4000)return false;
    }
    foreach($delivery['evidence']??[] as $evidenceItem)if(!google_reports_delivery_object_is_valid($evidenceItem))return false;
    if (array_key_exists('artifacts',$delivery) && (!is_array($delivery['artifacts']) || !array_is_list($delivery['artifacts']) || count($delivery['artifacts']) > 4)) return false;
    $artifactNames=[];$artifactTotalBytes=0;
    foreach ($delivery['artifacts'] ?? [] as $artifact) {
        if (!is_array($artifact)
            || array_diff(array_keys($artifact),['name','mime_type','content_base64'])
            || !is_string($artifact['name'] ?? null)
            || preg_match('/\\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}\\.(png|jpg|jpeg|webp)\\z/D', $artifact['name']) !== 1
            || !in_array($artifact['mime_type'] ?? '', ['image/png','image/jpeg','image/webp'], true)
            || !is_string($artifact['content_base64'] ?? null)
            || strlen($artifact['content_base64']) > 180000) return false;
        $binary=base64_decode($artifact['content_base64'],true);
        if(!is_string($binary)||$binary===''||strlen($binary)>131072
            ||base64_encode($binary)!==$artifact['content_base64'])return false;
        $artifactTotalBytes+=strlen($binary);
        if($artifactTotalBytes>393216)return false;
        $normalizedArtifactName=strtolower($artifact['name']);
        if(isset($artifactNames[$normalizedArtifactName]))return false;
        $artifactNames[$normalizedArtifactName]=true;
        $image=@getimagesizefromstring($binary);
        $width=is_array($image)?($image[0]??null):null;
        $height=is_array($image)?($image[1]??null):null;
        if(!is_array($image)||($image['mime']??'')!==$artifact['mime_type']
            ||!is_int($width)||!is_int($height)||$width<1||$height<1
            ||$width>10000||$height>10000||($width*$height)>20000000)return false;
        $extension=pathinfo($artifact['name'],PATHINFO_EXTENSION);
        $expectedExtension=['image/png'=>'png','image/jpeg'=>['jpg','jpeg'],'image/webp'=>'webp'][$artifact['mime_type']]??null;
        if(!is_array($expectedExtension))$expectedExtension=[$expectedExtension];
        if(!in_array($extension,$expectedExtension,true))return false;
    }
    return true;
}
function google_reports_mark_order_needs_revision(string $id, string $note): void
{
    $orderId=$id;$filename=$id.'.json';
    if(preg_match('/\\Agoogle-reports-[1-5]\\z/D',$id)===1){
        $requestPath=google_reports_root().'/requests/'.$id.'.json';
        if(is_link($requestPath)||!is_file($requestPath))return;
        try{$request=google_reports_json_read($requestPath);}catch(Throwable){return;}
        $internalId=$request['internal_order_id']??$request['order_id']??null;
        if(($request['request_id']??'')!==$id||!is_string($internalId)||!cms_order_chatgpt_id_valid($internalId))return;
        $orderId=$internalId;
    }elseif(preg_match('/\\Agr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\z/D',$id)!==1)return;
    $note = substr(trim($note), 0, 1500);
    try {
        cms_order_chatgpt_update_local_order('google_reports', $orderId, [
            'status' => 'needs_revision',
            'status_note' => $note,
        ]);
        $statusPath = cms_order_chatgpt_remote_directory('google_reports', 'status') . '/' . $filename;
        google_reports_github_write($statusPath, [
            'schema_version' => 1,
            'module' => 'google_reports',
            'site_id' => cms_order_chatgpt_site_id(),
            'order_id' => $id,
            'internal_order_id' => $orderId,
            'status' => 'needs_revision',
            'updated_at' => gmdate(DATE_ATOM),
            'note' => $note,
        ], 'Request revision for Google Reports order ' . $orderId);
    } catch (Throwable $statusError) {
        error_log('Google Reports revision status could not be published for ' . $orderId . ': ' . get_class($statusError));
    }
}

function google_reports_migrate_legacy_orders(): array
{
    cms_order_chatgpt_storage_bootstrap();
    $result = ['registered' => 0, 'migrated' => 0, 'legacy_deliveries' => 0];
    $requests = google_reports_requests();
    $repository = cms_github_repository_settings();
    $connected = !empty(cms_github_connection_status()['connected']);
    foreach ($requests as $request) {
        $id = (string) ($request['request_id'] ?? '');
        if (preg_match('/\\Agr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\z/D', $id) !== 1) continue;
        $orderPath = cms_order_chatgpt_local_path('orders', 'google_reports', $id);
        if (is_file($orderPath) && !is_link($orderPath)) continue;
        $snapshotId = (string) ($request['snapshot_id'] ?? '');
        $snapshotPath = google_reports_root() . '/snapshots/' . $snapshotId . '.json';
        if (preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D', $snapshotId) !== 1
            || is_link($snapshotPath) || !is_file($snapshotPath)) continue;

        $createdAt = (string) ($request['created_at'] ?? gmdate(DATE_ATOM));
        $remoteOrderPath = cms_order_chatgpt_remote_directory('google_reports', 'orders') . '/' . $id . '.json';
        $remoteDeliveryPath = cms_order_chatgpt_remote_directory('google_reports', 'deliveries') . '/' . $id . '.json';
        $localOrder = [
            'schema_version' => CMS_ORDER_CHATGPT_SCHEMA,
            'module' => 'google_reports',
            'order_id' => $id,
            'site_id' => cms_order_chatgpt_site_id(),
            'status' => !empty($request['imported']) ? 'completed' : 'pending',
            'created_at' => $createdAt,
            'updated_at' => gmdate(DATE_ATOM),
            'order_path' => $remoteOrderPath,
            'delivery_path' => $remoteDeliveryPath,
            'task_title' => 'تحلیل گزارش تلفیقی گوگل',
            'source_package_type' => 'analysis_request',
            'migrated_from_legacy_queue' => true,
        ];

        if (!empty($request['imported'])) {
            $localOrder['completed_at'] = (string) ($request['imported_at'] ?? gmdate(DATE_ATOM));
            cms_order_chatgpt_json_write($orderPath, $localOrder);
            $result['registered']++;
            continue;
        }
        if (!$connected || $repository['repository'] === '') continue;

        // Repository-global legacy deliveries have no verified site owner; never import them.
        try {
            $snapshot = google_reports_delivery_read_local_state($snapshotPath, 'فایل آمار محلی سفارش قابل خواندن نیست؛ تحویل برای تلاش مجدد نگه داشته شد.');
            $package = google_reports_analysis_package_build($snapshot, $id, (string) ($request['trigger'] ?? 'manual'));
            cms_order_chatgpt_submit('google_reports', $id, $package, [
                'title' => 'تحلیل گزارش تلفیقی گوگل',
                'instructions' => 'ابتدا docs-cms/website-development/php-managed-website/modules/google_reports/CHATGPT_WORKFLOW.md و AI-ANALYSIS-GUIDE.md و سپس docs-cms/website-development/php-managed-website/order-chatgpt/google_reports/README.md و akampack/modules/google_reports/delivery.schema.json را بخوان؛ گزارش‌های گوگل آنالیتیکس و گوگل کنسول را فقط بر اساس داده‌های همین سفارش و با زبان فارسی ساده تحلیل کن و خروجی معتبر را در مسیر تحویل سفارش ثبت کن.',
            ]);
            $request['migrated_to_order_chatgpt'] = true;
            $request['github_path'] = $remoteOrderPath;
            $request['status'] = 'queued';
            $request['queued_at'] = gmdate(DATE_ATOM);
            google_reports_json_write(google_reports_root() . '/requests/' . $id . '.json', $request);
            $result['migrated']++;
        } catch (Throwable $migrationError) {
            $request['status'] = 'send_failed';
            $request['migration_error'] = substr($migrationError->getMessage(), 0, 1000);
            google_reports_json_write(google_reports_root() . '/requests/' . $id . '.json', $request);
            error_log('Google Reports legacy order migration failed for ' . $id . ': ' . get_class($migrationError));
        }
    }
    return $result;
}

function google_reports_delivery_read_local_state(string $path, string $context): array
{
    try {
        return google_reports_json_read($path);
    } catch (Throwable $readError) {
        throw new RuntimeException($context, 0, $readError);
    }
}

function google_reports_sync_deliveries_unlocked(): array {
    google_reports_migrate_legacy_orders();
    // Recover readable order-slot mappings before scanning status/delivery folders.
    // Running central sync first would cache LocalOrderMappingMissing as a rejection
    // even if the mapping were repaired later in this same request.
    $synced = ['statuses' => [], 'deliveries' => [], 'ignored' => [], 'ignored_statuses' => [], 'errors' => [], 'completion_markers' => []];
    $filenameByOrderId=[];
    try {
        $orderEntries=cms_github_workspace_request('GET',cms_order_chatgpt_remote_directory('google_reports','orders'));
        if(is_array($orderEntries)&&array_is_list($orderEntries)&&count($orderEntries)<=1000){
            foreach($orderEntries as $entry){
                $name=is_array($entry)?($entry['name']??null):null;
                if(!is_string($name)||preg_match('/\\Agoogle-reports-[1-5]\\.json\\z/D',$name)!==1)continue;
                $package=cms_order_chatgpt_github_read(cms_order_chatgpt_remote_directory('google_reports','orders').'/'.$name);
                $orderId=$package['internal_order_id']??$package['order_id']??null;
                $expectedOrderPath=cms_order_chatgpt_remote_directory('google_reports','orders').'/'.$name;
                $expectedDeliveryPath=cms_order_chatgpt_remote_directory('google_reports','deliveries').'/'.$name;
                $expectedStatusPath=cms_order_chatgpt_remote_directory('google_reports','status').'/'.$name;
                $packageDeliveryPath=$package['expected_delivery_path']??$package['delivery_path']??$package['delivery_file']??null;
                $packageMatches=($package['module']??null)==='google_reports'
                    && ($package['remote_order_filename']??null)===$name
                    && ($package['order_path']??null)===$expectedOrderPath
                    && $packageDeliveryPath===$expectedDeliveryPath
                    && ($package['status_path']??null)===$expectedStatusPath
                    && cms_order_chatgpt_remote_record_belongs_to_site($package);
                if(is_string($orderId)&&cms_order_chatgpt_id_valid($orderId)&&$packageMatches)$filenameByOrderId[$orderId]=$name;
            }
        }
    } catch(Throwable $mappingError) {
        error_log('Google Reports readable order mapping could not be refreshed: '.get_class($mappingError));
    }
    foreach (cms_order_chatgpt_local_orders('google_reports') as $centralOrder) {
        $centralId = (string) ($centralOrder['order_id'] ?? '');
        $filename=(string)($centralOrder['remote_order_filename']??$filenameByOrderId[$centralId]??'');if($filename===''&&preg_match('/\\Agr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\z/D',$centralId)===1)$filename=$centralId.'.json';if(!preg_match('/\\A(?:google-reports-[1-5]|gr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8})\\.json\\z/D',$filename))continue;
        // Legacy gr-*.json files are internal request IDs, not readable slot names.
        // Keep them as local legacy paths; only persist validated google-reports-[1-5].json names.
        if(($centralOrder['remote_order_filename']??null)!==$filename&&preg_match('/\\Agoogle-reports-[1-5]\\.json\\z/D',$filename)===1){
            cms_order_chatgpt_update_local_order('google_reports',$centralId,['remote_order_filename'=>$filename]);
        }
        $requestPath = google_reports_root() . '/requests/' . $filename;
        if (!is_file($requestPath) && preg_match('/\\Agr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\z/D',$centralId)===1) {
            $legacyRequestPath=google_reports_root().'/requests/'.$centralId.'.json';
            if(!is_link($legacyRequestPath)&&is_file($legacyRequestPath)){
                try{
                    $legacyRequest=google_reports_json_read($legacyRequestPath);
                    if(($legacyRequest['request_id']??'')===$centralId){
                        $legacyRequest['request_id']=substr($filename,0,-5);
                        $legacyRequest['order_id']=substr($filename,0,-5);
                        $legacyRequest['internal_order_id']=$centralId;
                        $legacyRequest['remote_order_filename']=$filename;
                        $legacyRequest['github_path']=google_reports_remote_order_directory().'/'.$filename;
                        google_reports_json_write($requestPath,$legacyRequest);
                        if(!@unlink($legacyRequestPath))error_log('Google Reports legacy local request could not be retired: '.$centralId);
                    }
                }catch(Throwable $migrationError){error_log('Google Reports legacy local request migration deferred: '.get_class($migrationError));}
            }
        }
        if (is_link($requestPath) || !is_file($requestPath)) continue;
        $requestLock = google_reports_open_private_lock(google_reports_root() . '/request-' . substr($filename,0,-5) . '.lock');
        if (!flock($requestLock, LOCK_EX | LOCK_NB)) {
            fclose($requestLock);
            error_log('Google Reports order status update deferred because the request is busy: ' . $centralId);
            continue;
        }
        try {
            $request = google_reports_json_read($requestPath);
            $requestInternalId=(string)($request['internal_order_id']??$request['order_id']??'');
            if ($requestInternalId !== $centralId || ($request['request_id'] ?? '') !== substr($filename,0,-5)) throw new RuntimeException('شناسه درخواست با فایل محلی مطابقت ندارد.');
            $request['order_id']=substr($filename,0,-5);
            $request['internal_order_id']=$centralId;
            $request['order_status'] = (string) ($centralOrder['status'] ?? 'pending');
            $request['order_status_note'] = (string) ($centralOrder['status_note'] ?? $centralOrder['error'] ?? '');
            $request['order_status_updated_at'] = (string) ($centralOrder['updated_at'] ?? '');
            google_reports_json_write($requestPath, $request);
        } catch (Throwable $stateError) {
            error_log('Google Reports order status update skipped: ' . get_class($stateError));
        } finally {
            flock($requestLock, LOCK_UN);
            fclose($requestLock);
        }
    }
    // The local filename mapping is now repaired and validated. Run central
    // synchronization exactly once so resolved preflight conditions never leak
    // into the rejected-delivery count or the admin diagnostics.
    $synced = cms_order_chatgpt_sync_module('google_reports');
    $returnedOrderFiles = [];
    foreach (cms_order_chatgpt_local_orders('google_reports') as $centralOrder) {
        if (($centralOrder['status'] ?? '') !== 'returned') continue;
        $returnedFilename = $centralOrder['remote_order_filename'] ?? null;
        if (is_string($returnedFilename) && $returnedFilename !== '') $returnedOrderFiles[$returnedFilename] = true;
    }
    $imported = [];
    $ignored = $synced['ignored'] ?? [];
    $deferred = [];
    $failures = [];
    // The central storage bootstrap creates only the shared deliveries root.
    // Ensure the module-specific directory exists even when GitHub has no delivery
    // files yet; otherwise a first-time sync fails while trying to scan an absent folder.
    cms_order_chatgpt_local_path('deliveries', 'google_reports', 'google-reports-bootstrap');
    $deliveryDirectory = cms_order_chatgpt_private_root() . '/deliveries/google_reports';
    foreach (google_reports_json_files($deliveryDirectory) as $deliveryPath) {
        $name = basename($deliveryPath);
        if (!preg_match('/\\A(?:google-reports-[1-5]|gr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8})\\.json\\z/D', $name)) continue;
        if (isset($returnedOrderFiles[$name])) continue;
        try {
            $delivery = cms_order_chatgpt_json_read($deliveryPath);
            if (!google_reports_delivery_is_valid($delivery, $name)) { $message='فایل تحویل با قرارداد delivery.schema.json سازگار نیست؛ خروجی را اصلاح کن.'; google_reports_mark_order_needs_revision((string) pathinfo($name, PATHINFO_FILENAME), $message); $ignored[] = $name; $failures[]=['file'=>$name,'type'=>'InvalidDeliverySchema','message'=>$message]; continue; }
            $requestPath = google_reports_root() . '/requests/' . $delivery['request_id'] . '.json';
            if (is_link($requestPath) || !is_file($requestPath)) { $deferred[]=$name; $failures[]=['file'=>$name,'type'=>'LocalRequestMissing','message'=>'درخواست محلی متناظر با فایل تحویل پیدا نشد؛ پس از بازیابی فایل درخواست دوباره همگام‌سازی می‌شود.']; continue; }
            $requestLock = google_reports_open_private_lock(google_reports_root() . '/request-' . $delivery['request_id'] . '.lock');
            if (!flock($requestLock, LOCK_EX | LOCK_NB)) {
                fclose($requestLock);
                $deferred[] = $name;
                $failures[]=['file'=>$name,'type'=>'RequestBusy','message'=>'درخواست گزارش در فرایند دیگری قفل است؛ دریافت بعدی آن را دوباره بررسی می‌کند.'];
                error_log('Google Reports delivery import deferred because the request is busy: ' . $delivery['request_id']);
                continue;
            }
            try {
            $local = google_reports_delivery_read_local_state($requestPath, 'فایل درخواست محلی گزارش قابل خواندن نیست؛ تحویل برای تلاش مجدد نگه داشته شد.');
                if (($local['request_id'] ?? '') !== $delivery['request_id']) { $message='شناسه درخواست با آرشیو محلی مطابقت ندارد.'; google_reports_mark_order_needs_revision((string) $delivery['request_id'], $message); $ignored[] = $name; $failures[]=['file'=>$name,'type'=>'RequestIdentityMismatch','message'=>$message]; continue; }
                if (!empty($local['imported'])) {
                    $historyOrderId = (string) ($local['internal_order_id'] ?? '');
                    if (!cms_order_chatgpt_id_valid($historyOrderId)) { $ignored[] = $name; $failures[]=['file'=>$name,'type'=>'InvalidHistoryOrderId','message'=>'شناسه داخلی تاریخچه گزارش معتبر نیست.']; continue; }
                    $historyPath = google_reports_root() . '/history/' . $historyOrderId . '.json';
                    $historyReady = false;
                    if (!is_link($historyPath) && is_file($historyPath)) {
                        try {
                            $existingHistory = google_reports_delivery_read_local_state($historyPath, 'تاریخچه محلی گزارش قابل خواندن نیست؛ بازیابی برای تلاش مجدد نگه داشته شد.');
                            $historyAnalysis = $existingHistory['analysis'] ?? null;
                            $expectedSourceFile = cms_order_chatgpt_remote_directory('google_reports', 'deliveries') . '/' . $name;
                            $historyReady = ($existingHistory['schema_version'] ?? null) === 1
                                && ($existingHistory['request_id'] ?? '') === $delivery['request_id']
                                && ($existingHistory['order_id'] ?? '') === $delivery['request_id']
                                && ($existingHistory['internal_order_id'] ?? '') === (string) ($local['internal_order_id'] ?? $local['order_id'] ?? '')
                                && ($existingHistory['snapshot_id'] ?? '') === (string) ($local['snapshot_id'] ?? '')
                                && google_reports_delivery_object_is_valid($existingHistory['site'] ?? null)
                                && google_reports_delivery_object_is_valid($existingHistory['period'] ?? null)
                                && google_reports_delivery_object_is_valid($historyAnalysis)
                                && is_string($historyAnalysis['overview'] ?? null)
                                && trim($historyAnalysis['overview']) !== ''
                                && is_array($historyAnalysis['findings'] ?? null)
                                && array_is_list($historyAnalysis['findings'])
                                && is_array($historyAnalysis['actions'] ?? null)
                                && array_is_list($historyAnalysis['actions'])
                                && is_array($existingHistory['evidence'] ?? null)
                                && array_is_list($existingHistory['evidence'])
                                && is_array($existingHistory['actions'] ?? null)
                                && array_is_list($existingHistory['actions'])
                                && ($existingHistory['source_file'] ?? '') === $expectedSourceFile
                                && is_array($existingHistory['artifacts'] ?? null)
                                && array_is_list($existingHistory['artifacts']);
                            if ($historyReady && array_key_exists('artifacts', $delivery)) {
                                $recoveredArtifacts = cms_order_chatgpt_save_artifacts(
                                    'google_reports',
                                    (string) ($local['internal_order_id'] ?? $local['order_id'] ?? ''),
                                    $delivery
                                );
                                $existingHistory['artifacts'] = $recoveredArtifacts;
                                cms_order_chatgpt_update_local_order(
                                    'google_reports',
                                    (string) ($local['internal_order_id'] ?? $local['order_id'] ?? ''),
                                    ['artifacts' => $recoveredArtifacts]
                                );
                            }
                            if ($historyReady) {
                                foreach ($existingHistory['artifacts'] as $artifactMetadata) {
                                    if (!is_array($artifactMetadata)
                                        || !is_string($artifactMetadata['name'] ?? null)
                                        || !in_array($artifactMetadata['mime_type'] ?? null, ['image/png', 'image/jpeg', 'image/webp'], true)
                                        || !is_int($artifactMetadata['size'] ?? null)
                                        || $artifactMetadata['size'] < 1 || $artifactMetadata['size'] > 131072) {
                                        $historyReady = false;
                                        break;
                                    }
                                    $artifactPath = cms_order_chatgpt_artifact_path(
                                        'google_reports',
                                        (string) ($local['internal_order_id'] ?? $local['order_id'] ?? ''),
                                        $artifactMetadata['name']
                                    );
                                    clearstatcache(true, $artifactPath);
                                    $artifactStat = @lstat($artifactPath);
                                    if (!is_array($artifactStat) || (($artifactStat['mode'] & 0170000) !== 0100000)
                                        || is_link($artifactPath) || (int) $artifactStat['size'] !== $artifactMetadata['size']) {
                                        $historyReady = false;
                                        break;
                                    }
                                }
                            }
                            if ($historyReady) {
                                google_reports_json_write($historyPath, $existingHistory);
                            }
                        } catch (Throwable $historyRecoveryError) {
                            error_log('Google Reports imported history recovery deferred: ' . get_class($historyRecoveryError));
                            throw $historyRecoveryError;
                        }
                    }
                    if ($historyReady) {
                        cms_order_chatgpt_mark_completed('google_reports', (string)($local['internal_order_id']??$local['order_id']??''), ['already_imported' => true]);
                        if(is_file($deliveryPath)&&!@unlink($deliveryPath)){$deferred[]=$name;$failures[]=['file'=>$name,'type'=>'DeliveryCleanupDeferred','message'=>'تاریخچه وارد شده اما پاک‌سازی فایل تحویل به اجرای بعدی موکول شد.'];}
                        continue;
                    }
                    // Do not discard the delivery: rebuild missing or inconsistent history below.
                    $local['imported'] = false;
                }
                $snapshotId = (string) ($local['snapshot_id'] ?? '');
                if (preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D', $snapshotId) !== 1) { google_reports_mark_order_needs_revision((string) $delivery['request_id'], 'نسخه آمار اصلی برای این سفارش پیدا نشد.'); $ignored[] = $name; continue; }
                $snapshotPath = google_reports_root() . '/snapshots/' . $snapshotId . '.json';
                if (is_link($snapshotPath) || !is_file($snapshotPath)) { $message='فایل آمار اصلی سفارش در فضای خصوصی پیدا نشد.'; google_reports_mark_order_needs_revision((string) $delivery['request_id'], $message); $ignored[] = $name; $failures[]=['file'=>$name,'type'=>'SnapshotMissing','message'=>$message]; continue; }
                $snapshot = google_reports_json_read($snapshotPath);
                if (($delivery['site'] ?? null) != ($snapshot['site'] ?? null) || ($delivery['period'] ?? null) != ($snapshot['period'] ?? null)) { $message='مشخصات سایت یا بازه زمانی تحویل با سفارش اصلی یکسان نیست.'; google_reports_mark_order_needs_revision((string) $delivery['request_id'], $message); $ignored[] = $name; $failures[]=['file'=>$name,'type'=>'SnapshotIdentityMismatch','message'=>$message]; continue; }
                $orderId=(string)($local['internal_order_id']??$local['order_id']??'');if(!cms_order_chatgpt_id_valid($orderId))throw new RuntimeException('شناسه داخلی سفارش گزارش معتبر نیست.');
                $readableOrderId=(string)($local['request_id']??'');if($readableOrderId!==$delivery['request_id'])throw new RuntimeException('شناسه قابل‌نمایش سفارش با فایل تحویل مطابقت ندارد.');
                try { $centralOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'google_reports', $orderId)); }
                catch (Throwable $localOrderReadError) { throw new RuntimeException('رکورد سفارش گزارش در فضای خصوصی قابل خواندن نیست؛ تحویل برای تلاش مجدد نگه داشته شد.', 0, $localOrderReadError); }
                $artifactMetadata = is_array($centralOrder['artifacts'] ?? null) ? $centralOrder['artifacts'] : [];
                if (array_key_exists('artifacts', $delivery)) {
                    $artifactMetadata = cms_order_chatgpt_save_artifacts('google_reports', $orderId, $delivery);
                    cms_order_chatgpt_update_local_order('google_reports', $orderId, ['artifacts' => $artifactMetadata]);
                }
                if (!is_array($artifactMetadata) || !array_is_list($artifactMetadata)) {
                    throw new RuntimeException('فهرست فایل‌های تاریخچه گزارش معتبر نیست.');
                }
                foreach ($artifactMetadata as $artifactEntry) {
                    if (!is_array($artifactEntry)
                        || !is_string($artifactEntry['name'] ?? null)
                        || !in_array($artifactEntry['mime_type'] ?? null, ['image/png', 'image/jpeg', 'image/webp'], true)
                        || !is_int($artifactEntry['size'] ?? null)
                        || $artifactEntry['size'] < 1 || $artifactEntry['size'] > 131072) {
                        throw new RuntimeException('مشخصات فایل پیوست تاریخچه گزارش معتبر نیست.');
                    }
                    $artifactPath = cms_order_chatgpt_artifact_path('google_reports', $orderId, $artifactEntry['name']);
                    clearstatcache(true, $artifactPath);
                    $artifactStat = @lstat($artifactPath);
                    if (!is_array($artifactStat) || (($artifactStat['mode'] & 0170000) !== 0100000)
                        || is_link($artifactPath) || (int) $artifactStat['size'] !== $artifactEntry['size']) {
                        throw new RuntimeException('فایل پیوست تاریخچه گزارش موجود یا کامل نیست؛ تحویل برای بازیابی نگه داشته شد.');
                    }
                }
                $history = [
                    'schema_version' => 1,
                    'request_id' => $delivery['request_id'],
                    'order_id' => $readableOrderId,
                    'internal_order_id' => $orderId,
                    'snapshot_id' => $snapshotId,
                    'created_at' => (string) ($delivery['created_at'] ?? gmdate(DATE_ATOM)),
                    'received_at' => gmdate(DATE_ATOM),
                    'site' => $snapshot['site'],
                    'period' => $snapshot['period'],
                    'analysis' => $delivery['analysis'],
                    'evidence' => is_array($delivery['evidence'] ?? null) ? $delivery['evidence'] : [],
                    'actions' => is_array($delivery['actions'] ?? null) ? $delivery['actions'] : [],
                    'artifacts' => $artifactMetadata,
                    'source_file' => cms_order_chatgpt_remote_directory('google_reports', 'deliveries') . '/' . $name,
                ];
                $historyFile = $orderId . '.json';
                google_reports_json_write(google_reports_root() . '/history/' . $historyFile, $history);
                $local['imported'] = true;
                $local['imported_at'] = gmdate(DATE_ATOM);
                $local['delivery_path'] = $history['source_file'];
                google_reports_json_write($requestPath, $local);
                cms_order_chatgpt_mark_completed('google_reports', $orderId, ['history_file' => $historyFile]);
                if(!@unlink($deliveryPath))throw new RuntimeException('پاک‌سازی فایل تحویل واردشده پس از ثبت تاریخچه ممکن نشد.');
            $imported[] = $delivery['request_id'];
            } finally {
                flock($requestLock, LOCK_UN);
                fclose($requestLock);
            }
        } catch (Throwable $deliveryError) {
            error_log('Google Reports delivery import skipped for file ' . $name . ': ' . get_class($deliveryError) . ' / ' . $deliveryError->getMessage());
            $permanentDeliveryFailure = $deliveryError instanceof InvalidArgumentException
                || $deliveryError instanceof DomainException || $deliveryError instanceof JsonException;
            if (!$permanentDeliveryFailure) $deferred[] = $name;
            $failures[] = ['file'=>$name,'type'=>get_class($deliveryError),'message'=>substr($deliveryError->getMessage(),0,500)];
        }
    }
    // Recover completion for reports imported by an earlier version/run where the
    // delivery file was already removed but the local order remained pending.
    // The local request + validated history must agree on both readable and internal IDs.
    foreach (cms_order_chatgpt_local_orders('google_reports') as $centralOrder) {
        $centralId = (string) ($centralOrder['order_id'] ?? '');
        if (!cms_order_chatgpt_id_valid($centralId) || ($centralOrder['status'] ?? '') === 'completed') continue;
        $filename = (string) ($centralOrder['remote_order_filename'] ?? '');
        if (!preg_match('/\\Agoogle-reports-[1-5]\\.json\\z/D', $filename)) continue;
        $readableId = substr($filename, 0, -5);
        $requestPath = google_reports_root() . '/requests/' . $filename;
        $historyPath = google_reports_root() . '/history/' . $centralId . '.json';
        if (is_link($requestPath) || !is_file($requestPath) || is_link($historyPath) || !is_file($historyPath)) continue;
        try {
            $request = google_reports_json_read($requestPath);
            $history = google_reports_json_read($historyPath);
            $snapshotId = (string) ($request['snapshot_id'] ?? '');
            $historyAnalysis = $history['analysis'] ?? null;
            $historySource = cms_order_chatgpt_remote_directory('google_reports', 'deliveries') . '/' . $filename;
            $verifiedImportedHistory = !empty($request['imported'])
                && ($request['request_id'] ?? null) === $readableId
                && (string) ($request['internal_order_id'] ?? $request['order_id'] ?? '') === $centralId
                && preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D', $snapshotId) === 1
                && ($history['schema_version'] ?? null) === 1
                && ($history['request_id'] ?? null) === $readableId
                && ($history['order_id'] ?? null) === $readableId
                && ($history['internal_order_id'] ?? null) === $centralId
                && ($history['snapshot_id'] ?? null) === $snapshotId
                && ($history['source_file'] ?? null) === $historySource
                && is_array($historyAnalysis)
                && is_string($historyAnalysis['overview'] ?? null)
                && trim($historyAnalysis['overview']) !== '';
            if ($verifiedImportedHistory) {
                cms_order_chatgpt_mark_completed('google_reports', $centralId, ['history_file' => $readableId . '.json', 'recovered_from_imported_history' => true]);
            }
        } catch (Throwable $recoveryError) {
            error_log('Google Reports imported-order completion recovery deferred for ' . $centralId . ': ' . get_class($recoveryError) . ' / ' . $recoveryError->getMessage());
        }
    }
    // Recover local completion directly from the authoritative, site-scoped order and delivery.
    // This does not depend on a history filename that may belong to an older reused readable slot.
    foreach (cms_order_chatgpt_local_orders('google_reports') as $centralOrder) {
        $centralId = (string) ($centralOrder['order_id'] ?? '');
        if (!cms_order_chatgpt_id_valid($centralId) || ($centralOrder['status'] ?? '') === 'completed') continue;
        $filename = (string) ($centralOrder['remote_order_filename'] ?? '');
        if (!preg_match('/\\Agoogle-reports-[1-5]\\.json\\z/D', $filename)) continue;
        try {
            $readableId = substr($filename, 0, -5);
            $requestPath = google_reports_root() . '/requests/' . $filename;
            if (is_link($requestPath) || !is_file($requestPath)) continue;
            $request = google_reports_json_read($requestPath);
            if (($request['request_id'] ?? null) !== $readableId
                || (string) ($request['internal_order_id'] ?? $request['order_id'] ?? '') !== $centralId
                || !is_string($request['snapshot_id'] ?? null)
                || preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D', $request['snapshot_id']) !== 1) continue;
            $orderPath = (string) ($centralOrder['order_path'] ?? '');
            $deliveryPath = (string) ($centralOrder['delivery_path'] ?? '');
            $expectedOrderPath = cms_order_chatgpt_remote_directory('google_reports', 'orders') . '/' . $filename;
            $expectedDeliveryPath = cms_order_chatgpt_remote_directory('google_reports', 'deliveries') . '/' . $filename;
            if ($orderPath !== $expectedOrderPath || $deliveryPath !== $expectedDeliveryPath) continue;
            $remoteOrder = cms_order_chatgpt_github_read($orderPath);
            $remoteDelivery = cms_order_chatgpt_github_read($deliveryPath);
            $remoteInternalId = $remoteOrder['internal_order_id'] ?? $remoteOrder['order_id'] ?? null;
            if (!cms_order_chatgpt_remote_record_belongs_to_site($remoteOrder)
                || ($remoteOrder['module'] ?? null) !== 'google_reports'
                || $remoteInternalId !== $centralId
                || ($remoteOrder['request_id'] ?? null) !== $readableId
                || ($remoteOrder['status'] ?? null) !== 'delivery_received'
                || ($remoteOrder['queue_status'] ?? null) !== 'completed'
                || !cms_order_chatgpt_remote_record_belongs_to_site($remoteDelivery)
                || !google_reports_delivery_is_valid($remoteDelivery, $filename)
                || ($remoteDelivery['request_id'] ?? null) !== $readableId) continue;
            cms_order_chatgpt_mark_completed('google_reports', $centralId, [
                'recovered_from_authoritative_site_delivery' => true,
                'request_id' => $readableId,
                'snapshot_id' => $request['snapshot_id'],
            ]);
        } catch (Throwable $authoritativeRecoveryError) {
            error_log('Google Reports authoritative local completion recovery deferred for ' . $centralId . ': ' . get_class($authoritativeRecoveryError) . ' / ' . $authoritativeRecoveryError->getMessage());
        }
    }
    if (function_exists('google_reports_recent_context')) {
        try {
            require_once dirname(__DIR__, 2) . '/app/seo.php';
            $coreReport = google_reports_recent_context(5);
            if (!empty($coreReport['available'])) {
                $storedCoreReport = cms_seo_report_get();
                $storedDate = (string) ($storedCoreReport['primary_report_created_at'] ?? '');
                $incomingDate = (string) ($coreReport['primary_report_created_at'] ?? '');
                if (empty($storedCoreReport['available']) || $storedDate === '' || $incomingDate === '' || strcmp($incomingDate, $storedDate) >= 0) {
                    cms_seo_report_store($coreReport);
                }
                try {
                    cms_seo_report_publish_to_github();
                } catch (Throwable $publishError) {
                    $failures[] = ['type' => 'core_seo_report_publish', 'message' => 'گزارش در سئوی لوکال ذخیره شد، اما انتشار آن در GitHub ناموفق بود: ' . substr($publishError->getMessage(), 0, 300)];
                    error_log('Core SEO report GitHub publication deferred: ' . get_class($publishError));
                }
            }
        } catch (Throwable $coreReportError) {
            $failures[] = ['type' => 'core_seo_report_store', 'message' => 'ثبت گزارش در هسته سئو ناموفق بود: ' . substr($coreReportError->getMessage(), 0, 300)];
            error_log('Core SEO report persistence failed: ' . get_class($coreReportError));
        }
    }
    return ['imported' => $imported, 'ignored' => array_values(array_unique($ignored)), 'deferred' => array_values(array_unique($deferred)), 'ignored_statuses' => $synced['ignored_statuses'] ?? [], 'statuses' => $synced['statuses'] ?? [], 'downloaded_deliveries' => $synced['deliveries'] ?? [], 'sync_errors' => $synced['errors'] ?? [], 'failures' => $failures];
}
function google_reports_sync_deliveries(): array {
    $lock=google_reports_open_private_lock(google_reports_root().'/delivery-sync.lock');
    if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);throw new RuntimeException('همگام‌سازی تحویل‌ها در حال اجراست؛ کمی بعد دوباره تلاش کنید.');}
    try{return google_reports_sync_deliveries_unlocked();}
    finally{flock($lock,LOCK_UN);fclose($lock);}
}
function google_reports_next_due(array $schedule): bool {
    if(empty($schedule['enabled']))return false;
    $zone=new DateTimeZone('Asia/Tehran');
    $now=new DateTimeImmutable('now',$zone);$start=new DateTimeImmutable((string)($schedule['start_date']??'today'),$zone);
    if($now<$start->setTime(0,0))return false;
    $next=(string)($schedule['next_run_at']??'');
    return $next===''||$now>=new DateTimeImmutable($next);
}
