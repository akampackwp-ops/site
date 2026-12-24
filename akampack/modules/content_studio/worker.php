<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'){http_response_code(403);exit("CLI only.\n");}
require_once dirname(__DIR__,2).'/app/bootstrap.php';
if(!defined('CMS_INSTALLED')||!CMS_INSTALLED)exit("CMS is not installed.\n");
$configPath=dirname(__DIR__,2).'/config.php';
$config=require $configPath;
$pdo=cms_db($config);
$GLOBALS['pdo']=$pdo;
require_once dirname(__DIR__,2).'/app/authorization.php';
require_once dirname(__DIR__,2).'/app/content_repository.php';
require_once dirname(__DIR__,2).'/app/media_repository.php';
require_once __DIR__.'/lib.php';

// Local outbox publication is manual and is performed only from the GitHub dashboard.

function content_studio_worker_update_article(string $file,string $stateKey,array $result):bool {
    try{$path=content_studio_article_path($file);$article=content_studio_json_read($path);$article['state'][$stateKey]=$result;if($stateKey==='website_publish'&&($result['status']??'')==='published'&&is_array($article['state']['cms_draft']??null)){$article['state']['cms_draft']['status']='published';$article['state']['cms_draft']['published_at']=(string)($result['published_at']??gmdate(DATE_ATOM));}content_studio_json_write($path,$article);return true;}
    catch(Throwable $e){error_log('[Content Studio worker] Article status update failed: '.get_class($e));return false;}
}
function content_studio_worker_process(int $limit=10):array {
    content_studio_storage_bootstrap();$queueDir=content_studio_storage_root().'/queue';$lockPath=$queueDir.'/.queue-worker.lock';
    if(is_link($queueDir)||!is_dir($queueDir)||is_link($lockPath))throw new RuntimeException('مسیر قفل worker معتبر نیست.');
    $lockBefore=@lstat($lockPath);
    if($lockBefore!==false&&(($lockBefore['mode']??0)&0170000)!==0100000)throw new RuntimeException('نوع فایل قفل worker معتبر نیست.');
    $lock=@fopen($lockPath,'c+b');if(!$lock)throw new RuntimeException('فایل قفل worker ساخته نشد.');
    try{
        $lockOpened=@fstat($lock);$lockAfter=@lstat($lockPath);
        if(!is_array($lockOpened)||(($lockOpened['mode']??0)&0170000)!==0100000||!is_array($lockAfter)||(($lockAfter['mode']??0)&0170000)!==0100000||($lockOpened['dev']??null)!==($lockAfter['dev']??null)||($lockOpened['ino']??null)!==($lockAfter['ino']??null))throw new RuntimeException('هویت فایل قفل worker قابل تأیید نیست.');
        if(PHP_OS_FAMILY!=='Windows'){
            if(!@chmod($lockPath,0600))throw new RuntimeException('تنظیم مجوز خصوصی قفل worker ناموفق بود.');
            clearstatcache(true,$lockPath);$lockMode=@fstat($lock);$verifiedLockPath=@lstat($lockPath);
            if(!is_array($lockMode)||!is_array($verifiedLockPath)||($lockMode['dev']??null)!==($lockOpened['dev']??null)||($lockMode['ino']??null)!==($lockOpened['ino']??null)||($verifiedLockPath['dev']??null)!==($lockOpened['dev']??null)||($verifiedLockPath['ino']??null)!==($lockOpened['ino']??null)||(($lockMode['mode']??0)&0777)!==0600)throw new RuntimeException('مجوز خصوصی قفل worker قابل تأیید نیست.');
        }
        if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return['status'=>'locked','processed'=>0,'items'=>[]];}
    }catch(Throwable $e){fclose($lock);throw $e;}
    $items=[];$processed=0;
    try{
        try{content_studio_feedback_index_recover_pending();}
        catch(Throwable $feedbackSyncError){error_log('[Content Studio worker] Pending feedback index recovery deferred: '.get_class($feedbackSyncError));}
        $zone=new DateTimeZone('Asia/Tehran');$now=new DateTimeImmutable('now',$zone);
        $staleBefore=$now->modify('-30 minutes');
        foreach(content_studio_queue_items() as $stale){
            if(($stale['queue_type']??'')!=='website'||($stale['status']??'')!=='processing')continue;
            $startedAt=$stale['started_at']??null;
            try{
                if(!is_string($startedAt)||preg_match('/\\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}[+-][0-9]{2}:[0-9]{2}\\z/D',$startedAt)!==1)throw new RuntimeException('زمان شروع پردازش ثبت نشده یا قالب آن معتبر نیست.');
                $started=DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:sP',$startedAt);
                $startErrors=DateTimeImmutable::getLastErrors();
                if(!$started||($startErrors!==false&&($startErrors['warning_count']>0||$startErrors['error_count']>0)))throw new RuntimeException('تاریخ شروع پردازش معتبر نیست.');
            }catch(Throwable $e){
                $stale['status']='needs_review';
                $stale['last_error']='زمان شروع پردازش معتبر نیست؛ برای جلوگیری از انتشار تکراری، بررسی دستی لازم است.';
                $stale['review_required_at']=gmdate(DATE_ATOM);
                $staleFile=(string)($stale['_file']??'');
                if(preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}-website\\.json\\z/D',$staleFile)===1)content_studio_json_write($queueDir.'/'.$staleFile,$stale);
                continue;
            }
            $staleFile=(string)($stale['_file']??'');
            if($started>$now){
                $stale['status']='needs_review';
                $stale['last_error']='زمان شروع پردازش در آینده ثبت شده است؛ اختلاف ساعت یا دستکاری داده باید بررسی شود.';
                $stale['review_required_at']=gmdate(DATE_ATOM);
                if(preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}-website\\.json\\z/D',$staleFile)===1&&str_ends_with($staleFile,'-'.(string)$stale['queue_type'].'.json'))content_studio_json_write($queueDir.'/'.$staleFile,$stale);
                continue;
            }
            if($started>=$staleBefore)continue;
            if(preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}-website\\.json\\z/D',$staleFile)!==1||!str_ends_with($staleFile,'-'.(string)$stale['queue_type'].'.json'))continue;
            $stale['status']='needs_review';
            $stale['last_error']='اجرای قبلی Worker ناتمام مانده است؛ نتیجه انتشار ممکن است نامشخص باشد. برای جلوگیری از انتشار تکراری، بررسی دستی لازم است.';
            $stale['review_required_at']=gmdate(DATE_ATOM);
            content_studio_json_write($queueDir.'/'.$staleFile,$stale);
        }
        global $pdo;if(!$pdo instanceof PDO)throw new RuntimeException('اتصال پایگاه داده برای پردازش صف برقرار نیست.');
        foreach(content_studio_queue_items()as$item){
            if($processed>=$limit)break;
            $type=(string)($item['queue_type']??'');
            if($type!=='website'||($item['status']??'queued')!=='queued')continue;
            $queueFile=(string)($item['_file']??'');
            if(preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}-website\\.json\\z/D',$queueFile)!==1)continue;
            if(!str_ends_with($queueFile,'-'.$type.'.json'))continue;
            try{
                $scheduleValue=$item['schedule_at']??null;
                if(!is_string($scheduleValue)||preg_match('/\\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}[+-][0-9]{2}:[0-9]{2}\\z/D',$scheduleValue)!==1)throw new RuntimeException('زمان انتشار ثبت نشده یا قالب آن معتبر نیست.');
                $scheduled=DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:sP',$scheduleValue);
                $dateErrors=DateTimeImmutable::getLastErrors();
                if(!$scheduled||($dateErrors!==false&&($dateErrors['warning_count']>0||$dateErrors['error_count']>0)))throw new RuntimeException('تاریخ یا منطقه زمانی انتشار معتبر نیست.');
            }catch(Throwable $e){
                $item['status']='needs_review';
                $item['last_error']='زمان انتشار خالی یا نامعتبر است؛ برای جلوگیری از پردازش ناخواسته، بررسی دستی لازم است.';
                $item['review_required_at']=gmdate(DATE_ATOM);
                content_studio_json_write($queueDir.'/'.$queueFile,$item);
                continue;
            }
            if($scheduled>$now)continue;
            $articleFile=$item['article_file']??null;
            if(!is_string($articleFile)||preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}\\.json\\z/D',$articleFile)!==1||content_studio_article_is_deleted($articleFile)){
                $item['status']='needs_review';
                $item['last_error']='شناسه مقاله صف معتبر نیست یا مقاله حذف شده است؛ پردازش متوقف شد.';
                $item['review_required_at']=gmdate(DATE_ATOM);
                content_studio_json_write($queueDir.'/'.$queueFile,$item);
                continue;
            }
            $articlePath=content_studio_article_path($articleFile);
            if(is_link($articlePath)||!is_file($articlePath)){
                $item['status']='needs_review';
                $item['last_error']='فایل مقاله صف پیدا نشد یا مسیر آن معتبر نیست؛ پردازش متوقف شد.';
                $item['review_required_at']=gmdate(DATE_ATOM);
                content_studio_json_write($queueDir.'/'.$queueFile,$item);
                continue;
            }
            try{
                $sourceArticle=content_studio_json_read($articlePath);
                if(!empty($sourceArticle['feedback']['archived']))throw new RuntimeException('مقاله مبدأ بایگانی شده است.');
                $queueDraft=is_array($item['cms_draft']??null)?$item['cms_draft']:[];
                $sourceDraft=is_array($sourceArticle['state']['cms_draft']??null)?$sourceArticle['state']['cms_draft']:[];
                $queuePublicId=$queueDraft['public_id']??null;
                $sourcePublicId=$sourceDraft['public_id']??null;
                $queueSourceHash=$queueDraft['source_hash']??null;
                $sourceHash=$sourceDraft['source_hash']??null;
                if(!is_string($queuePublicId)||$queuePublicId===''||!is_string($sourcePublicId)||$sourcePublicId!==$queuePublicId
                    ||!is_string($queueSourceHash)||preg_match('/\\A[a-f0-9]{64}\\z/D',$queueSourceHash)!==1
                    ||!is_string($sourceHash)||!hash_equals($queueSourceHash,$sourceHash)
                    ||!is_string($queueDraft['content_type']??null)||$queueDraft['content_type']!=='article'
                    ||!is_string($sourceDraft['content_type']??null)||$sourceDraft['content_type']!=='article'){
                    throw new RuntimeException('هویت پیش‌نویس صف با مقاله مبدأ مطابقت ندارد.');
                }
            }catch(Throwable $sourceError){
                $item['status']='needs_review';
                $item['last_error']='مقاله مبدأ بایگانی شده، ناقص یا با هویت پیش‌نویس صف نامنطبق است؛ پردازش متوقف شد.';
                $item['review_required_at']=gmdate(DATE_ATOM);
                content_studio_json_write($queueDir.'/'.$queueFile,$item);
                continue;
            }
            $attemptCount=$item['attempts']??0;
            if(!is_int($attemptCount)||$attemptCount<0){
                $item['status']='needs_review';
                $item['last_error']='شمارنده تلاش پردازش صف معتبر نیست؛ برای جلوگیری از پردازش ناخواسته بررسی دستی لازم است.';
                $item['review_required_at']=gmdate(DATE_ATOM);
                content_studio_json_write($queueDir.'/'.$queueFile,$item);
                continue;
            }
            $queuePath=$queueDir.'/'.$queueFile;$item['status']='processing';$item['started_at']=gmdate(DATE_ATOM);$item['attempts']=$attemptCount+1;content_studio_json_write($queuePath,$item);$processed++;
            $result=['status'=>'failed','queue_type'=>$type,'started_at'=>$item['started_at']];
            if($type==='website'){
                try{
                    $draft=is_array($item['cms_draft']??null)?$item['cms_draft']:[];
                    $publicId=$draft['public_id']??null;$sourceHash=$draft['source_hash']??null;$actorId=$draft['actor_id']??null;$contentType=$draft['content_type']??null;
                    if(!is_int($actorId)||$actorId<1||!is_string($publicId)||$publicId===''||!is_string($sourceHash)||preg_match('/\\A[a-f0-9]{64}\\z/D',$sourceHash)!==1||!is_string($contentType)||$contentType!=='article')throw new RuntimeException('اطلاعات پیش‌نویس برای انتشار زمان‌بندی‌شده کامل نیست؛ پیش‌نویس را دوباره از ماژول بسازید.');
                    if(!function_exists('cms_content_repository_find'))throw new RuntimeException('مخزن محتوا برای بررسی نسخه پیش‌نویس در دسترس نیست.');
                    $cmsContent=cms_content_repository_find($pdo,$publicId);
                    if(!is_array($cmsContent)||($cmsContent['content_type']??'')!=='article'||($cmsContent['status']??'')!=='draft'
                        ||!is_string($cmsContent['source_hash']??null)||!hash_equals($sourceHash,$cmsContent['source_hash'])
                        ||!content_studio_draft_source_matches(is_array($cmsContent['source_document']['content']??null)?$cmsContent['source_document']['content']:[],$sourceArticle,$articleFile)){
                        throw new RuntimeException('نسخه پیش‌نویس CMS با مقاله و صف انتشار یکسان نیست؛ انتشار متوقف شد.');
                    }
                    $published=cms_content_repository_set_publish_state($pdo,$actorId,$publicId,$contentType,$sourceHash,'draft','published');
                    $result=['status'=>'published','queue_type'=>'website','public_id'=>$published['public_id'],'published_at'=>gmdate(DATE_ATOM),'source_hash'=>$published['source_hash']];
                    $item['status']='published';$item['completed_at']=$result['published_at'];$item['results']=$result;
                    if(!content_studio_worker_update_article((string)($item['article_file']??''),'website_publish',$result)){
                        $item['status']='needs_review';$item['last_error']='انتشار در CMS موفق شد، اما ثبت نتیجه در فایل مقاله ناموفق بود؛ برای همگام‌سازی وضعیت بررسی دستی لازم است.';$item['review_required_at']=gmdate(DATE_ATOM);
                    }
                }catch(Throwable $publishError){
                    $result['error']=(function_exists('mb_substr')?mb_substr($publishError->getMessage(),0,700,'UTF-8'):substr($publishError->getMessage(),0,700));
                    $result['completed_at']=gmdate(DATE_ATOM);$item['status']='failed';$item['last_error']=$result['error'];$item['completed_at']=$result['completed_at'];
                    if(!content_studio_worker_update_article((string)($item['article_file']??''),'website_publish',$result)){
                        $item['status']='needs_review';$item['last_error']='انتشار وب‌سایت با خطا متوقف شد و ثبت نتیجه خطا در فایل مقاله نیز ناموفق بود؛ وضعیت نهایی CMS باید دستی بررسی شود.';$item['review_required_at']=gmdate(DATE_ATOM);
                    }
                }
            }
            content_studio_json_write($queuePath,$item);
            $items[]=['file'=>$queueFile,'queue_type'=>$type,'status'=>$item['status'],'results'=>$result['channels']??$result,'error'=>$result['error']??$item['last_error']??''];
        }
        $registrySync=['status'=>'not_needed'];
        if($processed>0){
            try{
                $registrySync=['status'=>'updated']+content_studio_publish_shared_indexes($GLOBALS['pdo']??null);
            }catch(Throwable $registryError){
                error_log('[Content Studio worker] Shared content registry refresh failed: '.get_class($registryError));
                $registrySync=['status'=>'needs_sync','message'=>'وضعیت انتشار ثبت شد، اما همگام‌سازی فهرست مشترک محتوا نیازمند تلاش مجدد است.'];
            }
        }
        return['status'=>'ok','processed'=>$processed,'items'=>$items,'registry_sync'=>$registrySync,'checked_at'=>gmdate(DATE_ATOM)];
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
try{
    $result=content_studio_worker_process(10);
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'Content Studio worker failed: '.$e->getMessage().PHP_EOL);exit(1);}
