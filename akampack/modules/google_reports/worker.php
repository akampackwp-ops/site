<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !defined('GOOGLE_REPORTS_INTERNAL_RUN')) {
    http_response_code(404);
    exit;
}
if (!defined('CMS_SKIP_MODULE_BOOT')) define('CMS_SKIP_MODULE_BOOT', true);
require_once dirname(__DIR__,2).'/app/bootstrap.php';
require_once __DIR__.'/lib.php';
require_once __DIR__.'/google.php';

if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    fwrite(STDERR, "Kaveh CMS is not installed.\n");
    exit(1);
}
function google_reports_worker_finalize_schedule(string $requestId,string $completedAt):array {
    $zone=new DateTimeZone('Asia/Tehran');
    $completed=(new DateTimeImmutable($completedAt))->setTimezone($zone);
    return google_reports_schedule_update(static function(array $latest)use($requestId,$completed):array{
        $next=$completed->modify('+'.max(1,(int)($latest['interval_days']??7)).' days')->setTime(8,0);
        $latest['last_run_at']=$completed->format(DATE_ATOM);
        $latest['next_run_at']=$next->format(DATE_ATOM);
        $latest['last_request_id']=$requestId;
        $latest['updated_at']=gmdate(DATE_ATOM);
        unset($latest['last_error_class'],$latest['last_failed_at']);
        return $latest;
    });
}

function google_reports_worker_process(bool $manualOnly = false): string {
    google_reports_storage_bootstrap();
    $lockPath=google_reports_root().'/worker.lock';
    $lock=google_reports_open_private_lock($lockPath);
    if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return 'already-running';}
    $schedule=null;
    try {
        $manualJob=google_reports_manual_job_claim();
        if($manualJob!==null){
            try{
                $jobId=(string)$manualJob['job_id'];
                $action=(string)($manualJob['action']??'');
                $payload=is_array($manualJob['payload']??null)?$manualJob['payload']:[];
                if(in_array($action,['collect_ga4_report','collect_gsc_report','collect_report'],true)){
                    $snapshotId=(string)($manualJob['snapshot_id']??'');
                    if($snapshotId!==''){
                        $snapshot=google_reports_json_read(google_reports_root().'/snapshots/'.$snapshotId.'.json',[]);
                        if(($snapshot['module']??'')!=='google_reports'||($snapshot['snapshot_id']??'')!==$snapshotId)throw new RuntimeException('گزارش ذخیره‌شده برای ادامه کار معتبر نیست.');
                    }elseif($action==='collect_ga4_report'){
                        $snapshot=google_reports_collect_source_snapshot('ga4','manual_ga4');
                    }elseif($action==='collect_gsc_report'){
                        $snapshot=google_reports_collect_source_snapshot('gsc','manual_gsc');
                    }else{
                        $snapshot=google_reports_collect_snapshot('manual_report');
                    }
                    $snapshotId=(string)($snapshot['snapshot_id']??'');
                    if($snapshotId==='')throw new RuntimeException('گزارش دریافت شد اما شناسه ذخیره‌شده آن معتبر نیست.');
                    google_reports_manual_job_update($jobId,'saving',85,$snapshotId);
                    google_reports_manual_job_finish($jobId,'completed','saved',$snapshotId);
                    return 'manual collection completed '.$jobId;
                }
                if($action==='collect_and_send'){
                    $snapshotId=(string)($manualJob['snapshot_id']??'');
                    if($snapshotId!==''){
                        $snapshot=google_reports_json_read(google_reports_root().'/snapshots/'.$snapshotId.'.json',[]);
                        if(($snapshot['module']??'')!=='google_reports'||($snapshot['snapshot_id']??'')!==$snapshotId)throw new RuntimeException('گزارش ذخیره‌شده برای ادامه کار معتبر نیست.');
                    }else{
                        $snapshot=google_reports_collect_snapshot('manual');
                        $snapshotId=(string)($snapshot['snapshot_id']??'');
                        if($snapshotId==='')throw new RuntimeException('گزارش دریافت شد اما شناسه ذخیره‌شده آن معتبر نیست.');
                        google_reports_manual_job_update($jobId,'submitting',85,$snapshotId);
                    }
                    $existingRequest=null;
                    foreach(google_reports_requests() as $candidate){
                        if(($candidate['snapshot_id']??'')===$snapshotId){$existingRequest=$candidate;break;}
                    }
                    if(is_array($existingRequest)){
                        $requestId=(string)($existingRequest['request_id']??'');
                        $existingStatus=(string)($existingRequest['status']??'');
                        if(in_array($existingStatus,['send_failed','sending'],true)){
                            $retry=google_reports_retry_analysis_package($requestId);
                            $requestId=(string)($retry['request_id']??$requestId);
                        }elseif($existingStatus!=='sent'){
                            throw new RuntimeException('وضعیت درخواست قبلی نامعتبر است؛ برای جلوگیری از ثبت یا اعلام موفقیت اشتباه، کار متوقف شد.');
                        }
                        if($requestId==='')throw new RuntimeException('شناسه درخواست قبلی معتبر نیست.');
                        google_reports_manual_job_finish($jobId,'completed','submitted',$snapshotId,$requestId);
                        return 'manual job recovered '.$jobId;
                    }
                    $package=google_reports_create_analysis_package($snapshot,'manual');
                    google_reports_manual_job_finish($jobId,'completed','submitted',$snapshotId,(string)($package['request_id']??''));
                    return 'manual job completed '.$jobId;
                }
                if($action==='send_analysis_order'){
                    $snapshotId=(string)($payload['snapshot_id']??'');
                    $snapshot=google_reports_json_read(google_reports_root().'/snapshots/'.$snapshotId.'.json',[]);
                    if(($snapshot['module']??'')!=='google_reports'||($snapshot['snapshot_id']??'')!==$snapshotId)throw new RuntimeException('گزارش انتخاب‌شده برای ثبت سفارش دیگر معتبر نیست.');
                    google_reports_manual_job_update($jobId,'submitting',85,$snapshotId);
                    $existingRequest=null;
                    foreach(google_reports_requests() as $candidate){if(($candidate['snapshot_id']??'')===$snapshotId){$existingRequest=$candidate;break;}}
                    if(is_array($existingRequest)){
                        $requestId=(string)($existingRequest['request_id']??'');
                        $existingStatus=(string)($existingRequest['status']??'');
                        if(in_array($existingStatus,['send_failed','sending'],true)){
                            $retry=google_reports_retry_analysis_package($requestId);
                            $requestId=(string)($retry['request_id']??$requestId);
                        }elseif($existingStatus!=='sent'){
                            throw new RuntimeException('وضعیت درخواست قبلی نامعتبر است؛ برای جلوگیری از ثبت یا اعلام موفقیت اشتباه، کار متوقف شد.');
                        }
                        if($requestId==='')throw new RuntimeException('شناسه درخواست قبلی معتبر نیست.');
                        google_reports_manual_job_finish($jobId,'completed','submitted',$snapshotId,$requestId);
                        return 'manual analysis order recovered '.$jobId;
                    }
                    $package=google_reports_create_analysis_package($snapshot,'manual');
                    google_reports_manual_job_finish($jobId,'completed','submitted',$snapshotId,(string)($package['request_id']??''));
                    return 'manual analysis order submitted '.$jobId;
                }
                if($action==='sync_analysis_status'){
                    google_reports_manual_job_update($jobId,'synchronizing',90);
                    $sync=google_reports_sync_deliveries();
                    $imported=count(is_array($sync['imported']??null)?$sync['imported']:[]);
                    google_reports_manual_job_finish($jobId,'completed','synchronized');
                    return 'manual order synchronization completed '.$jobId.' imported '.$imported;
                }
                if($action==='retry_request'){
                    $requestId=(string)($payload['request_id']??'');
                    $existingRequest=null;
                    foreach(google_reports_requests() as $candidate){if(($candidate['request_id']??'')===$requestId){$existingRequest=$candidate;break;}}
                    if(!is_array($existingRequest))throw new RuntimeException('درخواست تحلیل برای ارسال مجدد پیدا نشد.');
                    $snapshotId=(string)($existingRequest['snapshot_id']??'');
                    if(preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D',$snapshotId)!==1)throw new RuntimeException('شناسه گزارش وابسته به درخواست برای ارسال مجدد معتبر نیست.');
                    google_reports_manual_job_update($jobId,'submitting',85,$snapshotId);
                    $existingStatus=(string)($existingRequest['status']??'');
                    if(!in_array($existingStatus,['send_failed','sending'],true)){
                        throw new RuntimeException('ارسال مجدد فقط برای درخواست ناموفق یا ارسال نیمه‌تمام مجاز است؛ وضعیت فعلی سفارش را بررسی کنید.');
                    }
                    $retry=google_reports_retry_analysis_package($requestId);
                    $requestId=(string)($retry['request_id']??$requestId);
                    if($requestId==='')throw new RuntimeException('شناسه درخواست قبلی معتبر نیست.');
                    google_reports_manual_job_finish($jobId,'completed','submitted',$snapshotId,$requestId);
                    return 'manual retry completed '.$jobId;
                }
                throw new RuntimeException('نوع کار صف گزارش شناخته‌شده نیست.');
            }catch(Throwable $jobError){
                $jobId=(string)$manualJob['job_id'];$recoverableSending=false;
                try{
                    $storedJob=google_reports_json_read(google_reports_manual_job_path($jobId),[]);
                    $storedSnapshotId=(string)($storedJob['snapshot_id']??'');
                    if($storedSnapshotId!==''){
                        foreach(google_reports_requests() as $candidate){
                            if(($candidate['snapshot_id']??'')===$storedSnapshotId&&($candidate['status']??'')==='sending'){
                                google_reports_manual_job_update($jobId,'submitting',85,$storedSnapshotId);
                                $recoverableSending=true;
                                break;
                            }
                        }
                    }
                }catch(Throwable $recoveryStateError){
                    error_log('Google Reports manual job recovery check failed ['.$jobId.']: '.get_class($recoveryStateError));
                }
                if(!$recoverableSending){
                    try{google_reports_manual_job_finish($jobId,'failed','failed',null,null,get_class($jobError));}
                    catch(Throwable $stateError){error_log('Google Reports manual job failure state could not be saved ['.$jobId.']: '.get_class($stateError));}
                }
                error_log('Google Reports manual job failed ['.$jobId.']: '.get_class($jobError).' / '.$jobError->getMessage());
                return $recoverableSending?'manual job awaiting safe recovery '.$jobId:'manual job failed '.$jobId;
            }
        }
        if($manualOnly)return 'no-manual-job';
        $schedule=google_reports_schedule();
        // Delivery and status imports belong exclusively to the central order worker.
        // This worker only collects and submits scheduled Google reports.
        if(google_reports_next_due($schedule)) {
            $githubStatus = cms_github_connection_status();
            if ((int) ($githubStatus['api_retry_after'] ?? 0) > time()) {
                return 'waiting for GitHub retry cooldown';
            }
            foreach(google_reports_requests() as $pending) {
                if(($pending['trigger']??'')!=='scheduled'
                    ||!is_string($pending['request_id']??null)
                    ||($pending['request_id']??'')===($schedule['last_request_id']??''))continue;
                $created=strtotime((string)($pending['created_at']??''));
                $lastRun=strtotime((string)($schedule['last_run_at']??''))?:0;
                if($created===false||$created<=$lastRun)continue;
                $pendingStatus=(string)($pending['status']??'');
                if($pendingStatus==='sent') {
                    google_reports_worker_finalize_schedule((string)$pending['request_id'],(string)($pending['sent_at']??$pending['created_at']));
                    return 'recovered '.$pending['request_id'];
                }
                if($pendingStatus==='sending') {
                    $sendingSince=strtotime((string)($pending['retry_started_at']??$pending['created_at']??''));
                    if($sendingSince===false||$sendingSince>time()-900)return 'waiting for in-progress package';
                    $currentSchedule=google_reports_schedule();
                    if(!google_reports_next_due($currentSchedule))return 'not due';
                    $retry=google_reports_retry_analysis_package((string)$pending['request_id']);
                    google_reports_worker_finalize_schedule($retry['request_id'],gmdate(DATE_ATOM));
                    return 'resumed '.$retry['request_id'];
                }
                if($pendingStatus==='send_failed') {
                    $failed=strtotime((string)($pending['failed_at']??''));
                    if($failed===false||$failed>time()-3600)return 'waiting for retry window';
                    $currentSchedule=google_reports_schedule();
                    if(!google_reports_next_due($currentSchedule))return 'not due';
                    $retry=google_reports_retry_analysis_package((string)$pending['request_id']);
                    google_reports_worker_finalize_schedule($retry['request_id'],gmdate(DATE_ATOM));
                    return 'retried '.$retry['request_id'];
                }
            }
        }
        // Re-read after pending-package recovery: an administrator may have
        // changed or disabled the schedule while this worker was inspecting requests.
        $schedule=google_reports_schedule();
        if(!google_reports_next_due($schedule))return 'not due';
        $snapshot=google_reports_collect_snapshot('scheduled');
        // Collection can take several minutes; honor schedule changes made while
        // Google APIs were being queried before submitting a paid/remote analysis order.
        $schedule=google_reports_schedule();
        if(!google_reports_next_due($schedule))return 'schedule changed during collection';
        $package=google_reports_create_analysis_package($snapshot,'scheduled');
        google_reports_worker_finalize_schedule($package['request_id'],gmdate(DATE_ATOM));
        return 'created '.$package['request_id'];
    } catch(Throwable $error) {
        error_log('Google Reports worker failed: '.get_class($error).' / '.$error->getMessage());
        if(is_array($schedule)&&!empty($schedule['enabled'])) {
            try {
                google_reports_schedule_update(static function(array $latest)use($error):array{
                    if(empty($latest['enabled']))return $latest;
                    $zone=new DateTimeZone('Asia/Tehran');
                    $retryAt=(new DateTimeImmutable('now',$zone))->modify('+1 hour');
                    $latest['next_run_at']=$retryAt->format(DATE_ATOM);
                    $latest['last_error_class']=get_class($error);
                    $latest['last_failed_at']=gmdate(DATE_ATOM);
                    $latest['updated_at']=gmdate(DATE_ATOM);
                    return $latest;
                });
            } catch(Throwable $stateError) {
                error_log('Google Reports retry state could not be saved: '.get_class($stateError));
            }
        }
        return 'failed';
    } finally {
        flock($lock,LOCK_UN);
        fclose($lock);
    }
}

if(PHP_SAPI==='cli'){
try {
    google_reports_storage_bootstrap();
    $result=google_reports_worker_process();
    fwrite(STDOUT,'Google Reports site worker: '.$result.PHP_EOL);
} catch(Throwable $error) {
    error_log('Google Reports site worker bootstrap failed: '.get_class($error).' / '.$error->getMessage());
    fwrite(STDERR,'Google Reports site worker failed to initialize.'.PHP_EOL);
    exit(1);
}
}
