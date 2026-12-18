<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__,2).'/app/bootstrap.php';
require_once __DIR__.'/lib.php';
require_once __DIR__.'/google.php';
google_reports_storage_bootstrap();
$lockPath=google_reports_root().'/worker.lock';if(is_link($lockPath))exit(2);
$lock=fopen($lockPath,'c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if(is_resource($lock))fclose($lock);exit(0);}
try{
    $received=['imported'=>[],'ignored'=>[]];
    try{$received=google_reports_sync_deliveries();}catch(Throwable $syncError){error_log('Google Reports delivery sync failed: '.get_class($syncError));}
    $schedule=google_reports_schedule();
    if(!google_reports_next_due($schedule)){fwrite(STDOUT,'Google Reports delivery sync: '.count($received['imported']).' imported; no collection due.'.PHP_EOL);exit(0);}
    $snapshot=google_reports_collect_snapshot('scheduled');
    $package=google_reports_create_analysis_package($snapshot,'scheduled');
    $zone=new DateTimeZone((string)($schedule['timezone']??'Asia/Tehran'));
    $now=new DateTimeImmutable('now',$zone);
    $next=$now->modify('+'.(int)$schedule['interval_days'].' days')->setTime(8,0);
    $schedule['last_run_at']=$now->format(DATE_ATOM);$schedule['next_run_at']=$next->format(DATE_ATOM);unset($schedule['last_error_class'],$schedule['last_failed_at']);$schedule['last_request_id']=$package['request_id'];$schedule['updated_at']=gmdate(DATE_ATOM);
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
