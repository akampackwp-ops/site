<?php
declare(strict_types=1);

$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'google-reports-module-'.bin2hex(random_bytes(8));
if(!mkdir($root,0700))throw new RuntimeException('Cannot create Google Reports test root.');
define('CMS_PRIVATE_PATH',$root);
require_once dirname(__DIR__).'/lib.php';
$checks=0;
$assert=static function(bool $ok,string $label)use(&$checks):void{$checks++;if(!$ok)throw new RuntimeException('Google Reports test failed: '.$label);};
$throws=static function(callable $fn,string $label)use($assert):void{try{$fn();}catch(Throwable){$assert(true,$label);return;}$assert(false,$label);};
$remove=static function(string $path)use(&$remove):void{if(!file_exists($path)&&!is_link($path))return;if(is_dir($path)&&!is_link($path)){foreach(scandir($path)?:[] as $name)if($name!=='.'&&$name!=='..')$remove($path.DIRECTORY_SEPARATOR.$name);@rmdir($path);}else @unlink($path);};
try{
    google_reports_storage_bootstrap();
    $sample=['schema'=>1,'value'=>'گزارش آزمایشی','rows'=>[1,2]];
    $path=google_reports_root().'/snapshots/test.json';
    google_reports_json_write($path,$sample);
    $assert(google_reports_json_read($path)===$sample,'private JSON round trip');
    $secret='google-module-secret-'.bin2hex(random_bytes(8));
    $box=google_reports_encrypt($secret);
    $assert(google_reports_decrypt($box)===$secret,'AES-GCM secret round trip');
    $start=(new DateTimeImmutable('+1 day'))->format('Y-m-d');
    $schedule=google_reports_schedule_save(['enabled'=>'1','interval_days'=>'14','start_date'=>$start,'timezone'=>'Europe/Berlin']);
    $assert($schedule['interval_days']===14,'analysis interval saved');
    $assert($schedule['timezone']==='Europe/Berlin','analysis timezone saved');
    $assert(google_reports_next_due($schedule)===false,'scheduled report waits until start date');
    $throws(static fn()=>google_reports_schedule_save(['enabled'=>'1','interval_days'=>'0','start_date'=>$start,'timezone'=>'UTC']),'zero-day interval rejected');
    $throws(static fn()=>google_reports_schedule_save(['enabled'=>'1','interval_days'=>'7','start_date'=>'2026-99-99','timezone'=>'UTC']),'invalid start date rejected');
    google_reports_config_save(['repository'=>'owner/repository','branch'=>'main','github_token'=>str_repeat('x',32)]);
    $throws(static fn()=>google_reports_github_request('GET','.kaveh/orders/google_reports/../escape.json'),'GitHub path traversal rejected before network request');
    $throws(static fn()=>google_reports_github_request('DELETE','.kaveh/orders/google_reports/example.json'),'unsupported GitHub HTTP method rejected');
    $disabled=google_reports_schedule_save(['enabled'=>'','interval_days'=>'14','start_date'=>$start,'timezone'=>'Europe/Berlin']);
    $assert(google_reports_next_due($disabled)===false,'disabled schedule never becomes due');
    echo 'Google Reports module tests passed ('.$checks." assertions).\n";
}finally{$remove($root);}
