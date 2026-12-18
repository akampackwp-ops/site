<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__,2).'/app/bootstrap.php';
require_once __DIR__.'/lib.php';
require_once __DIR__.'/google.php';
google_reports_storage_bootstrap();
$lockPath=google_reports_root().'/worker.lock';if(is_link($lockPath))exit(2);
$lock=fopen($lockPath,'c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if(is_resource($lock))fclose($lock);exit(0);}
function google_reports_worker_finalize_schedule(array $schedule,string $requestId,string $completedAt):array {
    $zone=new DateTimeZone((string)($schedule['timezone']??'Asia/Tehran'));
    $completed=(new DateTimeImmutable($completedAt))->setTimezone($zone);
    $next=$completed->modify('+'.max(1,(int)($schedule['interval_days']??7)).' days')->setTime(8,0);
    $schedule['last_run_at']=$completed->format(DATE_ATOM);$schedule['next_run_at']=$next->format(DATE_ATOM);$schedule['last_request_id']=$requestId;$schedule['updated_at']=gmdate(DATE_ATOM);
    unset($schedule['last_error_class'],$schedule['last_failed_at']);
    google_reports_json_write(google_reports_schedule_path(),$schedule);return $schedule;
}
try{
    $received=['imported'=>[],'ignored'=>[]];
    try{$received=google_reports_sync_deliveries();}catch(Throwable $syncError){error_log('Google Reports delivery sync failed: '.get_class($syncError));}
    $schedule=google_reports_schedule();
    $zone=new DateTimeZone((string)($schedule['timezone']??'Asia/Tehran'));$now=new DateTimeImmutable('now',$zone);
    if(google_reports_next_due($schedule))foreach(google_reports_requests() as $pending){
        if(($pending['trigger']??'')!=='scheduled'||!is_string($pending['request_id']??null)||($pending['request_id']??'')===($schedule['last_request_id']??''))continue;
        $created=strtotime((string)($pending['created_at']??''));$lastRun=strtotime((string)($schedule['last_run_at']??''))?:0;
        if($created===false||$created<=$lastRun)continue;
        $pendingStatus=(string)($pending['status']??'');
        if($pendingStatus==='sent'){
            $schedule=google_reports_worker_finalize_schedule($schedule,(string)$pending['request_id'],(string)($pending['sent_at']??$pending['created_at']));
            fwrite(STDOUT,'Google Reports recovered completed scheduled package '.$pending['request_id'].PHP_EOL);exit(0);
        }
        if($pendingStatus==='sending'){
            if($created>time()-900){fwrite(STDOUT,'Google Reports scheduled package is still being committed; waiting before retry.'.PHP_EOL);exit(0);}
            $retry=google_reports_retry_analysis_package((string)$pending['request_id']);
            $schedule=google_reports_worker_finalize_schedule($schedule,$retry['request_id'],gmdate(DATE_ATOM));
            fwrite(STDOUT,'Google Reports resumed scheduled package '.$retry['request_id'].PHP_EOL);exit(0);
        }
        if($pendingStatus==='send_failed'){
            $failed=strtotime((string)($pending['failed_at']??''));if($failed===false||$failed>time()-3600){fwrite(STDOUT,'Google Reports scheduled package is waiting for its retry window.'.PHP_EOL);exit(0);}
            $retry=google_reports_retry_analysis_package((string)$pending['request_id']);
            $schedule=google_reports_worker_finalize_schedule($schedule,$retry['request_id'],gmdate(DATE_ATOM));
            fwrite(STDOUT,'Google Reports retried scheduled package '.$retry['request_id'].PHP_EOL);exit(0);
        }
    }
    if(!google_reports_next_due($schedule)){fwrite(STDOUT,'Google Reports delivery sync: '.count($received['imported']).' imported; no collection due.'.PHP_EOL);exit(0);}
    $snapshot=google_reports_collect_snapshot('scheduled');
    $package=google_reports_create_analysis_package($snapshot,'scheduled');
    $schedule=google_reports_worker_finalize_schedule($schedule,$package['request_id'],gmdate(DATE_ATOM));
    google_reports_json_write(google_reports_schedule_path(),$schedule);
    fwrite(STDOUT,'Google Reports package created: '.$package['request_id'].'; analyses imported: '.count($received['imported']).PHP_EOL);
}catch(Throwable $e){
    error_log('Google Reports worker failed: '.get_class($e).' / '.$e->getMessage());
    if(isset($schedule)&&is_array($schedule)&&!empty($schedule['enabled'])){
        try{$zone=new DateTimeZone((string)($schedule['timezone']??'Asia/Tehran'));$retryAt=(new DateTimeImmutable('now',$zone))->modify('+1 hour');$schedule['next_run_at']=$retryAt->format(DATE_ATOM);$schedule['last_error_class']=get_class($e);$schedule['last_failed_at']=gmdate(DATE_ATOM);google_reports_json_write(google_reports_schedule_path(),$schedule);}catch(Throwable $stateError){error_log('Google Reports retry state could not be saved: '.get_class($stateError));}
    }
    fwrite(STDERR,'Google Reports worker failed; automatic retry is delayed.'.PHP_EOL);exit(1);
}
finally{flock($lock,LOCK_UN);fclose($lock);}
