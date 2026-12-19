<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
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
$configFile=dirname(__DIR__,2).'/config.php';
$config=require $configFile;
$pdo=cms_db($config);
$userQuery=$pdo->query("SELECT id FROM users WHERE status='active' ORDER BY id");
$userIds=array_map('intval',$userQuery->fetchAll(PDO::FETCH_COLUMN));

function google_reports_worker_finalize_schedule(array $schedule,string $requestId,string $completedAt):array {
    $zone=new DateTimeZone('Asia/Tehran');
    $completed=(new DateTimeImmutable($completedAt))->setTimezone($zone);
    $next=$completed->modify('+'.max(1,(int)($schedule['interval_days']??7)).' days')->setTime(8,0);
    $schedule['last_run_at']=$completed->format(DATE_ATOM);
    $schedule['next_run_at']=$next->format(DATE_ATOM);
    $schedule['last_request_id']=$requestId;
    $schedule['updated_at']=gmdate(DATE_ATOM);
    unset($schedule['last_error_class'],$schedule['last_failed_at']);
    google_reports_json_write(google_reports_schedule_path(),$schedule);
    return $schedule;
}

function google_reports_worker_process_user(int $userId): string {
    google_reports_set_owner($userId);
    google_reports_storage_bootstrap();
    $lockPath=google_reports_root().'/worker.lock';
    if(is_link($lockPath))throw new RuntimeException('Worker lock path is not valid.');
    $lock=@fopen($lockPath,'c');
    if(!$lock)throw new RuntimeException('Worker lock could not be opened.');
    if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return 'already-running';}
    $schedule=null;
    try {
        $schedule=google_reports_schedule();
        $received=['imported'=>[],'ignored'=>[]];
        $userConfig=google_reports_config();
        if(!empty($userConfig['repository'])) {
            try {$received=google_reports_sync_deliveries();}
            catch(Throwable $syncError) {
                error_log('Google Reports delivery sync failed for user '.$userId.': '.get_class($syncError));
            }
        }
        if(google_reports_next_due($schedule)) {
            foreach(google_reports_requests() as $pending) {
                if(($pending['trigger']??'')!=='scheduled'
                    ||!is_string($pending['request_id']??null)
                    ||($pending['request_id']??'')===($schedule['last_request_id']??''))continue;
                $created=strtotime((string)($pending['created_at']??''));
                $lastRun=strtotime((string)($schedule['last_run_at']??''))?:0;
                if($created===false||$created<=$lastRun)continue;
                $pendingStatus=(string)($pending['status']??'');
                if($pendingStatus==='sent') {
                    google_reports_worker_finalize_schedule($schedule,(string)$pending['request_id'],(string)($pending['sent_at']??$pending['created_at']));
                    return 'recovered '.$pending['request_id'];
                }
                if($pendingStatus==='sending') {
                    if($created>time()-900)return 'waiting for in-progress package';
                    $retry=google_reports_retry_analysis_package((string)$pending['request_id']);
                    google_reports_worker_finalize_schedule($schedule,$retry['request_id'],gmdate(DATE_ATOM));
                    return 'resumed '.$retry['request_id'];
                }
                if($pendingStatus==='send_failed') {
                    $failed=strtotime((string)($pending['failed_at']??''));
                    if($failed===false||$failed>time()-3600)return 'waiting for retry window';
                    $retry=google_reports_retry_analysis_package((string)$pending['request_id']);
                    google_reports_worker_finalize_schedule($schedule,$retry['request_id'],gmdate(DATE_ATOM));
                    return 'retried '.$retry['request_id'];
                }
            }
        }
        if(!google_reports_next_due($schedule))return 'not due; imported '.count($received['imported']).' delivery(s)';
        $snapshot=google_reports_collect_snapshot('scheduled');
        $package=google_reports_create_analysis_package($snapshot,'scheduled');
        google_reports_worker_finalize_schedule($schedule,$package['request_id'],gmdate(DATE_ATOM));
        return 'created '.$package['request_id'];
    } catch(Throwable $error) {
        error_log('Google Reports worker failed for user '.$userId.': '.get_class($error).' / '.$error->getMessage());
        if(is_array($schedule)&&!empty($schedule['enabled'])) {
            try {
                $zone=new DateTimeZone('Asia/Tehran');
                $retryAt=(new DateTimeImmutable('now',$zone))->modify('+1 hour');
                $schedule['next_run_at']=$retryAt->format(DATE_ATOM);
                $schedule['last_error_class']=get_class($error);
                $schedule['last_failed_at']=gmdate(DATE_ATOM);
                google_reports_json_write(google_reports_schedule_path(),$schedule);
            } catch(Throwable $stateError) {
                error_log('Google Reports retry state could not be saved for user '.$userId.': '.get_class($stateError));
            }
        }
        return 'failed';
    } finally {
        flock($lock,LOCK_UN);
        fclose($lock);
    }
}

$processed=0;
$usersRoot=google_reports_base_root().DIRECTORY_SEPARATOR.'users';
foreach($userIds as $userId) {
    if($userId<1)continue;
    $userDirectory=$usersRoot.DIRECTORY_SEPARATOR.$userId;
    if(is_link($userDirectory)||!is_dir($userDirectory))continue;
    try {
        $result=google_reports_worker_process_user($userId);
        if($result!=='not due; imported 0 delivery(s)') {
            fwrite(STDOUT,'Google Reports user '.$userId.': '.$result.PHP_EOL);
        }
        $processed++;
    } catch(Throwable $error) {
        error_log('Google Reports worker bootstrap failed for user '.$userId.': '.get_class($error));
        fwrite(STDERR,'Google Reports user '.$userId.': failed to initialize.'.PHP_EOL);
    }
}
fwrite(STDOUT,'Google Reports worker completed for '.$processed.' active user(s).'.PHP_EOL);
