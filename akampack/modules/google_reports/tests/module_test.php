<?php
declare(strict_types=1);

$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'google-reports-module-'.bin2hex(random_bytes(8));
if(!mkdir($root,0700))throw new RuntimeException('Cannot create Google Reports test root.');
define('CMS_PRIVATE_PATH',$root);
define('CMS_SITE_ID','7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10');
define('CMS_BASE_PATH','');
require_once dirname(__DIR__).'/lib.php';
require_once dirname(__DIR__).'/google.php';
require_once dirname(__DIR__,3).'/app/github.php';
require_once dirname(__DIR__,3).'/app/seo.php';
$checks=0;
$assert=static function(bool $ok,string $label)use(&$checks):void{$checks++;if(!$ok)throw new RuntimeException('Google Reports test failed: '.$label);};
$throws=static function(callable $fn,string $label)use($assert):void{try{$fn();}catch(Throwable){$assert(true,$label);return;}$assert(false,$label);};
$bootstrapSource=file_get_contents(dirname(__DIR__,3).'/app/bootstrap.php');
$assert(is_string($bootstrapSource)
    && str_contains($bootstrapSource, "PHP_SAPI !== 'cli'")
    && str_contains($bootstrapSource, "register_shutdown_function(static function () use (\$googleReportsWorker)")
    && str_contains($bootstrapSource, "google_reports_worker_process(false)")
    && str_contains($bootstrapSource, "fastcgi_finish_request")
    && str_contains($bootstrapSource, "GOOGLE_REPORTS_INTERNAL_RUN"),
    'Google Reports internal worker is registered on ordinary web requests and runs after the response without an external scheduler');
$remove=static function(string $path)use(&$remove):void{if(!file_exists($path)&&!is_link($path))return;if(is_dir($path)&&!is_link($path)){foreach(scandir($path)?:[] as $name)if($name!=='.'&&$name!=='..')$remove($path.DIRECTORY_SEPARATOR.$name);@rmdir($path);}else @unlink($path);};

try {
    $assert(google_reports_display_number(2.1)==='۲'&&google_reports_display_number(2.5)==='۳','all displayed numeric metrics round to whole Persian integers using half-up rounding');
    $gscCollectorSource=(string)file_get_contents(dirname(__DIR__).'/google.php');
    $assert(str_contains($gscCollectorSource,"'queries'=>['startDate'=>\$start,'endDate'=>\$end,'dimensions'=>['query'],'rowLimit'=>1000]")
        &&str_contains($gscCollectorSource,"'page_queries'=>['startDate'=>\$start,'endDate'=>\$end,'dimensions'=>['page','query'],'rowLimit'=>1000]")
        &&str_contains($gscCollectorSource,"'queries'=>1000")
        &&str_contains($gscCollectorSource,"'page_queries'=>1000"),
        'Search Console collection stores up to 1000 query rows and 1000 page-query rows for complete downstream SEO processing');

    $assert(google_reports_display_lookup('  Organic   Search ',['Organic Search'=>'جستجوی طبیعی'])==='جستجوی طبیعی','display dictionary lookup normalizes surrounding and repeated whitespace');
    $assert(google_reports_display_lookup('GOOGLE / ORGANIC',['google / organic'=>'گوگل'])==='گوگل','display dictionary lookup ignores ASCII letter casing');
    $assert(google_reports_display_lookup('عبارت فارسی',['google'=>'گوگل'])==='عبارت فارسی','display dictionary lookup preserves already Persian values');
    $assert(google_reports_display_lookup('Unknown City',['Berlin'=>'برلین'])==='Unknown City','display dictionary lookup preserves unknown source values instead of guessing');
    $assert(google_reports_display_lookup('',['Berlin'=>'برلین'])==='نامشخص','display dictionary lookup handles empty values safely');
    $assert(google_reports_display_lookup(null,['Berlin'=>'برلین'])==='نامشخص','display dictionary lookup handles non-scalar values safely');
    $assert(google_reports_display_lookup('12345',['123'=>'عدد'])==='12345','numeric source values remain unchanged by text localization');
    $assert(google_reports_display_source_label(' E-ESTEKHDAM.COM   /   REFERRAL ')==='سایت ای‌استخدام','source labels normalize case and spacing and never expose the referral suffix');
    $adminSource=file_get_contents(dirname(__DIR__).'/admin.php');
    $assert(is_string($adminSource)
        &&str_contains($adminSource,"google_reports_display_city_name(\$text)")
        &&str_contains($adminSource,"google_reports_display_source_label(\$text,\$manualTranslations)")
        &&str_contains($adminSource,"google_reports_display_search_query(\$key)"),
        'GA4 cities and sources plus Search Console queries all use the shared Persian display formatters');

    $assert(google_reports_display_city_name('Beijing')==='پکن','city dictionary translates Beijing to its established Persian name');
    $assert(google_reports_display_city_name('Frankfurt am Main')==='فرانکفورت آم ماین','city dictionary distinguishes Frankfurt am Main');
    $assert(google_reports_display_city_name('Kashgar Prefecture')==='ناحیه کاشغر','city dictionary translates a geographic administrative region');
    $assert(google_reports_display_city_name('Babol')==='بابل','city dictionary translates a Persian city name received in Latin characters');
    $assert(google_reports_display_city_name('  Weihai ')==='ویهای','city dictionary tolerates whitespace around source values');
    $assert(google_reports_display_city_name('Unknown Place')==='Unknown Place','unknown city names remain unchanged rather than receiving guessed translations');
    foreach([
        'Puteaux'=>'پوتو','Fleury-Merogis'=>'فلوری-مروژی','Santa Cruz De La Sierra'=>'سانتا کروس د لا سیرا',
        'Secaucus'=>'سیکاکوس','Waukesha'=>'واکیشا','Formosa'=>'فورموسا','Frisco'=>'فریسکو',
        'Harbin'=>'هاربین','Joutsa'=>'یوتسا','Reston'=>'رستون','Samara'=>'سامارا',
        'Suzhou'=>'سوژو','Tallahassee'=>'تالاهسی','Teresina'=>'ترزینا','Taganrog'=>'تاگانروگ'
    ] as $city=>$label){
        $assert(google_reports_display_city_name($city)===$label,'city dictionary covers '.$city);
    }

    $assert(google_reports_display_search_query('stretch film supplier near me')==='تأمین‌کننده فیلم استرچ در نزدیکی من','known English search query is displayed in natural Persian');
    $assert(google_reports_display_search_query('STRETCH FILM SUPPLIER NEAR ME')==='تأمین‌کننده فیلم استرچ در نزدیکی من','search query translation is case-insensitive');
    $assert(google_reports_display_search_query('عبارت جست‌وجوی فارسی')==='عبارت جست‌وجوی فارسی','Persian search queries remain unchanged');
    $assert(google_reports_display_search_query('LLDPE')==='LLDPE','technical polymer abbreviations remain Latin');
    $assert(google_reports_display_search_query('LLDPE stretch film')==='فیلم استرچ LLDPE','technical polymer abbreviations stay Latin inside translated search phrases');
    $assert(google_reports_display_search_query('stretch film price')==='قیمت فیلم استرچ','common product search phrases receive natural Persian labels');
    $assert(google_reports_display_source_label('yahoo / organic')==='یاهو','known organic search engines receive Persian source labels');

    $assert(google_reports_display_search_query('unmapped search phrase')==='unmapped search phrase','unmapped search queries are not translated by guesswork');
    $assert(google_reports_display_lookup('  WINDOWS ',google_reports_device_label_map())==='ویندوز','device and operating-system labels normalize casing and whitespace');
    $assert(google_reports_display_lookup('Chrome',google_reports_device_label_map())==='کروم','browser labels use the shared Persian device dictionary');
    $assert(google_reports_display_lookup('organic search',google_reports_channel_label_map())==='جستجوی طبیعی','channel labels normalize casing');


    $assert(google_reports_display_source_label('e-estekhdam.com / referral')==='سایت ای‌استخدام','referral source label removes the technical medium and identifies e-estekhdam in Persian');
    $assert(google_reports_display_source_label('yandex.ru / referral')==='یاندکس','Yandex referral source is displayed with its Persian brand name');
    $assert(google_reports_display_source_label('l.wl.co / referral')==='لینک کوتاه خارجی','short external redirect source receives a concise Persian label');
    $assert(google_reports_display_source_label('(direct) / (none)')==='ورود مستقیم','direct traffic receives a concise Persian label');
    $assert(google_reports_display_source_label('google / organic')==='گوگل','Google organic traffic is displayed as Google');
    $assert(google_reports_display_source_label('unknown-example.org / referral')==='سایت unknown-example.org','unknown referral sources hide the referral suffix but preserve the identifiable domain');
    $assert(google_reports_display_source_label('facebook / social')==='فیسبوک','social source labels display a short Persian brand without the technical medium');
    $assert(google_reports_display_source_label('unknown-example.org / social')==='unknown-example.org','unknown source labels never expose slash-separated technical media');



    $assert(google_reports_display_number(35.38)==='۳۵'&&google_reports_display_number(35.5)==='۳۶','percentage display removes decimals and rounds exact halves upward');
    $assert(google_reports_round_display_decimals('رتبه 2.1 و درصد ۳۵٫۵۰٪')==='رتبه ۲ و درصد ۳۶٪','AI narrative decimal values are normalized in both Latin and Persian digit forms');
    $assert(google_reports_round_display_decimals('نسخه v2.1 و مسیر /2.1')==='نسخه v2.1 و مسیر /2.1','display normalization preserves version identifiers and slash-delimited paths');
    $throws(static fn()=>cms_github_git_blob_read(str_repeat('a',40),'sites/9b6c4f03-5e8d-4a0c-9f34-8d7e6c5b4a32/order-chatgpt/google_reports/orders/example.json'),'GitHub blob reads reject a cross-site source path before network access');
    $githubSource=file_get_contents(dirname(__DIR__,3).'/app/github.php');
    if(is_string($githubSource))$githubSource=str_replace("\r\n","\n",$githubSource);
    $blobStart=strpos($githubSource,'function cms_github_git_blob_read(');
    $blobSource=is_int($blobStart)?substr($githubSource,$blobStart,strpos($githubSource,'function cms_github_workspace_request', $blobStart)-$blobStart):'';
    $assert(str_contains($blobSource,'string $sourcePath')&&str_contains($blobSource,'CMS_SITE_ID')&&str_contains($blobSource,'خواندن blob فقط برای فایل متعلق به سایت جاری مجاز است.'),'GitHub blob access requires a path owned by the current site');
    $assert(str_contains($githubSource,'seo/reports/current') && str_contains($githubSource,"\$ownedSeoReportPath = 'sites/' . CMS_SITE_ID . '/seo/reports/current.json';"),'GitHub accepts only the current site core SEO report path in addition to module order paths');
    $throws(static fn()=>cms_github_api_request('akampackwp-ops/site','main','GET','sites/9b6c4f03-5e8d-4a0c-9f34-8d7e6c5b4a32/order-chatgpt/google_reports/orders/example.json'),'central GitHub transport rejects a valid UUID belonging to another site before network access');
    $throws(static fn()=>cms_github_api_request('akampackwp-ops/site','main','GET','.kaveh/orders/google_reports/example.json'),'central GitHub transport rejects repository-global legacy order paths');
    $throws(static fn()=>cms_github_api_request('akampackwp-ops/site','main','GET','.kaveh/deliveries/google_reports/example.json'),'central GitHub transport rejects repository-global legacy delivery paths');
    $queuedJob=google_reports_manual_job_create('collect_report',101);
    $queuedStatus=google_reports_manual_job_status((string)$queuedJob['job_id'],101);
    $assert(($queuedJob['status']??'')==='pending'&&is_array($queuedStatus)&&($queuedStatus['status']??'')==='pending','manual report jobs are stored privately and readable by their owner');
    $assert(google_reports_manual_job_status((string)$queuedJob['job_id'],102)===null,'manual report job status is isolated to its creating user');
    $waitingWorkerJob=google_reports_manual_job_create('collect_gsc_report',107);
    $waitingWorkerJob['created_at']=gmdate(DATE_ATOM,time()-720);
    $waitingWorkerJob['updated_at']=$waitingWorkerJob['created_at'];
    google_reports_json_write(google_reports_manual_job_path((string)$waitingWorkerJob['job_id']),$waitingWorkerJob);
    $waitingWorkerStatus=google_reports_manual_job_status((string)$waitingWorkerJob['job_id'],107);
    $assert(is_array($waitingWorkerStatus)&&($waitingWorkerStatus['worker_check_required']??false)===true
        &&str_contains((string)($waitingWorkerStatus['message']??''),'پردازشگر داخلی')
        &&($waitingWorkerStatus['queued_seconds']??0)>=600,
        'manual jobs left queued for ten minutes explain that the internal CMS processor has not started');
    $waitingWorkerJob['status']='failed';
    google_reports_json_write(google_reports_manual_job_path((string)$waitingWorkerJob['job_id']),$waitingWorkerJob);

    $duplicateSubmission=google_reports_manual_job_create('collect_report',101);
    $assert(($duplicateSubmission['job_id']??'')===($queuedJob['job_id']??'')&&($duplicateSubmission['status']??'')==='pending','repeated manual submissions reuse the existing pending job instead of creating duplicates');
    $staleDuplicateJob=google_reports_manual_job_create('collect_gsc_report',105);
    $staleDuplicateJob['status']='processing';
    $staleDuplicateJob['attempts']=2;
    $staleDuplicateJob['updated_at']=gmdate(DATE_ATOM,time()-7200);
    google_reports_json_write(google_reports_manual_job_path((string)$staleDuplicateJob['job_id']),$staleDuplicateJob);
    $staleDuplicateReuse=google_reports_manual_job_create('collect_gsc_report',105);
    $assert(($staleDuplicateReuse['job_id']??'')===($staleDuplicateJob['job_id']??'')&&($staleDuplicateReuse['status']??'')==='processing','repeated submissions reuse a stale processing job for worker recovery');
    $differentJob=google_reports_manual_job_create('collect_ga4_report',101);
    $assert(($differentJob['status']??'')==='pending','different manual actions can be queued while another job is pending');
    $claimedJob=google_reports_manual_job_claim();
    $claimedJobId=(string)($claimedJob['job_id']??'');
    $assert(is_array($claimedJob)&&in_array($claimedJobId,[(string)$queuedJob['job_id'],(string)$differentJob['job_id']],true)&&($claimedJob['status']??'')==='processing','manual queue atomically claims one pending job');
    $testSnapshotId='snap-20261222-171900-abcdef';
    google_reports_manual_job_update($claimedJobId,'saving',85,$testSnapshotId);
    google_reports_manual_job_finish($claimedJobId,'completed','saved',$testSnapshotId);
    $finishedStatus=google_reports_manual_job_status($claimedJobId,101);
    $assert(is_array($finishedStatus)&&($finishedStatus['status']??'')==='completed'&&($finishedStatus['stage']??'')==='saved'&&($finishedStatus['progress']??0)===100,'manual report job progress and completion are persisted');
    $throws(static fn()=>google_reports_manual_job_create('send_analysis_order',101,['snapshot_id'=>'../invalid']),'manual job payload rejects invalid snapshot identifiers');
    $throws(static fn()=>google_reports_manual_job_create('retry_request',101,['request_id'=>'../invalid']),'manual job payload rejects invalid request identifiers');
    $syncJob=google_reports_manual_job_create('sync_analysis_status',106);
    $syncJob['status']='processing';
    google_reports_json_write(google_reports_manual_job_path((string)$syncJob['job_id']),$syncJob);
    google_reports_manual_job_update((string)$syncJob['job_id'],'synchronizing',90);
    google_reports_manual_job_finish((string)$syncJob['job_id'],'completed','synchronized');
    $syncJobStatus=google_reports_manual_job_status((string)$syncJob['job_id'],106);
    $assert(is_array($syncJobStatus)&&($syncJobStatus['status']??'')==='completed'&&($syncJobStatus['stage']??'')==='synchronized'&&($syncJobStatus['message']??'')==='وضعیت سفارش‌ها و تحویل‌ها همگام‌سازی شد','queued status synchronization supports its own progress and completed state');


    google_reports_storage_bootstrap();
    $translationMap=google_reports_translations_save(json_encode([
        ['source'=>'Frankfurt am Main','target'=>'فرانکفورت آم ماین'],
        ['source'=>'custom referral source','target'=>'منبع ارجاع اختصاصی'],
        ['source'=>'LLDPE stretch film','target'=>'فیلم استرچ'],
        ['source'=>'','target'=>'']
    ],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    $assert(($translationMap['Frankfurt am Main']??'')==='فرانکفورت آم ماین'
        &&(google_reports_translation_map()['custom referral source']??'')==='منبع ارجاع اختصاصی',
        'manual translation pairs persist in the private per-installation dictionary');
    $assert(google_reports_display_manual_translation('FRANKFURT AM MAIN',$translationMap)==='فرانکفورت آم ماین',
        'manual translations match case-insensitively');
    $assert(google_reports_display_manual_translation('custom referral source',$translationMap)==='منبع ارجاع اختصاصی',
        'manual translations can override labels for future unknown report terms');
    $assert(google_reports_display_manual_translation('LLDPE stretch film',$translationMap)==='فیلم استرچ LLDPE',
        'manual phrase translations preserve required Latin polymer abbreviations');

    $assert(google_reports_display_manual_translation('12345',$translationMap)===null
        &&google_reports_display_manual_translation('LLDPE',$translationMap)===null,
        'manual translations never rewrite numeric metrics or protected polymer abbreviations');
    $throws(static fn()=>google_reports_translations_save(json_encode([
        ['source'=>'duplicate','target'=>'اول'],['source'=>' DUPLICATE ','target'=>'دوم']
    ],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),'manual translation dictionary rejects duplicate source terms');
    $throws(static fn()=>google_reports_translations_save(json_encode([
        ['source'=>'incomplete','target'=>'']
    ],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),'manual translation dictionary rejects incomplete rows');
    $assert(str_contains($adminSource,'$renderGscTable=static function(array $rows,string $title,bool $isPages=false)use($formatReportNumber,$manualTranslations,$gscPageTitleMap,$pagePathKey):string{'),
        'Search Console table renderer captures the manual translation dictionary in its closure scope');
    $googleReportsAdmin=(string)file_get_contents(dirname(__DIR__).'/admin.php');
    $settingsPanelStart=strpos($googleReportsAdmin,'id="gr-settings-panel"');
    $archivePanelStart=strpos($googleReportsAdmin,'id="gr-archive-panel"');
    $translationEditorPosition=strpos($googleReportsAdmin,'id="gr-translation-editor"');
    $assert($settingsPanelStart!==false&&$archivePanelStart!==false&&$translationEditorPosition!==false
        &&$translationEditorPosition>$settingsPanelStart&&$translationEditorPosition<$archivePanelStart
        &&str_contains((string)file_get_contents(dirname(__DIR__).'/script.js'),'translationRows.addEventListener(\'keydown\''),
        'Google Reports two-column Enter-to-add translation editor is inside settings below the schedule section');

    $archiveIds=[];
    for($i=1;$i<=6;$i++){
        $snapshotId='snap-20261222-17000'.($i===6?'6':(string)$i).'-'.str_pad(dechex($i),6,'0',STR_PAD_LEFT);
        $snapshot=['schema_version'=>1,'module'=>'google_reports','snapshot_id'=>$snapshotId,'created_at'=>gmdate(DATE_ATOM,time()-(7-$i)),'trigger'=>'test','site'=>[],'period'=>[],'data'=>[]];
        google_reports_json_write(google_reports_root().'/snapshots/'.$snapshotId.'.json',$snapshot);
        touch(google_reports_root().'/snapshots/'.$snapshotId.'.json',time()-(7-$i));
        $archiveIds[]=$snapshotId;
    }
    $queuedSnapshotJob=google_reports_manual_job_create('send_analysis_order',101,['snapshot_id'=>$archiveIds[0]]);
    $recoverableJob=google_reports_manual_job_create('collect_and_send',102);
    $recoverableJob['status']='processing';
    $recoverableJob['snapshot_id']=$archiveIds[1];
    google_reports_json_write(google_reports_manual_job_path((string)$recoverableJob['job_id']),$recoverableJob);
    $visibleArchive=google_reports_snapshot_archive(5);
    $visibleArchiveIds=array_map(static fn(array $item):string=>(string)($item['snapshot_id']??''),$visibleArchive);
    $assert(is_file(google_reports_root().'/snapshots/'.$archiveIds[0].'.json')&&is_file(google_reports_root().'/snapshots/'.$archiveIds[1].'.json')&&count($visibleArchive)===5
        &&$visibleArchiveIds===array_reverse(array_slice($archiveIds,1)),
        'archive always exposes exactly the newest five snapshots while preserving older in-flight dependencies privately');
    $assert(!in_array($archiveIds[0],$visibleArchiveIds,true)&&($visibleArchiveIds[0]??'')===$archiveIds[5],
        'an older queued dependency never displaces the newest report or appears in the visible archive');

    $oldHistoryPath=google_reports_root().'/history/old-report.json';
    $currentHistoryPath=google_reports_root().'/history/current-report.json';
    google_reports_json_write($oldHistoryPath,['schema_version'=>1,'snapshot_id'=>$archiveIds[0],'internal_order_id'=>'gr-20261222-170001-00000001','created_at'=>gmdate(DATE_ATOM,time()-20),'analysis'=>['overview'=>'old'],'artifacts'=>[]]);
    google_reports_json_write($currentHistoryPath,['schema_version'=>1,'snapshot_id'=>$archiveIds[1],'internal_order_id'=>'gr-20261222-170002-00000002','created_at'=>gmdate(DATE_ATOM,time()-10),'analysis'=>['overview'=>'current'],'artifacts'=>[]]);
    $latestSnapshotPath=google_reports_root().'/snapshots/'.$archiveIds[5].'.json';
    $latestSnapshot=google_reports_json_read($latestSnapshotPath);
    $latestSnapshot['data']=['gsc'=>['status'=>'ok','reports'=>[
        'queries'=>[
            'dimensionHeaders'=>[['name'=>'query']],
            'metricHeaders'=>[['name'=>'clicks'],['name'=>'impressions'],['name'=>'ctr'],['name'=>'position']],
            'rows'=>[
                ['keys'=>['industrial stretch film'],'clicks'=>0,'impressions'=>125,'ctr'=>0.0,'position'=>8.5],
                ['keys'=>['stretch wrap roll'],'clicks'=>7,'impressions'=>80,'ctr'=>0.0875,'position'=>5.2],
                ['keys'=>['manual stretch wrap'],'clicks'=>0,'impressions'=>25,'ctr'=>0.0,'position'=>70.0],
                ['keys'=>['rare stretch term'],'clicks'=>0,'impressions'=>4,'ctr'=>0.0,'position'=>45.0],
            ],
        ],
        'pages'=>['rows'=>[['keys'=>['https://example.test/stretch-film/']]]],
        'page_queries'=>[
            'dimensionHeaders'=>[['name'=>'page'],['name'=>'query']],
            'metricHeaders'=>[['name'=>'clicks'],['name'=>'impressions'],['name'=>'ctr'],['name'=>'position']],
            'rows'=>[
                ['keys'=>['https://example.test/stretch-film/','industrial stretch film'],'clicks'=>5,'impressions'=>125,'ctr'=>0.04,'position'=>8.5],
                ['keys'=>['https://example.test/shrink-film/','shrink film price'],'clicks'=>2,'impressions'=>45,'ctr'=>0.0444,'position'=>12.0],
            ],
        ],
    ]]];
    google_reports_json_write($latestSnapshotPath,$latestSnapshot);
    $visibleArchive=google_reports_snapshot_archive(5);
    $sharedReportContext=google_reports_recent_context(5);
    cms_seo_report_store($sharedReportContext);
    $coreStoredReport=cms_seo_report_get();
    $assert(($coreStoredReport['available']??false)===true
        &&($coreStoredReport['primary_report_id']??'')===($sharedReportContext['primary_report_id']??'')
        &&count($coreStoredReport['reports']??[])===5
        &&count($coreStoredReport['seo_keyword_analysis']['keywords']??[])===4
        &&($coreStoredReport['site_id']??'')===CMS_SITE_ID,
        'core SEO storage independently retains the five latest reports and every received keyword with site ownership');
    $staleCoreReport=$sharedReportContext;
    $staleCoreReport['primary_report_created_at']='2000-01-01T00:00:00Z';
    $throws(static fn()=>cms_seo_report_store($staleCoreReport),'an older report cannot replace a newer core SEO report');
    $assert((cms_seo_report_get()['primary_report_id']??'')===($sharedReportContext['primary_report_id']??''),
        'a rejected stale report leaves the previously stored core SEO report intact');
    $sameReportNewStorageTime=$coreStoredReport;
    $sameReportNewStorageTime['stored_at']='2099-01-01T00:00:00Z';
    $reportWithNewAnalysis=$coreStoredReport;
    $reportWithNewAnalysis['reports'][0]['analysis']=['overview'=>'تحلیل تکمیل‌شده پس از دریافت'];
    $assert(cms_seo_report_fingerprint($coreStoredReport)===cms_seo_report_fingerprint($sameReportNewStorageTime)
        &&cms_seo_report_fingerprint($coreStoredReport)!==cms_seo_report_fingerprint($reportWithNewAnalysis),
        'report fingerprint ignores storage timestamps but detects later analysis revisions for the same snapshot');
    $assert(!is_file($oldHistoryPath)&&is_file($currentHistoryPath),'analysis history outside the latest five reports is removed while retained report analysis remains available');
    $assert(($sharedReportContext['available']??false)===true&&($sharedReportContext['report_count']??0)===5
        &&($sharedReportContext['primary_report_id']??'')===$archiveIds[5]
        &&($sharedReportContext['reports'][0]['is_latest']??false)===true
        &&($sharedReportContext['reports'][1]['is_latest']??true)===false,
        'shared report context exposes exactly five reports and explicitly marks the newest report as primary');
    $truncatedSnapshot=$latestSnapshot;
    $truncatedSnapshot['data']['gsc']['reports']['queries']['_meta']=['truncated'=>true];
    $truncatedSnapshot['data']['gsc']['reports']['page_queries']['_meta']=['truncated'=>true];
    $truncatedBrief=google_reports_seo_keyword_analysis($truncatedSnapshot);
    $assert(($truncatedBrief['query_rows_truncated']??false)===true
        &&($truncatedBrief['page_query_rows_truncated']??false)===true
        &&count($truncatedBrief['keywords']??[])===4
        &&count($truncatedBrief['page_query_rows']??[])===2,
        'SEO analysis preserves all rows received while explicitly propagating upstream Search Console truncation metadata');
    $keywordBrief=$sharedReportContext['seo_keyword_analysis']??[];
    $assert(($keywordBrief['available']??false)===true
        &&($keywordBrief['snapshot_id']??'')===$archiveIds[5]
        &&($keywordBrief['keywords_analyzed']??0)===4
        &&($keywordBrief['high_priority_count']??0)===1
        &&($keywordBrief['medium_priority_count']??0)===1
        &&($keywordBrief['good_performance_count']??0)===1
        &&($keywordBrief['monitor_count']??0)===1
        &&($keywordBrief['keywords'][0]['query']??'')==='industrial stretch film'
        &&($keywordBrief['keywords'][0]['status']??'')==='opportunity'
        &&($keywordBrief['keywords'][1]['status']??'')==='improve'
        &&($keywordBrief['keywords'][2]['status']??'')==='good'
        &&($keywordBrief['keywords'][3]['status']??'')==='monitor'
        &&($keywordBrief['keywords'][0]['clicks']??-1)===0
        &&($keywordBrief['keywords'][0]['impressions']??0)===125
        &&($keywordBrief['keywords'][0]['priority']??'')==='high'
        &&($keywordBrief['page_query_rows_analyzed']??0)===2
        &&($keywordBrief['page_query_rows'][0]['page_url']??'')==='https://example.test/stretch-film/'
        &&($keywordBrief['page_query_rows'][0]['query']??'')==='industrial stretch film'
        &&($keywordBrief['page_query_rows'][0]['impressions']??0)===125,
        'latest SEO analysis preserves every Search Console page-query pair with exact URLs and supporting metrics');


    $pendingRetentionJob=google_reports_manual_job_create('collect_report',304);
    $oldTerminalJob=google_reports_manual_job_create('collect_gsc_report',303);
    $oldTerminalJob['status']='completed';
    $oldTerminalJob['stage']='saved';
    $oldTerminalJob['completed_at']=gmdate(DATE_ATOM,time()-(40*86400));
    $oldTerminalJob['updated_at']=$oldTerminalJob['completed_at'];
    $oldTerminalPath=google_reports_manual_job_path((string)$oldTerminalJob['job_id']);
    google_reports_json_write($oldTerminalPath,$oldTerminalJob);
    $removedJobs=google_reports_manual_job_prune(30);
    $assert($removedJobs===1&&!is_file($oldTerminalPath)&&is_file(google_reports_manual_job_path((string)$pendingRetentionJob['job_id'])),'job retention removes only terminal records older than 30 days and preserves pending work');


    $scriptSource=file_get_contents(dirname(__DIR__).'/script.js');
    $assert(is_string($scriptSource)&&str_contains($scriptSource,'gr-run-report')&&str_contains($scriptSource,'collect_and_send')&&str_contains($scriptSource,'refreshArchive')&&str_contains($scriptSource,"status.status==='completed'")&&!str_contains($scriptSource,'seo-report-progress-steps'),'archive collection runs asynchronously, refreshes the archive in place, and omits the old progress steps');
    $assert(str_contains((string)$scriptSource,'job_status=')&&str_contains((string)$scriptSource,'encodeURIComponent(jobId)'),'archive collection recovers job state by polling its owner-scoped status endpoint after a runner request interruption');
    $archiveAdminSource=file_get_contents(dirname(__DIR__).'/admin.php');
    $assert(is_string($archiveAdminSource)&&str_contains($archiveAdminSource,'id="gr-run-report"')&&str_contains($archiveAdminSource,'id="gr-archive-panel"')&&!str_contains($archiveAdminSource,'id="gr-reports-panel"')&&!str_contains($archiveAdminSource,'id="gr-tab-reports"')&&!str_contains($archiveAdminSource,'class="gr-count"'),'Google Reports collection is launched from the archive and the separate collection tab/count badge are removed');
    $assert(str_contains((string)$archiveAdminSource,'HTTP_ACCEPT')&&str_contains((string)$archiveAdminSource,"'job_id'=>\$createdJobId"),'archive report collection exposes a JSON job-creation response for Ajax');

    $libSource=file_get_contents(dirname(__DIR__).'/lib.php');
    $orderSource=file_get_contents(dirname(__DIR__,3).'/app/order_chatgpt.php');
    $githubSource=file_get_contents(dirname(__DIR__,3).'/app/github.php');
    if (is_string($githubSource)) $githubSource = str_replace("\r\n", "\n", $githubSource);
    if (is_string($libSource)) $libSource = str_replace("\r\n", "\n", $libSource);
    if (is_string($orderSource)) $orderSource = str_replace("\r\n", "\n", $orderSource);
    $submitStart=is_string($orderSource)?strpos($orderSource,'function cms_order_chatgpt_submit('):false;
    $submitEnd=is_string($orderSource)?strpos($orderSource,'function cms_order_chatgpt_queue_local',max(0,(int)$submitStart)):false;
    $submitSource=is_int($submitStart)&&is_int($submitEnd)?substr($orderSource,$submitStart,$submitEnd-$submitStart):'';
    $assert(str_contains($orderSource,'function cms_order_chatgpt_brand_reference(): array')&&str_contains($orderSource, "'entrypoint' => \$folder.'/README.md'")&&substr_count($orderSource,'cms_order_chatgpt_attach_brand_reference($package, $task)')===2&&str_contains($orderSource,"$".'task[\'brand_reference\'] = $reference'),'every direct and local-outbox order carries the same brand reference in task and package context');
    $assert(str_contains($orderSource, 'function cms_order_chatgpt_module_reference_documents(string $module): array') && str_contains($orderSource, 'order-chatgpt/content_studio/README.md') && str_contains($orderSource, 'order-chatgpt/seo/README.md') && str_contains($orderSource, 'order-chatgpt/multilingual/README.md') && str_contains($orderSource, 'modules/google_reports/CHATGPT_WORKFLOW.md') && str_contains($orderSource, 'modules/google_reports/AI-ANALYSIS-GUIDE.md') && str_contains($orderSource, "\$sitePath('order-chatgpt/seo/README.md')") && str_contains($orderSource, "\$sitePath('order-chatgpt/multilingual/README.md')") && str_contains($orderSource, "\$sitePath('order-chatgpt/google_reports/README.md')") && str_contains($orderSource, "\$sitePath('seo/order.schema.json')") && str_contains($orderSource, 'seo/delivery.schema.json') && str_contains($orderSource, 'modules/multilingual/order.schema.json') && str_contains($orderSource, 'modules/multilingual/delivery.schema.json') && str_contains($orderSource, "\$brandPath('website-development/MULTILINGUAL.md')") && str_contains($orderSource, 'modules/google_reports/analysis-request.schema.json') && str_contains($orderSource, 'modules/google_reports/delivery.schema.json'), 'each order module receives exact task documentation, local entrypoints and schemas');
    $assert(substr_count($orderSource, "'brand_reference' => \$task['brand_reference']") === 2, 'direct and local-outbox orders expose brand context inside task');
$assert(str_contains($submitSource,'cms_order_chatgpt_submit_unlocked($module, $orderId, $package, $task)')&&str_contains($submitSource,'return cms_order_chatgpt_queue_local_unlocked($module, $orderId, $package, $task);')&&!str_contains($submitSource,'cms_order_chatgpt_github_write('),'all module submit calls are local-only and delegate to the central private outbox');
    $deliverySyncStart=is_string($libSource)?strpos($libSource,'function google_reports_sync_deliveries(): array {'):false;
    $deliverySyncEnd=is_string($libSource)?strpos($libSource,'function google_reports_next_due(',max(0,(int)$deliverySyncStart)):false;
    $deliverySyncSource=is_int($deliverySyncStart)&&is_int($deliverySyncEnd)?substr($libSource,$deliverySyncStart,$deliverySyncEnd-$deliverySyncStart):'';
    $assert(str_contains($deliverySyncSource,"google_reports_open_private_lock(google_reports_root().'/delivery-sync.lock')")&&str_contains($deliverySyncSource,'LOCK_EX|LOCK_NB')&&str_contains($deliverySyncSource,'google_reports_sync_deliveries_unlocked()')&&str_contains($deliverySyncSource,'finally')&&str_contains($deliverySyncSource,'LOCK_UN'),'Google Reports delivery import is serialized across workers and releases its global sync lock on every exit');
    $deliverySyncUnlockedStart=is_string($libSource)?strpos($libSource,'function google_reports_sync_deliveries_unlocked(): array {'):false;
    $deliverySyncUnlockedEnd=is_string($libSource)?strpos($libSource,"\nfunction ",max(0,(int)$deliverySyncUnlockedStart+10)):false;
    $deliverySyncUnlockedSource=is_int($deliverySyncUnlockedStart)&&is_int($deliverySyncUnlockedEnd)?substr($libSource,$deliverySyncUnlockedStart,$deliverySyncUnlockedEnd-$deliverySyncUnlockedStart):'';
    $assert(str_contains($deliverySyncUnlockedSource,"cms_order_chatgpt_local_path('deliveries', 'google_reports', 'google-reports-bootstrap')")&&strpos($deliverySyncUnlockedSource,"cms_order_chatgpt_local_path('deliveries', 'google_reports', 'google-reports-bootstrap')")<strpos($deliverySyncUnlockedSource,'google_reports_json_files($deliveryDirectory)'), 'Google Reports sync bootstraps the optional module delivery directory before scanning it when no deliveries have arrived yet');
    $assert(str_contains($deliverySyncUnlockedSource,"'/request-' . substr(\$filename,0,-5) . '.lock'")&&str_contains($deliverySyncUnlockedSource,"'/request-' . \$delivery['request_id'] . '.lock'")&&substr_count($deliverySyncUnlockedSource,'LOCK_EX | LOCK_NB')>=2&&substr_count($deliverySyncUnlockedSource,'flock($requestLock, LOCK_UN)')>=2,'Google Reports status refresh and delivery import share the per-request lock used by retry, preventing stale request-state overwrites');
    $assert(str_contains($deliverySyncUnlockedSource,"\$package['expected_delivery_path']")&&str_contains($deliverySyncUnlockedSource,'$packageMatches')&&strpos($deliverySyncUnlockedSource,'$filenameByOrderId')<strpos($deliverySyncUnlockedSource,"cms_order_chatgpt_sync_module('google_reports')")&&substr_count($deliverySyncUnlockedSource,"cms_order_chatgpt_sync_module('google_reports')")===1,'Google Reports validates canonical remote order paths and restores local filename mappings before one clean central synchronization');
    $assert(str_contains($orderSource,'$existingRemote = cms_order_chatgpt_github_read_if_exists((string) $package[\'order_path\']);')&&str_contains($orderSource,"(\$existingRemote['order_system'] ?? '') !== 'kaveh-order-chatgpt'")&&str_contains($orderSource,'$acceptedQueueStatus = $remoteQueueStatus'),'central publisher reconciles an already accepted remote order without rewriting it');
    $assert(str_contains($orderSource,"\$module === 'google_reports'")&&str_contains($orderSource,"\$kind === 'deliveries'")&&str_contains($orderSource,"\$oldRemote['request_id'] ?? null) === \$readableSlotId"),'Google Reports delivery archival recognizes the validated public request slot when no technical order ID is present');
    $assert(str_contains($orderSource,'bool $createOnly = false')&&str_contains($orderSource,'if ($createOnly && $existing !== null)')&&str_contains($orderSource,"'Create Kaveh ChatGPT order ' . \$module . ' ' . \$orderId,")&&str_contains($orderSource,"\$remoteCommitSha = (string) (\$remote['commit']['sha'] ?? '')"),'first-time outbox publication uses create-only GitHub writes and records the accepted commit');

    $remoteRecoveryStart=strpos($submitSource,'$existingRemote = cms_order_chatgpt_github_read_if_exists($remotePath)');
    $remoteRecoveryEnd=strpos($submitSource,"$"."package['schema_version']",max(0,(int)$remoteRecoveryStart));
    $remoteRecoverySource=is_int($remoteRecoveryStart)&&is_int($remoteRecoveryEnd)?substr($submitSource,$remoteRecoveryStart,$remoteRecoveryEnd-$remoteRecoveryStart):'';
    $assert(str_contains($orderSource,'$existingRemote = cms_order_chatgpt_github_read_if_exists((string) $package[\'order_path\']);')&&str_contains($orderSource,"['pending', 'processing', 'needs_revision', 'failed', 'completed']")&&!str_contains($submitSource,'cms_order_chatgpt_github_read_if_exists('),'publisher reconciles valid remote queue states before any create-only write');
    $assert(str_contains($orderSource,"!in_array(\$remoteQueueStatus, ['pending', 'processing', 'needs_revision', 'failed', 'completed'], true)")&&str_contains($orderSource,'از بازنویسی آن جلوگیری شد.'),'publisher refuses malformed or unsupported remote queue states instead of treating them as accepted');
    $assert(str_contains($orderSource,"in_array((\$fresh['status'] ?? ''), ['queued', 'send_failed'], true)")&&str_contains($orderSource,"!empty(\$fresh['local_outbox'])")&&str_contains($orderSource,"'status' => 'send_failed'")&&str_contains($orderSource,'cms_order_chatgpt_github_write(')&&str_contains($orderSource,'cms_order_chatgpt_github_read_if_exists((string) $package[\'order_path\'])'),'failed local-outbox publication is retried only while it remains queued/send_failed; remote lifecycle states are preserved');    $assert(str_contains($orderSource,"\$existingRemote['queue_status'] ?? 'pending'")&&str_contains($orderSource,"['pending', 'processing', 'needs_revision', 'failed', 'completed']")&&str_contains($orderSource,"\$fresh['status'] = \$acceptedQueueStatus"),'central publisher reconciles local state from the accepted remote queue status');
    $assert(str_contains($orderSource,"function cms_order_chatgpt_open_submit_lock(")&&str_contains($orderSource,"'/locks/' . \$module . '-' . \$orderId . '.lock'")&&str_contains($orderSource,'LOCK_EX | LOCK_NB'),'central order submission uses a private exclusive per-order lock');
    $assert(str_contains($orderSource,"'/locks']")&&str_contains($orderSource,'function cms_order_chatgpt_submit_unlocked(')&&str_contains($submitSource,'cms_order_chatgpt_submit_unlocked($module, $orderId, $package, $task)'),'central order lock directory is bootstrapped and held across the complete submit operation');
    $assert(str_contains($orderSource,"((\$verified['mode'] & 0777) !== 0600)")&&str_contains($orderSource,'$opened[\'ino\']')&&str_contains($orderSource,'$after[\'ino\']'),'central order lock validates file identity and private permissions');
    $queueLocalStart=strpos($orderSource,'function cms_order_chatgpt_queue_local(');
    $queueLocalEnd=strpos($orderSource,'function cms_order_chatgpt_queue_local_unlocked(',max(0,(int)$queueLocalStart));
    $queueLocalSource=is_int($queueLocalStart)&&is_int($queueLocalEnd)?substr($orderSource,$queueLocalStart,$queueLocalEnd-$queueLocalStart):'';
    $assert(str_contains($queueLocalSource,"'/locks/' . \$module . '-' . \$orderId . '.lock'")&&str_contains($queueLocalSource,'LOCK_EX | LOCK_NB')&&str_contains($queueLocalSource,'cms_order_chatgpt_queue_local_unlocked('),'local outbox creation shares the per-order lock with direct submission');
    $queueUnlockedStart=strpos($orderSource,'function cms_order_chatgpt_queue_local_unlocked(');
    $queueUnlockedEnd=strpos($orderSource,'function cms_order_chatgpt_publish_queued(',max(0,(int)$queueUnlockedStart));
    $queueUnlockedSource=is_int($queueUnlockedStart)&&is_int($queueUnlockedEnd)?substr($orderSource,$queueUnlockedStart,$queueUnlockedEnd-$queueUnlockedStart):'';
    $assert(str_contains($queueUnlockedSource,'$outboxIdentity')&&str_contains($queueUnlockedSource,"$"."currentOutbox['ino']")&&str_contains($queueUnlockedSource,'Orphaned ChatGPT order outbox could not be removed'),'local order creation compensates an orphaned outbox only when its file identity still matches');
    $unlinkStart=strpos($orderSource,'function cms_order_chatgpt_unlink_if_identity(');
    $unlinkEnd=strpos($orderSource,'function cms_order_chatgpt_publish_queued(',max(0,(int)$unlinkStart));
    $unlinkSource=is_int($unlinkStart)&&is_int($unlinkEnd)?substr($orderSource,$unlinkStart,$unlinkEnd-$unlinkStart):'';
    $assert(str_contains($unlinkSource,'lstat($path)')&&str_contains($unlinkSource,"$"."current['ino']")&&str_contains($unlinkSource,'@unlink($path)'),'outbox cleanup verifies the exact regular-file identity before unlinking');
    $publishStart=strpos($orderSource,'function cms_order_chatgpt_publish_queued(');
    $publishEnd=strpos($orderSource,'function cms_order_chatgpt_retry_failed_sends(',max(0,(int)$publishStart));
    $publishSource=is_int($publishStart)&&is_int($publishEnd)?substr($orderSource,$publishStart,$publishEnd-$publishStart):'';
    $assert(str_contains($publishSource,'$outboxIdentity =')&&substr_count($publishSource,'cms_order_chatgpt_unlink_if_identity($outboxPath, $outboxIdentity)')===2&&str_contains($publishSource,'cms_order_chatgpt_unlink_if_identity($outboxPath, $latestOutboxIdentity)'),'publisher cleanup checks the captured outbox identity after remote operations');
    $assert(str_contains($publishSource,'$publishLock = null;')&&str_contains($publishSource,"'/locks/' . \$module . '-' . \$orderId . '.lock'")&&str_contains($publishSource,'finally {')&&str_contains($publishSource,'LOCK_UN'),'outbox publishing holds the same per-order lock through GitHub and local reconciliation');
    $updateStart=strpos($orderSource,'function cms_order_chatgpt_update_local_order(');
    $updateEnd=strpos($orderSource,'function cms_order_chatgpt_update_local_order_unlocked(',max(0,(int)$updateStart));
    $updateSource=is_int($updateStart)&&is_int($updateEnd)?substr($orderSource,$updateStart,$updateEnd-$updateStart):'';
    $assert(str_contains($updateSource,"'/locks/' . \$module . '-' . \$orderId . '.lock'")&&str_contains($updateSource,'LOCK_EX | LOCK_NB')&&str_contains($updateSource,'cms_order_chatgpt_update_local_order_unlocked('),'local order status mutations use the same per-order lock as submission and publishing');
    $assert(str_contains($publishSource,'$publishLockHeld = false;')&&str_contains($publishSource,'$publishLockHeld = true;')&&str_contains($publishSource,'if ($publishLockHeld)')&&str_contains($publishSource,'cms_order_chatgpt_update_local_order_unlocked('),'outbox failure handling updates state without recursively acquiring its already-held order lock');
    $assert(substr_count($orderSource,'<?php')===1&&substr_count($orderSource,'function cms_order_chatgpt_publish_queued(')===1,'central order contract has one PHP entry point and one outbox publisher definition');
    $jsonWriteStart=strpos($orderSource,'function cms_order_chatgpt_json_write(');
    $jsonReadStart=strpos($orderSource,'function cms_order_chatgpt_json_read(',max(0,(int)$jsonWriteStart));
    $jsonWriteSource=is_int($jsonWriteStart)&&is_int($jsonReadStart)?substr($orderSource,$jsonWriteStart,$jsonReadStart-$jsonWriteStart):'';
    $jsonReadEnd=strpos($orderSource,'function cms_order_chatgpt_github_write(',max(0,(int)$jsonReadStart));
    $jsonReadSource=is_int($jsonReadStart)&&is_int($jsonReadEnd)?substr($orderSource,$jsonReadStart,$jsonReadEnd-$jsonReadStart):'';
    $assert(str_contains($jsonWriteSource,'$temporaryIdentity')&&str_contains($jsonWriteSource,'$afterWrite[\'dev\']')&&str_contains($jsonWriteSource,'$targetBefore')&&str_contains($jsonWriteSource,'$final[\'ino\']'),'central order JSON writes verify temporary identity, destination stability and final inode');
    $assert(str_contains($jsonWriteSource,'fileperms($directory)')&&str_contains($jsonWriteSource,'fileperms($path)')&&str_contains($jsonWriteSource,'0600'),'central order JSON writes verify private directory and file permissions');
    $assert(str_contains($jsonReadSource,"$"."entryAfter['ctime']")&&str_contains($jsonReadSource,"$"."after['mtime']")&&str_contains($jsonReadSource,"$"."entryAfter['dev']")&&str_contains($jsonReadSource,'CMS_ORDER_CHATGPT_MAX_BYTES + 1'),'central order JSON reads verify file identity, metadata stability and bounded size');
    $githubWriteStart=strpos($orderSource,'function cms_order_chatgpt_github_write(');
    $githubWriteEnd=strpos($orderSource,'function cms_order_chatgpt_github_read_if_exists(',max(0,(int)$githubWriteStart));
    $githubWriteSource=is_int($githubWriteStart)&&is_int($githubWriteEnd)?substr($orderSource,$githubWriteStart,$githubWriteEnd-$githubWriteStart):'';
    $assert(strpos($githubWriteSource,'json_encode(')<strpos($githubWriteSource,"cms_github_workspace_request('GET'")&&strpos($githubWriteSource,'strlen($json) > CMS_ORDER_CHATGPT_MAX_BYTES')<strpos($githubWriteSource,"cms_github_workspace_request('GET'"),'central GitHub writes validate and size-limit serialized data before making network requests');
    $assert(str_contains($githubWriteSource,"$"."written['content']['path']")&&str_contains($githubWriteSource,"$"."written['content']['sha']")&&str_contains($githubWriteSource,"$"."written['commit']['sha']")&&str_contains($githubWriteSource,'پاسخ ثبت فایل از GitHub معتبر نیست؛ وضعیت ثبت باید در همگام‌سازی بعدی بررسی شود.'),'central GitHub writes verify returned path, blob SHA and commit SHA before reporting success');
    $githubReadStart=strpos($orderSource,'function cms_order_chatgpt_github_read_if_exists(',max(0,(int)$githubWriteStart));
    $githubWriteSource=is_int($githubWriteStart)&&is_int($githubReadStart)?substr($orderSource,$githubWriteStart,$githubReadStart-$githubWriteStart):'';
    $assert(str_contains($githubWriteSource,"$"."existing !== null")&&str_contains($githubWriteSource,"preg_match('/\\\\A[a-f0-9]{40}\\\\z/iD', $"."existingSha)")&&str_contains($githubWriteSource,'از بازنویسی بدون کنترل نسخه جلوگیری شد.'),'central GitHub writes require a valid existing blob SHA before updating a file');
    $githubReadStart=strpos($orderSource,'function cms_order_chatgpt_github_read_if_exists(');
    $githubReadEnd=strpos($orderSource,'function cms_order_chatgpt_github_read(',max(0,(int)$githubReadStart));
    $githubReadSource=is_int($githubReadStart)&&is_int($githubReadEnd)?substr($orderSource,$githubReadStart,$githubReadEnd-$githubReadStart):'';
    $assert(str_contains($githubReadSource,"$"."response['path']")&&str_contains($githubReadSource,"$"."response['type']")&&str_contains($githubReadSource,"$"."response['sha']")&&str_contains($githubReadSource,"$"."response['encoding']")&&str_contains($githubReadSource,"$"."response['content']")&&str_contains($githubReadSource,'base64_decode($encoded, true)'),'central GitHub reads validate exact path, regular-file type, blob SHA, encoding and strict base64 before decoding');
    $blobReadStart=strpos($githubSource,'function cms_github_git_blob_read(');
    $blobReadEnd=strpos($githubSource,'function cms_github_workspace_request(',max(0,(int)$blobReadStart));
    $blobReadSource=is_int($blobReadStart)&&is_int($blobReadEnd)?substr($githubSource,$blobReadStart,$blobReadEnd-$blobReadStart):'';
    $assert(str_contains($blobReadSource,'/git/blobs/')&&str_contains($blobReadSource,'20 * 1024 * 1024')&&str_contains($blobReadSource,'preg_match'),'GitHub large-file blob fallback validates SHA and bounds the API response');
    $assert(str_contains($blobReadSource,"$"."settings['repository'] !== 'akampackwp-ops/site'")&&str_contains($blobReadSource,"$"."settings['branch'] !== 'main'")&&str_contains($blobReadSource,'$token ===')&&str_contains($blobReadSource,"'https://api.github.com/repos/akampackwp-ops/site/git/blobs/'"),'GitHub blob reads are restricted to the verified central repository and fixed API host');
    $assert(str_contains($githubReadSource,"$"."encoding === 'none'")&&str_contains($githubReadSource,'cms_github_git_blob_read($responseSha, $path)')&&str_contains($githubReadSource,"$"."blob['size'] > CMS_ORDER_CHATGPT_MAX_BYTES"),'GitHub order reads retrieve large-file content through the verified Git blob API');
    $assert(str_contains($githubReadSource,"cms_order_chatgpt_git_blob_sha($"."raw)")&&str_contains($githubReadSource,'hash_equals(strtolower($responseSha), $computedBlobSha)')&&str_contains($githubReadSource,'$blob[\'size\'] !== strlen($raw)'),'GitHub order reads verify the Git object SHA-1 and exact large-blob byte length after decoding');
    $assert(str_contains($orderSource,'function cms_order_chatgpt_git_blob_sha(string $content): string'),'Git blob checksum is isolated in a deterministic helper');
    $assert(cms_order_chatgpt_git_blob_sha('test') === '30d74d258442c7c65512eafab474568dd706c430','Git blob checksum matches the known SHA-1 test vector for the exact Git object framing');
    $assert(!hash_equals(cms_order_chatgpt_git_blob_sha('test'),cms_order_chatgpt_git_blob_sha('Test')),'Git blob checksum detects content changes');
    $retryStart=strpos($orderSource,'function cms_order_chatgpt_retry_failed_sends(');
    $retryEnd=strpos($orderSource,'function cms_order_chatgpt_local_orders(',max(0,(int)$retryStart));
    $retrySource=is_int($retryStart)&&is_int($retryEnd)?substr($orderSource,$retryStart,$retryEnd-$retryStart):'';
    $assert(str_contains($retrySource,'LOCK_EX | LOCK_NB')&&str_contains($retrySource,'cms_order_chatgpt_update_local_order_unlocked(')&&str_contains($retrySource,"(\$current['status'] ?? '') !== 'send_failed'"),'failed-send retries recheck state and claim under the shared order lock');
    $assert(str_contains($retrySource,"(\$current['status'] ?? '') === 'queued' && !empty(\$current['local_outbox'])")&&str_contains($retrySource,"['status' => 'send_failed']"),'failed-send retry finalization is conditional under the shared order lock');
    $bootstrapStart=strpos($orderSource,'function cms_order_chatgpt_storage_bootstrap(');
    $bootstrapEnd=strpos($orderSource,'function cms_order_chatgpt_open_submit_lock(',max(0,(int)$bootstrapStart));
    $bootstrapSource=is_int($bootstrapStart)&&is_int($bootstrapEnd)?substr($orderSource,$bootstrapStart,$bootstrapEnd-$bootstrapStart):'';
    $assert(str_contains($bootstrapSource,"((\$verified['mode'] & 0777) !== 0700)")&&str_contains($bootstrapSource,"((\$verified['mode'] & 0170000) !== 0040000)")&&str_contains($bootstrapSource,"(int) \$verified['ino'] !== (int) \$after['ino']"),'central order storage bootstrap verifies directory type, inode and private mode');
    $publishStart=strpos($orderSource,'function cms_order_chatgpt_publish_queued(');
    $publishEnd=strpos($orderSource,'function cms_order_chatgpt_retry_failed_sends(',max(0,(int)$publishStart));
    $publishSource=is_int($publishStart)&&is_int($publishEnd)?substr($orderSource,$publishStart,$publishEnd-$publishStart):'';
    $assert(str_contains($publishSource,'$leftPriority = ($left[\'status\'] ?? \'\') === \'queued\' ? 0 : 1;')&&str_contains($publishSource,"['queued', 'send_failed']")&&str_contains($publishSource,"in_array((\$fresh['status'] ?? ''), ['queued', 'send_failed'], true)")&&str_contains($publishSource,"!empty(\$fresh['local_outbox'])")&&str_contains($publishSource,"'status' => 'send_failed'"),'publisher prioritizes first-time queued orders and retains failures for a later click of the same button');
    $inventoryStart=strpos($orderSource,'function cms_order_chatgpt_local_orders(');
    $inventoryEnd=$inventoryStart===false?false:strpos($orderSource,"\nfunction ",$inventoryStart+10);
    $inventorySource=is_int($inventoryStart)&&is_int($inventoryEnd)?substr($orderSource,$inventoryStart,$inventoryEnd-$inventoryStart):'';
    $assert(str_contains($inventorySource,'$moduleEntries = @scandir($base)')&&str_contains($inventorySource,'if (!is_array($moduleEntries))')&&str_contains($inventorySource,'$entryStat = @lstat($entryPath)'),'central order inventory uses checked directory enumeration and rejects unsafe module directories');
    $assert(str_contains($inventorySource,"preg_match('/\\\\A([a-zA-Z0-9][a-zA-Z0-9-]{5,95})\\\\.json\\\\z/D'")&&str_contains($inventorySource,"\$item['order_id'] ?? null")&&str_contains($inventorySource,'filename and order metadata mismatch')&&str_contains($inventorySource,'path is not a regular file'),'non-content order inventory validates filenames, file types and matching module/order metadata before inclusion');
    $assert(str_contains($inventorySource,'$paths = glob($directory . \'/*.json\')')&&str_contains($inventorySource,'if (!is_array($paths))')&&str_contains($inventorySource,'فهرست سفارش‌های ماژول قابل خواندن نیست'),'central order inventory fails closed when an order directory cannot be enumerated');
    $artifactStart=strpos($orderSource,'function cms_order_chatgpt_save_artifacts(');
    $artifactEnd=strpos($orderSource,'function cms_order_chatgpt_artifact_path(',max(0,(int)$artifactStart));
    $artifactSource=is_int($artifactStart)&&is_int($artifactEnd)?substr($orderSource,$artifactStart,$artifactEnd-$artifactStart):'';
    $assert(str_contains($artifactSource,'$temporaryIdentity')&&str_contains($artifactSource,'$afterWrite')&&str_contains($artifactSource,'$beforeRename')&&str_contains($artifactSource,"$"."final['ino']")&&str_contains($artifactSource,'fileperms($path)')&&str_contains($artifactSource,'فایل پیوست پس از ثبت نهایی قابل تأیید نیست'),'central order artifact writes verify private permissions, temporary inode, byte count and final file identity');
    $artifactEndpointSource=file_get_contents(dirname(__DIR__,3).'/admin/order-artifact.php');
    $assert(is_string($artifactEndpointSource)&&str_contains($artifactEndpointSource,'stream_get_contents($handle, 131073)')&&str_contains($artifactEndpointSource,"$"."afterHandle['ino']")&&str_contains($artifactEndpointSource,'$finfo->buffer($bytes)')&&str_contains($artifactEndpointSource,'echo $bytes')&&!str_contains($artifactEndpointSource,'readfile($real)'),'private artifact endpoint serves bounded bytes from an identity-verified handle and validates MIME from the same buffer');
    $artifactSaveStart=strpos($orderSource,'function cms_order_chatgpt_save_artifacts(');
    $artifactSaveEnd=strpos($orderSource,'function cms_order_chatgpt_save_artifacts_unlocked(',max(0,(int)$artifactSaveStart));
    $artifactSaveWrapper=is_int($artifactSaveStart)&&is_int($artifactSaveEnd)?substr($orderSource,$artifactSaveStart,$artifactSaveEnd-$artifactSaveStart):'';
    $assert(str_contains($artifactSaveWrapper,"'/locks/' . \$module . '-' . \$orderId . '.lock'")&&str_contains($artifactSaveWrapper,'LOCK_EX | LOCK_NB')&&str_contains($artifactSaveWrapper,'cms_order_chatgpt_save_artifacts_unlocked($module, $orderId, $delivery)'),'central order artifact writes are serialized with the same per-order lock used by order mutations');
    $artifactUnlockedStart=strpos($orderSource,'function cms_order_chatgpt_save_artifacts_unlocked(');
    $artifactUnlockedEnd=strpos($orderSource,'function cms_order_chatgpt_artifact_path(',max(0,(int)$artifactUnlockedStart));
    $artifactUnlocked=is_int($artifactUnlockedStart)&&is_int($artifactUnlockedEnd)?substr($orderSource,$artifactUnlockedStart,$artifactUnlockedEnd-$artifactUnlockedStart):'';
    $assert(str_contains($artifactUnlocked,'$seenNames = []')&&str_contains($artifactUnlocked,'$normalizedName = strtolower($name)')&&str_contains($artifactUnlocked,'isset($seenNames[$normalizedName])'),'central order artifact delivery rejects duplicate filenames case-insensitively for cross-platform filesystem safety');
    $updateUnlockedStart=strpos($orderSource,'function cms_order_chatgpt_update_local_order_unlocked(');
    $updateUnlockedEnd=strpos($orderSource,'function cms_order_chatgpt_local_delivery(',max(0,(int)$updateUnlockedStart));
    $updateUnlocked=is_int($updateUnlockedStart)&&is_int($updateUnlockedEnd)?substr($orderSource,$updateUnlockedStart,$updateUnlockedEnd-$updateUnlockedStart):'';
    $assert(str_contains($updateUnlocked,"$"."currentStatus === 'superseded'")&&str_contains($updateUnlocked,"$"."currentStatus === 'completed'")&&str_contains($updateUnlocked,'سفارش جایگزین‌شده قابل احیا')&&str_contains($updateUnlocked,'سفارش تکمیل‌شده قابل بازگشت'),'central order updates enforce terminal completed and superseded states under the per-order lock');
    $assert(str_contains($artifactUnlocked,'$width > 10000')&&str_contains($artifactUnlocked,'$height > 10000')&&str_contains($artifactUnlocked,'($width * $height) > 20000000'),'central order artifact images enforce maximum dimensions and pixel count before persistence');
    $syncStart=strpos($orderSource,'function cms_order_chatgpt_sync_module(');
    $syncEnd=strpos($orderSource,'function cms_order_chatgpt_mark_completed(',max(0,(int)$syncStart));
    $syncSource=is_int($syncStart)&&is_int($syncEnd)?substr($orderSource,$syncStart,$syncEnd-$syncStart):'';
    $assert(str_contains($syncSource,'!is_string($name)')&&str_contains($syncSource,"!is_string($"."entry['path'] ?? null)")&&str_contains($syncSource,"!is_string($"."remoteModule)")&&str_contains($syncSource,"!is_string($"."remoteId)")&&str_contains($syncSource,"!is_string($"."status)")&&str_contains($syncSource,'cms_order_chatgpt_timestamp_valid($remoteCreatedAt)'),'central order sync strictly validates remote identity, status and delivery timestamp types');
    $assert(str_contains($syncSource, 'in_array(($currentOrder[\'status\'] ?? \'\'), [\'completed\', \'superseded\'], true)') && str_contains($syncSource, '$remoteUpdatedAt') && str_contains($syncSource, 'cms_order_chatgpt_timestamp_valid($remoteUpdatedAt)'), 'central order sync preserves terminal status on duplicate rejection and validates remote status timestamps');
    $assert(str_contains($syncSource,"!is_array($"."entries) || !array_is_list($"."entries) || count($"."entries) > 1000")&&str_contains($syncSource,'فهرست فایل‌های وضعیت یا تحویل از GitHub ساختار معتبری ندارد یا بیش از حد بزرگ است.')&&str_contains($syncSource,"!is_string($"."type) || !in_array($"."type, ['file', 'dir'], true)")&&str_contains($syncSource,"$"."type === 'dir'")&&str_contains($syncSource,"'[invalid-entry]'"),'central order sync bounds remote inventory size and validates every GitHub directory entry');
    $assert(str_contains($syncSource,'$existingDeliveryStat')&&str_contains($syncSource,'cms_order_chatgpt_json_equivalent')&&str_contains($syncSource,'cms_order_chatgpt_quarantine_delivery_conflict')&&str_contains($syncSource,'نسخه قبلی حفظ شد'),'central order sync compares JSON semantically and preserves unverified conflicting delivery snapshots');
    $snapshotCheckPos=strpos($syncSource,'$existingDeliveryStat');
    $artifactSavePos=strpos($syncSource,'cms_order_chatgpt_save_artifacts_unlocked($module, $id, $remote)');
    $assert(is_int($snapshotCheckPos)&&is_int($artifactSavePos)&&$snapshotCheckPos<$artifactSavePos,'central order sync validates delivery snapshot before writing artifact files');
    $deliveryBranchStart=strpos($syncSource,"$"."syncLockPath = cms_order_chatgpt_private_root()");
    $deliveryBranchEnd=strpos($syncSource,"$"."result['deliveries'][] = $"."id;",max(0,(int)$deliveryBranchStart));
    $deliveryBranchSource=is_int($deliveryBranchStart)&&is_int($deliveryBranchEnd)?substr($syncSource,$deliveryBranchStart,$deliveryBranchEnd-$deliveryBranchStart):'';
    $assert(str_contains($deliveryBranchSource,'LOCK_EX | LOCK_NB')&&str_contains($deliveryBranchSource,'cms_order_chatgpt_save_artifacts_unlocked')&&str_contains($deliveryBranchSource,'cms_order_chatgpt_update_local_order_unlocked')&&str_contains($deliveryBranchSource,'finally')&&str_contains($deliveryBranchSource,'LOCK_UN'),'central delivery sync holds the per-order lock across snapshot, artifact and order updates');
    $statusBranchStart=strpos($syncSource,"if ($"."kind === 'status')");
    $statusBranchEnd=strpos($syncSource,"} else {",$statusBranchStart);
    $statusBranchSource=is_int($statusBranchStart)&&is_int($statusBranchEnd)?substr($syncSource,$statusBranchStart,$statusBranchEnd-$statusBranchStart):'';
    $assert(str_contains($statusBranchSource,'$syncLockPath = cms_order_chatgpt_private_root()')&&str_contains($statusBranchSource,'cms_order_chatgpt_open_submit_lock($syncLockPath)')&&str_contains($statusBranchSource,'cms_order_chatgpt_update_local_order_unlocked')&&str_contains($statusBranchSource,'strtotime($remoteUpdatedAt) <= strtotime($localUpdatedAt)')&&str_contains($statusBranchSource,'finally')&&str_contains($statusBranchSource,'LOCK_UN'),'central remote status sync is serialized and rejects stale status timestamps');
    $duplicateBranchStart=strpos($syncSource,"if ($"."kind === 'deliveries' && ($"."remote['status'] ?? '') === 'duplicate_rejected')");
    $duplicateBranchEnd=strpos($syncSource,"if ($"."kind === 'status')",$duplicateBranchStart);
    $duplicateBranchSource=is_int($duplicateBranchStart)&&is_int($duplicateBranchEnd)?substr($syncSource,$duplicateBranchStart,$duplicateBranchEnd-$duplicateBranchStart):'';
    $assert(str_contains($duplicateBranchSource,'cms_order_chatgpt_open_submit_lock')&&str_contains($duplicateBranchSource,'cms_order_chatgpt_update_local_order_unlocked')&&str_contains($duplicateBranchSource,"['completed', 'superseded']")&&str_contains($duplicateBranchSource,'strtotime($remoteUpdatedAt) <= strtotime($localUpdatedAt)')&&str_contains($duplicateBranchSource,'finally'),'duplicate-rejected delivery status is locked, terminal-safe and timestamp-monotonic');
    $assert(str_contains($duplicateBranchSource,"!is_string($"."remoteUpdatedAt) || !cms_order_chatgpt_timestamp_valid($"."remoteUpdatedAt)")&&str_contains($statusBranchSource,"!is_string($"."remoteUpdatedAt) || !cms_order_chatgpt_timestamp_valid($"."remoteUpdatedAt)")&&!str_contains($statusBranchSource,'gmdate(DATE_ATOM)'),'remote status and duplicate-rejection updates reject missing or malformed timestamps instead of inventing a newer local time');
    $assert(str_contains($orderSource,'function cms_order_chatgpt_timestamp_valid(string $value): bool')&&str_contains($orderSource,"DateTimeImmutable::createFromFormat('!Y-m-d\\\\TH:i:sP', $"."normalized)")&&str_contains($orderSource,"$"."errors = DateTimeImmutable::getLastErrors()")&&str_contains($orderSource,"$"."errors['warning_count']")&&str_contains($orderSource,"$"."errors['error_count']")&&str_contains($orderSource,'cms_order_chatgpt_timestamp_valid($remoteUpdatedAt)')&&str_contains($orderSource,'cms_order_chatgpt_timestamp_valid($remoteCreatedAt)'),'central order sync requires strict offset-aware calendar timestamps');
    $artifactSaveStart=strpos($orderSource,'function cms_order_chatgpt_save_artifacts_unlocked(');
    $artifactSaveEnd=strpos($orderSource,'function cms_order_chatgpt_artifact_path(',max(0,(int)$artifactSaveStart));
    $artifactSaveSource=is_int($artifactSaveStart)&&is_int($artifactSaveEnd)?substr($orderSource,$artifactSaveStart,$artifactSaveEnd-$artifactSaveStart):'';
    $assert(str_contains($artifactSaveSource,"hash_equals(hash('sha256', $"."artifact['bytes']), hash('sha256', $"."existingBytes))")&&str_contains($artifactSaveSource,'فایل پیوست موجود با محتوای تحویل جدید متفاوت است.')&&str_contains($artifactSaveSource,'$existingPathAfter')&&str_contains($artifactSaveSource,"$"."existingAfter['mtime']")&&str_contains($artifactSaveSource,"$"."existingAfter['ctime']")&&str_contains($artifactSaveSource,"chmod($"."path, 0600)"),'central delivery artifacts are immutable on repeat sync and existing file identity, timestamps and private mode are verified');

    $retryNow=1700000000;
    $assert(cms_github_retry_after_timestamp(['retry-after'=>'120'],$retryNow)===$retryNow+120,'GitHub Retry-After delta seconds are parsed deterministically');
    $assert(cms_github_retry_after_timestamp(['retry-after'=>gmdate('D, d M Y H:i:s \\G\\M\\T',$retryNow+300)],$retryNow)===$retryNow+300,'GitHub Retry-After HTTP dates are parsed deterministically');
    $assert(cms_github_retry_after_timestamp(['x-ratelimit-reset'=>(string)($retryNow+600)],$retryNow)===$retryNow+600,'GitHub rate-limit reset timestamps are parsed deterministically');
    $assert(cms_github_retry_after_timestamp(['retry-after'=>'tomorrow'],$retryNow)===null,'arbitrary natural-language Retry-After values are rejected');
    $assert(cms_github_retry_after_timestamp(['retry-after'=>'99999999'],$retryNow)===null,'Retry-After delays above 24 hours are rejected');

    $assert(cms_github_retry_after_timestamp(['retry-after'=>'0'],$retryNow)===null,'zero Retry-After delay does not create an artificial backoff');
    $assert(cms_github_retry_after_timestamp(['retry-after'=>'1199999999'],$retryNow)===null,'oversized Retry-After integer strings are rejected');
    $assert(cms_github_retry_after_timestamp(['retry-after'=>'Mon, 29 Feb 2024 12:00:00 GMT'],$retryNow)===null,'Retry-After weekday must match its calendar date');
    $assert(cms_github_retry_after_timestamp(['retry-after'=>'Wed, 21 Oct 2015 25:00:00 GMT'],$retryNow)===null,'Retry-After rejects out-of-range clock values');
    $assert(cms_github_retry_after_timestamp(['retry-after'=>gmdate('D, d M Y H:i:s \\G\\M\\T',$retryNow-60)],$retryNow)===null,'past HTTP-date Retry-After values are ignored');
    $assert(cms_github_retry_after_timestamp(['x-ratelimit-reset'=>(string)($retryNow+86401)],$retryNow)===null,'rate-limit reset timestamps beyond 24 hours are rejected');
    $assert(cms_github_retry_after_timestamp(['x-ratelimit-reset'=>'not-a-timestamp'],$retryNow)===null,'malformed rate-limit reset timestamps are rejected');
    $assert(cms_github_retry_after_timestamp(['retry-after'=>'120','x-ratelimit-reset'=>(string)($retryNow+300)],$retryNow)===$retryNow+300,'GitHub backoff honors the later valid retry signal');
    $assert(cms_github_retry_after_timestamp(['retry-after'=>'Tue, 32 Jan 2027 00:00:00 GMT'],$retryNow)===null,'invalid calendar dates in Retry-After are rejected');

    $githubAdminSource=file_get_contents(dirname(__DIR__,3).'/admin/github.php');
    $settingsAdminSource=file_get_contents(dirname(__DIR__,3).'/admin/settings.php');
    if(is_string($settingsAdminSource))$settingsAdminSource=str_replace("\r\n","\n",$settingsAdminSource);
    $githubConnectionFormLine=is_string($settingsAdminSource)?(array_values(array_filter(explode("\n",$settingsAdminSource),static fn(string $line):bool=>str_contains($line,'$githubConnectionAction')&&str_contains($line,'<form')))[0]??''):'';
    $assert(is_string($githubAdminSource)&&is_string($settingsAdminSource)&&!str_contains($settingsAdminSource,'onsubmit=')&&str_contains($githubConnectionFormLine,'method="post"')&&str_contains($githubConnectionFormLine,'action=')&&!str_contains($githubConnectionFormLine,'confirm_disconnect'),'GitHub connection uses a dedicated POST form without a redundant confirmation checkbox or inline JavaScript handler');
    $executionModeStart=is_string($githubAdminSource)?strpos($githubAdminSource,'elseif ($action === \'save_execution_mode\')'):false;
    $executionModeEnd=is_string($githubAdminSource)?strpos($githubAdminSource,'elseif ($action === \'save_github\')',max(0,(int)$executionModeStart)):false;
    $executionModeSource=is_int($executionModeStart)&&is_int($executionModeEnd)?substr($githubAdminSource,$executionModeStart,$executionModeEnd-$executionModeStart):'';
    $assert(str_contains($executionModeSource,'cms_github_config_update(static function (array $current) use ($mode)')&&!str_contains($executionModeSource,'cms_github_config_write($githubConfig)'),'GitHub execution-mode updates re-read and mutate current configuration under lock instead of overwriting a stale page snapshot');
    $githubAdminSource=file_get_contents(dirname(__DIR__,3).'/admin/github.php');
    $settingsAdminSource=file_get_contents(dirname(__DIR__,3).'/admin/settings.php');
    $githubTokenInput='';
    if(is_string($settingsAdminSource)&&preg_match('/<input\\b(?=[^>]*\\bname="github_token")[^>]*>/s',$settingsAdminSource,$tokenInputMatch)===1)$githubTokenInput=$tokenInputMatch[0];
    $assert(is_string($githubAdminSource)&&is_string($settingsAdminSource)&&!str_contains($githubAdminSource,'$currentGithubToken')&&!str_contains($settingsAdminSource,'$currentGithubToken')&&$githubTokenInput!==''&&str_contains($githubTokenInput,'value=""')&&str_contains($githubTokenInput,'autocomplete="new-password"')&&str_contains($settingsAdminSource,'reveal_integration_secret')&&str_contains($settingsAdminSource,"cms_github_decrypt_token("),'GitHub settings never embeds the stored token and reveals it only through the authenticated secret-reveal endpoint');
    $repositorySaveStart=strpos($githubSource,'function cms_github_repository_settings_save(');
    $repositorySaveEnd=is_int($repositorySaveStart)?strpos($githubSource,"\nfunction ",$repositorySaveStart+10):false;
    $repositorySaveSource=is_int($repositorySaveStart)&&is_int($repositorySaveEnd)?substr($githubSource,$repositorySaveStart,$repositorySaveEnd-$repositorySaveStart):'';
    $assert(str_contains($repositorySaveSource,'bool $bypassBackoff = false')&&preg_match_all('/cms_github_http_request\\s*\\([\\s\\S]*?\\$bypassBackoff\\s*\\)/',$repositorySaveSource)===2&&str_contains($githubSource,"cms_github_repository_settings_save($"."settings['repository'], $"."settings['branch'], true, true)"),'explicit GitHub connection tests bypass an existing cooldown for both repository and branch verification requests');
    $githubSource=file_get_contents(dirname(__DIR__,3).'/app/github.php');
    $apiRequestStart=strpos($githubSource,'function cms_github_api_request(');
    $apiRequestSource=is_int($apiRequestStart)?substr($githubSource,$apiRequestStart):'';
    $assert(str_contains($apiRequestSource, "$"."ownedRemoteRoot = 'sites/' . CMS_SITE_ID . '/order-chatgpt/'") && str_contains($apiRequestSource, "!"."str_starts_with($"."path, $"."ownedRemoteRoot)"), 'central GitHub transport binds all site-scoped requests to the current CMS_SITE_ID');
    $migrationStart=strpos($libSource,'function google_reports_migrate_legacy_orders(): array');
    $migrationEnd=strpos($libSource,'function google_reports_sync_deliveries_unlocked',max(0,(int)$migrationStart));
    $migrationSource=is_int($migrationStart)&&is_int($migrationEnd)?substr($libSource,$migrationStart,$migrationEnd-$migrationStart):'';
    $assert(str_contains($migrationSource, "'order_path' => $"."remoteOrderPath")&&!str_contains($migrationSource,'.kaveh/deliveries/google_reports')&&!str_contains($migrationSource,'google_reports_github_read($legacyDeliveryPath)'), 'Google Reports migrates only local requests into the current site namespace and never imports repository-global legacy deliveries');
    $assert(str_contains($apiRequestSource,"isset($"."payload['branch'])")&&str_contains($apiRequestSource,"$"."payload['branch'] !== $"."branch")&&str_contains($apiRequestSource,"$"."payload['branch'] = $"."branch"),'GitHub writes reject a payload branch that differs from the fixed configured branch');

    $statusStart=strpos($githubSource,'function cms_github_connection_status(');
    $statusEnd=strpos($githubSource,'function cms_github_api_backoff_timestamp_valid(',max(0,(int)$statusStart));
    $statusSource=is_int($statusStart)&&is_int($statusEnd)?substr($githubSource,$statusStart,$statusEnd-$statusStart):'';
    $assert(str_contains($statusSource,'cms_github_api_backoff_update(static fn(array $state): array => $state, false)')&&str_contains($statusSource,"$"."backoff['retry_after']")&&str_contains($statusSource,"$"."backoff['last_failure_at']")&&str_contains($statusSource,"$"."backoff['last_failure_reason']"),'GitHub connection status reads cooldown details from the dedicated backoff store');

    $backoffStart=strpos($githubSource,'function cms_github_api_backoff_update(');
    $backoffEnd=strpos($githubSource,'function cms_github_http_request(',max(0,(int)$backoffStart));
    $backoffSource=is_int($backoffStart)&&is_int($backoffEnd)?substr($githubSource,$backoffStart,$backoffEnd-$backoffStart):'';
    $assert(str_contains($backoffSource,'github-api-backoff.lock')&&str_contains($backoffSource,'LOCK_EX')&&str_contains($backoffSource,'github-api-backoff.json'),'GitHub API backoff state is stored separately behind a dedicated exclusive lock');
    $assert(str_contains($backoffSource,'fopen($temporary, \'x+b\')')&&str_contains($backoffSource,'fsync($handle)')&&str_contains($backoffSource,'rename($temporary, $statePath)'),'GitHub API backoff state uses exclusive temporary creation, durable flush and atomic replacement');
    $assert(str_contains($backoffSource,'$temporaryIdentity')&&str_contains($backoffSource,'$afterWrite[\'ino\']')&&str_contains($backoffSource,'$finalState[\'ino\']')&&str_contains($backoffSource,'fileperms($temporary)'),'GitHub API backoff writes verify temporary and final inode identity, byte length and private mode');
    $assert(str_contains($backoffSource,'$permissionEntry[\'dev\']')&&str_contains($backoffSource,'$permissionEntry[\'ino\']')&&str_contains($backoffSource,'clearstatcache(true, $statePath)')&&str_contains($backoffSource,'fileperms($statePath)'),'GitHub API backoff rechecks final file identity and private mode after chmod');
    
    $retryHelperStart=strpos($githubSource,'function cms_github_retry_after_timestamp(');
    $retryHelperEnd=strpos($githubSource,'function cms_github_api_backoff_failure(',max(0,(int)$retryHelperStart));
    $retryHelper=is_int($retryHelperStart)&&is_int($retryHelperEnd)?substr($githubSource,$retryHelperStart,$retryHelperEnd-$retryHelperStart):'';
    $assert(str_contains($retryHelper,"$"."headers['retry-after']")&&str_contains($retryHelper,"$"."headers['x-ratelimit-reset']")&&str_contains($retryHelper,'86400'),'GitHub Retry-After and rate-limit reset headers are parsed and bounded to 24 hours');
    $assert(str_contains($backoffSource,'?int $retryAt = null')&&str_contains($backoffSource,'$retryAt !== null')&&str_contains($backoffSource,'min($retryAt, $now + 86400)'),'GitHub API backoff honors valid server retry timestamps without exceeding its safety cap');
    $assert(str_contains($backoffSource,'use ($reason, $status, $retryAt)')&&str_contains($backoffSource,'$retryAt !== null'),'GitHub API backoff mutation closure captures the server retry timestamp');
    $httpStart=strpos($githubSource,'function cms_github_http_request(');
    $httpEnd=strpos($githubSource,'function cms_github_connection_test_token(',max(0,(int)$httpStart));
    $httpSource=is_int($httpStart)&&is_int($httpEnd)?substr($githubSource,$httpStart,$httpEnd-$httpStart):'';
    $assert(str_contains($httpSource,"\$method === 'GET' && \$payload !== []")&&str_contains($httpSource,"\$method === 'PUT' && (\$payload === [] || array_is_list(\$payload))"),'GitHub HTTP requests enforce bodyless GET and non-empty JSON-object PUT contracts');
    $assert(str_contains($httpSource,"$"."decodedObject = \$raw === '' ? null : json_decode(\$raw)")&&str_contains($httpSource,'$validJsonResponse = is_array($decoded)')&&str_contains($httpSource,'is_object($decodedObject) || ($method === \'GET\' && is_array($decodedObject))'),'GitHub API accepts JSON objects for all methods and JSON lists only for GET directory responses');
    $assert(str_contains($httpSource,'strlen($token) < 20')&&str_contains($httpSource,'strlen($token) > 4096')&&str_contains($httpSource,'preg_match(\'/[\\\\x00-\\\\x20\\\\x7f]/\', $token)'),'GitHub HTTP requests reject short, oversized and control-character tokens before building Authorization headers');
    $assert(str_contains($githubSource,'CURLOPT_HEADERFUNCTION')&&str_contains($githubSource,'$responseHeaders[$name] = $value')&&str_contains($githubSource,'cms_github_retry_after_timestamp($responseHeaders)'),'GitHub API HTTP handling captures retry headers for rate-limit and authorization failures');
    $assert(str_contains($githubSource,'$maxBytes < 1 || $maxBytes > 20971520')&&str_contains($githubSource,'if (!curl_setopt_array($handle, $options))')&&str_contains($githubSource,'curl_close($handle);'),'GitHub HTTP requests enforce a bounded response size and fail cleanly if cURL options cannot be applied');
    $assert(str_contains($githubSource,"if (str_starts_with(\$line, 'HTTP/'))")&&str_contains($githubSource,'$responseHeaders = [];'),'GitHub API retry headers are reset for each HTTP response block so proxy or interim headers cannot affect the final response');
    $assert(str_contains($githubSource,'$invalidResponseHeaders = []')&&str_contains($githubSource,'isset($invalidResponseHeaders[$name])')&&str_contains($githubSource,'Conflicting duplicate retry headers'),'GitHub API ignores duplicate Retry-After or rate-limit reset headers instead of trusting an ambiguous last value');
    $assert(str_contains($backoffSource,'cms_github_api_backoff_update(static function')&&str_contains($backoffSource,'failure_count'),'GitHub API failure counters are incremented under the dedicated lock without rewriting OAuth configuration');
    $assert(str_contains($backoffSource,'if (!$write)')&&str_contains($backoffSource,'cms_github_api_backoff_update(static fn(array $current): array => $current, false)'),'GitHub API backoff checks read state under lock without rewriting the state file on every request');
    
    $assert(str_contains($backoffSource,'$lockMode = $write ? LOCK_EX : LOCK_SH')&&str_contains($backoffSource,'flock($lock, $lockMode)'),'GitHub API backoff reads use a shared lock while state mutations use an exclusive lock');
    
    $assert(str_contains($backoffSource,"fopen(\$statePath, 'rb')")&&str_contains($backoffSource,'fstat($handle)')&&str_contains($backoffSource,'$openedAfter[\'ctime\']'),'GitHub API backoff state reads verify opened-file identity and metadata stability');
    $assert(str_contains($backoffSource,'array_diff(array_keys($decoded)')&&str_contains($backoffSource,'is_int($candidate[\'failure_count\'])')&&str_contains($backoffSource,'preg_match('),'GitHub API backoff state rejects unknown fields and malformed values');
    $assert(str_contains($backoffSource,'$next = $mutator($state)')&&str_contains($backoffSource,'خروجی به‌روزرسانی وضعیت محدودیت GitHub معتبر نیست.')&&str_contains($backoffSource,'!cms_github_api_backoff_retry_after_valid($next[\'retry_after\'])'),'GitHub API backoff validates mutated state before returning or persisting it');
    $assert(str_contains($backoffSource,'$candidate[\'failure_count\'] === 0')&&str_contains($backoffSource,'$candidate[\'last_failure_reason\'] !== \'\'')&&str_contains($backoffSource,'$next[\'failure_count\'] === 0')&&str_contains($backoffSource,'$next[\'retry_after\'] === 0'),'GitHub backoff state enforces consistent cleared and failed-state field combinations');
    $assert(str_contains($githubSource,'if ($state === $cleared)')&&str_contains($backoffSource,'}, true);'),'GitHub API successful requests avoid rewriting an already-cleared backoff state');
    $assert(str_contains($githubSource,'function cms_github_api_backoff_timestamp_valid')&&str_contains($githubSource,"cms_github_api_backoff_timestamp_valid($"."candidate['last_failure_at'])")&&!str_contains($githubSource,"strtotime($"."candidate['last_failure_at'])"),'GitHub backoff state accepts only strict round-tripped ISO timestamps and rejects loosely parsed relative dates');

    $assert(cms_github_api_backoff_timestamp_valid('2024-02-29T12:30:45+00:00'),'GitHub backoff accepts a valid leap-day ISO timestamp');
    $assert(!cms_github_api_backoff_timestamp_valid('2023-02-29T12:30:45+00:00'),'GitHub backoff rejects an invalid leap-day timestamp');
    $assert(!cms_github_api_backoff_timestamp_valid('2024-02-30T12:30:45+00:00'),'GitHub backoff rejects impossible calendar dates');
    $assert(!cms_github_api_backoff_timestamp_valid('2024-01-01T12:30:45'),'GitHub backoff requires an explicit timezone offset');
    $assert(!cms_github_api_backoff_timestamp_valid('yesterday'),'GitHub backoff rejects relative date strings');
    $assert(!cms_github_api_backoff_timestamp_valid(['2024-01-01T00:00:00+00:00']),'GitHub backoff rejects non-string timestamp values');
    $assert(cms_github_api_backoff_retry_after_valid(0,$retryNow),'GitHub backoff accepts a cleared retry timestamp');
    $assert(cms_github_api_backoff_retry_after_valid($retryNow-86400,$retryNow),'GitHub backoff accepts expired retry timestamps so normal requests resume after the wait ends');
    $assert(cms_github_api_backoff_retry_after_valid($retryNow+86400,$retryNow),'GitHub backoff accepts the maximum one-day retry timestamp');
    $assert(!cms_github_api_backoff_retry_after_valid($retryNow+86401,$retryNow),'GitHub backoff rejects retry timestamps beyond the one-day safety cap');
    $assert(!cms_github_api_backoff_retry_after_valid(-1,$retryNow),'GitHub backoff rejects negative retry timestamps');
    $assert(!cms_github_api_backoff_retry_after_valid((string)($retryNow+60),$retryNow),'GitHub backoff rejects stringified retry timestamps');

    $assert(str_contains($githubSource,'توکن GitHub هنگام بررسی مخزن تغییر کرده است')&&str_contains($githubSource,'توکن GitHub هنگام بررسی اتصال تغییر کرده است'),'GitHub connection and repository checks refuse to persist results after token rotation');
    $assert(str_contains($githubSource,'تنظیمات اتصال GitHub هنگام تأیید مخزن تغییر کرده است')&&str_contains($githubSource,'hash_equals($token, $currentToken)'),'GitHub repository verification refuses to mark stale credentials or repository settings as verified');
    $assert(str_contains($githubSource,'JSON_THROW_ON_ERROR) . "\\n";'),'GitHub configuration writer appends a real newline rather than literal backslash characters');
    $keyStart=strpos($githubSource,'function cms_github_key(): string');
    $keyEnd=strpos($githubSource,'function cms_github_encrypt_token(',max(0,(int)$keyStart));
    $keySource=is_int($keyStart)&&is_int($keyEnd)?substr($githubSource,$keyStart,$keyEnd-$keyStart):'';
    $assert(str_contains($keySource,'github-key.lock')&&str_contains($keySource,'flock($lock, LOCK_EX)')&&str_contains($keySource,'fopen($path, \'x+b\')'),'GitHub encryption key creation and reads are serialized by a private exclusive lock');
    $assert(str_contains($keySource,'$afterWrite[\'size\'] !== 32')&&str_contains($keySource,'$entryAfter[\'size\'] !== 32')&&str_contains($keySource,'@fileperms($path)')&&str_contains($keySource,'$entry[\'ino\'] === (int) $identity[\'ino\']'),'GitHub encryption key creation and reads verify exact size, file identity and private permissions');
    $assert(str_contains($keySource,'$permissionEntry = @lstat($path)')&&str_contains($keySource,'$permissionEntry[\'ino\'] !== (int) $opened[\'ino\']')&&str_contains($keySource,'$permissionEntry[\'size\'] !== 32'),'Existing GitHub encryption key identity and size are rechecked after permission changes');
    $assert(str_contains($githubSource,'$directoryBefore = @lstat($directory)')&&str_contains($githubSource,'$directoryAfter = @lstat($directory)')&&str_contains($githubSource,'$directoryAfter[\'ino\'] !== (int) $directoryBefore[\'ino\']')&&str_contains($githubSource,'fileperms($directory)') ,'GitHub private integration storage verifies directory identity and 0700 permissions after chmod');
    $assert(str_contains($githubSource,'stream_get_contents($handle, 16385)')&&str_contains($githubSource,'خواندن پایدار تنظیمات GitHub تأیید نشد'),'GitHub configuration reads are bounded and verify stable file identity');
    $assert(str_contains($githubSource,'($config[\'schema\'] ?? null) !== 1')&&str_contains($githubSource,'!is_array($config[\'token\'])')&&str_contains($githubSource,'!is_string($config[\'account\'])')&&str_contains($githubSource,'فیلدهای اتصال GitHub در تنظیمات معتبر نیستند.'),'GitHub configuration rejects malformed token containers and account fields instead of treating them as disconnected');
    $assert(str_contains($githubSource,'$temporary = $directory . DIRECTORY_SEPARATOR . \'.github-config-\'')&&str_contains($githubSource,'تأیید فایل موقت تنظیمات GitHub ناموفق بود.')&&str_contains($githubSource,'مجوز فایل نهایی تنظیمات GitHub تأیید نشد'),'GitHub configuration writes verify exclusive temporary file identity, size and private permissions');
    $configWriteStart=strpos($githubSource,'function cms_github_config_write(array $config): void');
    $configWriteEnd=strpos($githubSource,'function cms_github_config_update(',max(0,(int)$configWriteStart));
    $configWriteSource=is_int($configWriteStart)&&is_int($configWriteEnd)?substr($githubSource,$configWriteStart,$configWriteEnd-$configWriteStart):'';
    $assert(str_contains($configWriteSource,'$permissionFinal[\'dev\']')&&str_contains($configWriteSource,'$permissionFinal[\'ino\']')&&str_contains($configWriteSource,'clearstatcache(true, $path)')&&str_contains($configWriteSource,'fileperms($path)'),'GitHub config writer rechecks final file identity and private mode after chmod');
    $assert(str_contains($githubSource,'function cms_github_config_write(array $config): void')&&str_contains($githubSource,'ساختار تنظیمات اتصال GitHub برای ذخیره معتبر نیست.')&&str_contains($githubSource,'cms_github_decrypt_token($config[\'token\'])'),'GitHub configuration writer validates schema, account and encrypted token before writing');
    $assert(substr_count($githubSource,'[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*')===3,'GitHub account validation rejects leading, trailing and consecutive hyphens');
    $assert(substr_count($githubSource,'$afterPermission = @lstat($lockPath)')===3&&substr_count($githubSource,'$handleAfterPermission = @fstat($lock)')===3&&str_contains($githubSource,'هویت یا مجوز نهایی قفل تنظیمات GitHub تأیید نشد.')&&str_contains($githubSource,'هویت یا مجوز نهایی قفل وضعیت محدودیت GitHub تأیید نشد.')&&str_contains($githubSource,'هویت یا مجوز نهایی قفل کلید GitHub تأیید نشد.'),'All GitHub lock files revalidate path and handle identity after chmod');
    $assert(str_contains($githubSource,'function cms_github_config_update(callable $mutator): array')&&str_contains($githubSource,'github-config.lock')&&str_contains($githubSource,'cms_github_config_update(static function (array $config)'),'GitHub configuration mutations use a shared exclusive lock and re-read current state');
    $decryptStart=strpos($githubSource,'function cms_github_decrypt_token(array $box): string');
    $decryptEnd=strpos($githubSource,'function cms_github_config_path(',max(0,(int)$decryptStart));
    $decryptSource=is_int($decryptStart)&&is_int($decryptEnd)?substr($githubSource,$decryptStart,$decryptEnd-$decryptStart):'';
    $assert(str_contains($decryptSource,'!is_string($box[\'iv\'])')&&str_contains($decryptSource,'base64_encode($iv) !== $box[\'iv\']')&&str_contains($decryptSource,'base64_encode($tag) !== $box[\'tag\']')&&str_contains($decryptSource,'base64_encode($cipher) !== $box[\'value\']'),'GitHub encrypted token rejects wrong field types and non-canonical base64');
    $assert(str_contains($decryptSource,'strlen($cipher) < 20')&&str_contains($decryptSource,'strlen($cipher) > 4096')&&str_contains($decryptSource,'strlen($plain) < 20')&&str_contains($decryptSource,'preg_match(\'/[\\\\x00-\\\\x20\\\\x7f]/\', $plain)'),'GitHub decrypted token enforces bounded length and rejects control characters');
    $encryptStart=strpos($githubSource,'function cms_github_encrypt_token(string $token): array');
    $encryptEnd=strpos($githubSource,'function cms_github_decrypt_token(',max(0,(int)$encryptStart));
    $encryptSource=is_int($encryptStart)&&is_int($encryptEnd)?substr($githubSource,$encryptStart,$encryptEnd-$encryptStart):'';
    $assert(str_contains($encryptSource,'strlen($token) < 20')&&str_contains($encryptSource,'strlen($token) > 4096')&&str_contains($encryptSource,'preg_match(\'/[\\\\x00-\\\\x20\\\\x7f]/\', $token)'),'GitHub encryption rejects tokens that the strict decryptor would refuse');
    $assert(is_string($githubSource)&&str_contains($githubSource,'class CmsGitHubNotFoundException extends RuntimeException')&&str_contains($githubSource,'$exception instanceof CmsGitHubNotFoundException'),'GitHub missing-file handling uses a typed 404 exception rather than matching error text');
    $remoteReadStart=strpos($orderSource,'function cms_order_chatgpt_github_read_if_exists(');
    $remoteReadEnd=strpos($orderSource,'function cms_order_chatgpt_github_read(',max(0,(int)$remoteReadStart));
    $remoteReadBlock=is_int($remoteReadStart)&&is_int($remoteReadEnd)?substr($orderSource,$remoteReadStart,$remoteReadEnd-$remoteReadStart):'';
    $assert(str_contains($remoteReadBlock,'if ($response === []) return null;')&&str_contains($orderSource,'cms_order_chatgpt_github_read_if_exists((string) $package[\'order_path\'])')&&!str_contains($submitSource,'منبع در GitHub پیدا نشد.'),'central publisher distinguishes a genuine missing remote order from GitHub transport or content errors');
    $optionalListStart=is_string($libSource)?strpos($libSource,'function google_reports_github_list_optional(string $path): array {'):false;
    $optionalListEnd=is_string($libSource)?strpos($libSource,'function google_reports_github_request',max(0,(int)$optionalListStart)):false;
    $optionalListSource=is_int($optionalListStart)&&is_int($optionalListEnd)?substr($libSource,$optionalListStart,$optionalListEnd-$optionalListStart):'';
    $assert(str_contains($optionalListSource,'catch(CmsGitHubNotFoundException)')&&!str_contains($optionalListSource,'getMessage()')&&!str_contains($optionalListSource,"str_contains("),'optional Google Reports GitHub listings suppress only typed 404 responses, not unrelated errors');
    $jsonWriteStart=is_string($libSource)?strpos($libSource,'function google_reports_json_write(string $path, array $value): void {'):false;
    $jsonWriteEnd=is_string($libSource)?strpos($libSource,'function google_reports_open_private_lock',max(0,(int)$jsonWriteStart)):false;
    $jsonWriteSource=is_int($jsonWriteStart)&&is_int($jsonWriteEnd)?substr($libSource,$jsonWriteStart,$jsonWriteEnd-$jsonWriteStart):'';
    $assert(str_contains($jsonWriteSource,'$secured=@lstat($path)')&&str_contains($jsonWriteSource,'($secured[\'dev\']??null)!==($tempStat[\'dev\']??null)')&&str_contains($jsonWriteSource,'($secured[\'ino\']??null)!==($tempStat[\'ino\']??null)')&&str_contains($jsonWriteSource,'$permissions=@fileperms($path)')&&str_contains($jsonWriteSource,'(($permissions&0777)!==0600)'),'Google Reports JSON writer verifies final file identity, size and private permissions after chmod');
    $googleSource=file_get_contents(dirname(__DIR__).'/google.php');
    $configSaveStart=is_string($libSource)?strpos($libSource,'function google_reports_config_save(array $input): array {'):false;
    $configSaveEnd=is_string($libSource)?strpos($libSource,'function google_reports_jalali_date_from_gregorian',max(0,(int)$configSaveStart)):false;
    $assert(is_int($configSaveStart)&&is_int($configSaveEnd)&&str_contains(substr($libSource,$configSaveStart,$configSaveEnd-$configSaveStart),'google_reports_open_private_lock(google_reports_root().\'/config.lock\')'),'Google Reports settings saves use the shared private config lock');
    $configUpdateStart=is_string($libSource)?strpos($libSource,'function google_reports_config_update(callable $mutator): array {'):false;
    $configUpdateEnd=is_string($libSource)?strpos($libSource,'function google_reports_config_save_unlocked',max(0,(int)$configUpdateStart)):false;
    $configUpdateSource=is_int($configUpdateStart)&&is_int($configUpdateEnd)?substr($libSource,$configUpdateStart,$configUpdateEnd-$configUpdateStart):'';
    $assert(str_contains($configUpdateSource,'google_reports_config_migrate_legacy_unlocked($current)')&&strpos($configUpdateSource,'google_reports_config_migrate_legacy_unlocked($current)')<strpos($configUpdateSource,'$updated=$mutator($current)'),'locked config updates migrate legacy GitHub credentials before removing obsolete fields');
    $tokenSaveStart=is_string($googleSource)?strpos($googleSource,'function google_reports_store_tokens(array $tokens): void {'):false;
    $tokenSaveEnd=is_string($googleSource)?strpos($googleSource,'function google_reports_access_token',max(0,(int)$tokenSaveStart)):false;
    $assert(is_int($tokenSaveStart)&&is_int($tokenSaveEnd)&&str_contains(substr($googleSource,$tokenSaveStart,$tokenSaveEnd-$tokenSaveStart),'google_reports_open_private_lock(google_reports_root().\'/config.lock\')'),'OAuth token writes use the same private config lock as settings saves');
    $adminSource=file_get_contents(dirname(__DIR__).'/admin.php');
    $assert(is_string($adminSource)&&str_contains($adminSource,'google_reports_display_number($value)')&&str_contains($adminSource,'google_reports_round_display_decimals'),'Google Reports UI uses shared integer formatting and normalizes narrative decimals');
    $runButtonCss=file_get_contents(dirname(__DIR__).'/style.css');
    $assert(is_string($runButtonCss)&&str_contains($runButtonCss,'.gr-run-report>span:last-child{display:block;width:100%;text-align:center}')&&str_contains($runButtonCss,'.gr-run-report.is-loading{min-width:154px')&&str_contains($runButtonCss,'animation:grReportButtonSpin .7s linear infinite'),'report action label stays centered and the loading spinner gets additional balanced button width');
    $scheduleCardPosition=is_string($adminSource)?strpos($adminSource,'class="gr-card gr-wide gr-schedule-card"'):false;
    $assert(is_string($adminSource)&&!str_contains($adminSource,'اتصال و دسترسی گوگل')&&!str_contains($adminSource,'رفتن به تنظیمات اتصال‌ها')&&is_int($scheduleCardPosition)&&str_contains(substr($adminSource,$scheduleCardPosition,700),'زمان‌بندی تحلیل'),'Google Reports settings omit the duplicate Google connections card and render schedule settings full-width');
    $scheduleCssSource=file_get_contents(dirname(__DIR__).'/style.css');
    $assert(is_string($scheduleCssSource)&&str_contains($scheduleCssSource,'.google-reports .gr-schedule-card{grid-column:1/-1')&&str_contains($scheduleCssSource,'grid-template-columns:repeat(3,minmax(0,1fr))')&&str_contains($scheduleCssSource,'@media(max-width:760px)'),'schedule settings use a full-width responsive three-column desktop layout and a single-column mobile layout');
    $assert(str_contains((string)$adminSource,'gr-report-heading-copy')&&str_contains((string)$adminSource,'بازه زمانی این گزارش')&&str_contains((string)$adminSource,'$formatReportDate($latestSnapshot[\'period\'][\'start_date\']??\'\')')&&str_contains((string)$adminSource,'$formatReportDate($latestSnapshot[\'period\'][\'end_date\']??\'\')'),'archived report date range is displayed in a Persian month-name heading');
    $assert(str_contains((string)$adminSource,'class="gr-report-section-title"')&&str_contains((string)$adminSource,'<a class="gr-back-archive" href=')&&!str_contains((string)$adminSource,'gr-archive-detail-head')&&!str_contains((string)$adminSource,'gr-report-period')&&!str_contains((string)$adminSource,'<h4>سیستم‌عامل‌ها</h4>'),'archived report places the back link in the Analytics heading and removes redundant bars and OS heading');

    $assert(is_string($adminSource)&&str_contains($adminSource,'$formatReportHtml=static function')&&str_contains($adminSource,"'<h3>'.cms_escape(trim(\$match[1])).'</h3>'")&&str_contains($adminSource,'$formatReportHtml((string)($latestAnalysis[\'analysis\'][\'overview\']??\'\'))'),'AI narrative Markdown headings are rendered as semantic H3 elements instead of visible hash prefixes');
    $styleSource=file_get_contents(dirname(__DIR__).'/style.css');
    $assert(is_string($libSource)&&str_contains($libSource,'دقیقاً سه تکه محتوایی')&&str_contains($libSource,'دو زیربخش تحلیلی مستقل'),'Google Reports overview contract requires a summary and two independent dynamic analysis subsections');
    $schemaSource=file_get_contents(dirname(__DIR__).'/delivery.schema.json');
    $assert(is_string($schemaSource)&&str_contains($schemaSource,'"overview_title"')&&str_contains($adminSource,"\$latestAnalysis['analysis']['overview_title']??'نگاه کلی'"),'Google Reports overview card title is optional, dynamic and safely falls back to the default label');
    $assert(is_string($orderSource)&&str_contains($orderSource,'exactly three distinct content blocks')&&str_contains($orderSource,'Examples such as')&&!str_contains($orderSource,'choose freely whether to use continuous prose'),'new ChatGPT orders receive the explicit three-block layout rule instead of the old optional-subsection rule');
    $assert(is_string($styleSource)&&str_contains($styleSource,'.gr-analysis-content .seo-ai-result h3')&&str_contains($styleSource,'border-bottom:1px solid #eceef0')&&str_contains($styleSource,'text-align:right'),'Google Reports dynamic subsection headings use purple styling, subtle dividers and RTL alignment');
    $assert(is_string($adminSource)&&str_contains($adminSource,'foreach($analysisActions as $actionIndex=>$action)'),'all validated Google Reports actions are rendered without an arbitrary four-item cutoff');
    $settingsSource=file_get_contents(dirname(__DIR__,3).'/admin/settings.php');
    $assert(is_string($adminSource)&&str_contains($adminSource,'if(($showTransientReport||$archiveReportSelected)&&$latestRequest)'), 'opening an archived snapshot also loads its saved analysis and chart artifacts');
    $assert(is_string($libSource)&&str_contains($libSource,"'order_id' => \$readableOrderId")&&str_contains($libSource,"'internal_order_id' => \$orderId"), 'Google Reports history keeps the readable slot ID separate from the immutable internal order ID for private artifact ownership');
    $assert(is_string($adminSource)&&substr_count($adminSource,'google_reports_config_update(static function')>=3,'Google Reports admin property selection, discovery and disconnect updates use locked config mutation');
    $assert(is_string($adminSource)&&!preg_match('/google_reports_json_write\\(\$path,\$configData\\)|google_reports_json_write\\(\$p,\$stored\\)|google_reports_json_write\\(\$path,\$stored\\)|google_reports_json_write\\(\$p,\$c\\)/',$adminSource),'Google Reports admin actions do not directly overwrite config from stale read snapshots');
    $disconnectStart=is_string($adminSource)?strpos($adminSource,"}elseif(\$action==='disconnect_google'){"):false;
    $disconnectEnd=is_string($adminSource)?strpos($adminSource,"}elseif(\$action==='collect_ga4_report'){",max(0,(int)$disconnectStart)):false;
    $disconnectHandler=is_int($disconnectStart)&&is_int($disconnectEnd)?substr($adminSource,$disconnectStart,$disconnectEnd-$disconnectStart):'';
    $assert(!str_contains($disconnectHandler,"\$_POST['confirm_disconnect']")&&is_string($settingsSource)&&str_contains($settingsSource,'name="action" value="disconnect_google"')&&!str_contains($settingsSource,'onsubmit="return confirm(')&&!str_contains($settingsSource,'name="confirm_disconnect" value="1"'),'Google disconnect uses the central settings form directly without a redundant confirmation checkbox or inline JavaScript');
    $oauthCallbackStart=is_string($googleSource)?strpos($googleSource,'function google_reports_oauth_callback(string $code,string $state): void {'):false;
    $disconnectGoogleStart=is_string($googleSource)?strpos($googleSource,'function google_reports_disconnect(): void {'):false;
    $accessTokenStart=is_string($googleSource)?strpos($googleSource,'function google_reports_access_token(): string {'):false;
    $assert(is_int($oauthCallbackStart)&&is_int($disconnectGoogleStart)&&is_int($accessTokenStart)&&str_contains(substr($googleSource,$oauthCallbackStart,$disconnectGoogleStart-$oauthCallbackStart),"'/token-refresh.lock'")&&str_contains(substr($googleSource,$disconnectGoogleStart,strpos($googleSource,'function google_reports_discover_ga4_properties', $disconnectGoogleStart)-$disconnectGoogleStart),"'/token-refresh.lock'")&&str_contains(substr($googleSource,$disconnectGoogleStart,strpos($googleSource,'function google_reports_discover_ga4_properties', $disconnectGoogleStart)-$disconnectGoogleStart),'unset($_SESSION[\'google_reports_oauth_state\']'),'Google OAuth callback and disconnect serialize token writes and invalidate pending browser authorization');
    $callbackSource=is_int($oauthCallbackStart)&&is_int($disconnectGoogleStart)?substr($googleSource,$oauthCallbackStart,$disconnectGoogleStart-$oauthCallbackStart):'';
    $assert(strpos($callbackSource,'flock($lock,LOCK_UN)')<strpos($callbackSource,'google_reports_configure_sources()'),'OAuth callback releases token lifecycle lock before source discovery to avoid nested refresh deadlocks');
    $assert(str_contains($disconnectHandler,'google_reports_disconnect()'),'Google disconnect delegates token removal to the serialized lifecycle handler');
    $sourceStart=is_string($googleSource)?strpos($googleSource,'function google_reports_configure_sources(): void {'):false;
    $sourceEnd=is_string($googleSource)?strpos($googleSource,'function google_reports_run_ga4',max(0,(int)$sourceStart)):false;
    $assert(is_int($sourceStart)&&is_int($sourceEnd)&&str_contains(substr($googleSource,$sourceStart,$sourceEnd-$sourceStart),'google_reports_config_update(')&&!str_contains(substr($googleSource,$sourceStart,$sourceEnd-$sourceStart),'google_reports_json_write('),'Google source discovery merges its state under the shared config lock');
    $sourceDiscovery=is_int($sourceStart)&&is_int($sourceEnd)?substr($googleSource,$sourceStart,$sourceEnd-$sourceStart):'';
    $assert(str_contains($sourceDiscovery,'$latest[\'selected_ga4_property\']')&&str_contains($sourceDiscovery,'$selectionStillValid')&&str_contains($sourceDiscovery,'count($ga4Properties)===1'),'GA4 discovery reconciles the latest selected property instead of a stale snapshot');
    $assert(str_contains($sourceDiscovery,'$sameGscConfiguration')&&str_contains($sourceDiscovery,'$lookupSiteUrl')&&str_contains($sourceDiscovery,'$lookupPropertyType'),'Search Console discovery ignores results when site settings changed during the request');
    $assert(str_contains($sourceDiscovery,'$sameGoogleConnection')&&str_contains($sourceDiscovery,'$lookupClientId')&&str_contains($sourceDiscovery,'$lookupConnectedAt'),'Google discovery ignores results from credentials changed while requests were in flight');
    $workerSource=file_get_contents(dirname(__DIR__).'/worker.php');
    $scheduleUpdateStart=is_string($libSource)?strpos($libSource,'function google_reports_schedule_update(callable $mutator): array {'):false;
    $scheduleSaveStart=is_string($libSource)?strpos($libSource,'function google_reports_schedule_save(array $input): array {'):false;
    $scheduleSaveEnd=is_string($libSource)?strpos($libSource,'function google_reports_remote_order_directory',max(0,(int)$scheduleSaveStart)):false;
    $scheduleSaveSource=is_int($scheduleSaveStart)&&is_int($scheduleSaveEnd)?substr($libSource,$scheduleSaveStart,$scheduleSaveEnd-$scheduleSaveStart):'';
    $assert(is_int($scheduleUpdateStart)&&str_contains($scheduleSaveSource,'google_reports_schedule_update('),'Google Reports schedule settings are saved under a shared schedule lock');
    $scheduleUpdateEnd=is_string($libSource)?strpos($libSource,'function google_reports_schedule_save',max(0,(int)$scheduleUpdateStart)):false;
    $scheduleUpdateSource=is_int($scheduleUpdateStart)&&is_int($scheduleUpdateEnd)?substr($libSource,$scheduleUpdateStart,$scheduleUpdateEnd-$scheduleUpdateStart):'';
    $assert(str_contains($libSource,'function google_reports_schedule_validate_candidate(array $schedule): array {')&&str_contains($scheduleUpdateSource,'google_reports_schedule_validate_candidate($updated)'),'all schedule mutations are validated before the JSON state is persisted');
    $scheduleValidatorStart=strpos($libSource,'function google_reports_schedule_validate_candidate(');
    $scheduleValidatorEnd=strpos($libSource,'function google_reports_schedule_update',max(0,(int)$scheduleValidatorStart));
    $scheduleValidatorSource=is_int($scheduleValidatorStart)&&is_int($scheduleValidatorEnd)?substr($libSource,$scheduleValidatorStart,$scheduleValidatorEnd-$scheduleValidatorStart):'';
    $assert(str_contains($scheduleValidatorSource,'array_diff(array_keys($schedule),$allowed)')&&str_contains($scheduleValidatorSource,'last_request_id')&&str_contains($scheduleValidatorSource,'google_reports_schedule_timestamp_is_valid($schedule[$field])'),'schedule mutations reject unknown fields and validate timestamps, request IDs and error class values');
    $assert(is_string($workerSource)&&str_contains($workerSource,'google_reports_schedule_update(static function')&&substr_count($workerSource,'google_reports_json_write(google_reports_schedule_path()')===0,'Worker schedule completion and retry updates use the same locked read-modify-write path');
    $finalizeStart=is_string($workerSource)?strpos($workerSource,'function google_reports_worker_finalize_schedule('):false;
    $finalizeEnd=is_string($workerSource)?strpos($workerSource,'function google_reports_worker_process',max(0,(int)$finalizeStart)):false;
    $finalizeSource=is_int($finalizeStart)&&is_int($finalizeEnd)?substr($workerSource,$finalizeStart,$finalizeEnd-$finalizeStart):'';
    $assert(!str_contains($finalizeSource,'$schedule')&&str_contains($finalizeSource,'google_reports_schedule_update('),'worker finalization reads the latest schedule under lock and accepts no stale schedule snapshot');
    $assert(substr_count((string)$workerSource,'$currentSchedule=google_reports_schedule();')===2,'worker rechecks the latest schedule before retrying stale pending packages');
    $assert(str_contains((string)$workerSource,'// Re-read after pending-package recovery')&&str_contains((string)$workerSource,'$schedule=google_reports_schedule();'),'worker rechecks the latest schedule immediately before collecting a new report');
    $collectPosition=strpos((string)$workerSource,"$"."snapshot=google_reports_collect_snapshot('scheduled');");
    $postCollectSchedulePosition=is_int($collectPosition)?strpos((string)$workerSource,"$"."schedule=google_reports_schedule();",$collectPosition):false;
    $submitPosition=is_int($collectPosition)?strpos((string)$workerSource,"$"."package=google_reports_create_analysis_package",$collectPosition):false;
    $assert(is_int($collectPosition)&&is_int($postCollectSchedulePosition)&&is_int($submitPosition)&&$collectPosition<$postCollectSchedulePosition&&$postCollectSchedulePosition<$submitPosition&&str_contains(substr((string)$workerSource,$postCollectSchedulePosition,$submitPosition-$postCollectSchedulePosition),'google_reports_next_due($schedule)'),'worker rechecks that schedule remains due after collection and before remote analysis submission');
    $migrationStart=is_string($libSource)?strpos($libSource,'function google_reports_config(): array {'):false;
    $migrationEnd=is_string($libSource)?strpos($libSource,'function google_reports_config_update',max(0,(int)$migrationStart)):false;
    $migrationSource=is_int($migrationStart)&&is_int($migrationEnd)?substr($libSource,$migrationStart,$migrationEnd-$migrationStart):'';
    $assert(str_contains($migrationSource,'google_reports_open_private_lock(google_reports_root().\'/config.lock\')')&&str_contains($migrationSource,'Re-read after acquiring the lock')&&str_contains($migrationSource,'google_reports_config_migrate_legacy_unlocked($config)'),'legacy config migration re-reads and writes under the shared config lock');
    $assert(str_contains($libSource,'function google_reports_config_migrate_legacy_unlocked(array $config): array {')&&str_contains($libSource,'google_reports_config_migrate_legacy_unlocked($legacyConfig)'),'settings save migrates legacy config without recursively acquiring its lock');
    $legacyMigrationStart=strpos($libSource,'function google_reports_config_migrate_legacy_unlocked(');
    $legacyMigrationEnd=strpos($libSource,'function google_reports_config(): array',max(0,(int)$legacyMigrationStart));
    $legacyMigrationSource=is_int($legacyMigrationStart)&&is_int($legacyMigrationEnd)?substr($libSource,$legacyMigrationStart,$legacyMigrationEnd-$legacyMigrationStart):'';
    $assert(str_contains($legacyMigrationSource,"unset($"."config['github_token'], $"."config['repository'], $"."config['branch'])")&&!str_contains($legacyMigrationSource,'cms_github_config_write('),'Google Reports legacy migration discards obsolete repository copies and never writes a stale central GitHub config snapshot');
    $_SESSION=[];
    google_reports_storage_bootstrap();
    $firstRoot=google_reports_root();
    if(PHP_OS_FAMILY!=='Windows'){
        foreach([$firstRoot,$firstRoot.'/snapshots',$firstRoot.'/requests',$firstRoot.'/history',$firstRoot.'/queue',$firstRoot.'/oauth',CMS_PRIVATE_PATH.'/modules'] as $privateDirectory){
            $assert(is_dir($privateDirectory)&&(fileperms($privateDirectory)&0777)===0700,'Google Reports private storage directories enforce 0700 permissions');
        }
    }
    $assert($firstRoot===google_reports_base_root(),'all site data uses one shared private module root');
    $siteRemoteRoot='sites/'.CMS_SITE_ID.'/order-chatgpt';
    $assert(cms_order_chatgpt_remote_root()===$siteRemoteRoot,'central GitHub workspace root is derived from the immutable active site UUID');
    $assert(google_reports_remote_order_directory()===$siteRemoteRoot.'/google_reports/orders','Google Reports orders use a site-isolated GitHub directory');
    $assert(google_reports_remote_delivery_directory()===$siteRemoteRoot.'/google_reports/deliveries','Google Reports deliveries use a site-isolated GitHub directory');
    $assert(cms_order_chatgpt_remote_directory('google_reports','shared')===$siteRemoteRoot.'/google_reports/shared','Google Reports shared indexes and archives use the same site-isolated namespace');
    $throws(static fn()=>cms_order_chatgpt_github_read_if_exists('sites/9b6c4f03-5e8d-4a0c-9f34-8d7e6c5b4a32/order-chatgpt/google_reports/orders/google-reports-1.json'),'central order reader rejects another site UUID before any GitHub request');
    $throws(static fn()=>cms_github_api_request('akampackwp-ops/site','main','GET','sites/{site_id}/order-chatgpt/google_reports/orders/google-reports-1.json'),'central GitHub API rejects the former shared cross-site order namespace');
    $assert(!is_dir($firstRoot.'/users'),'module does not create per-user storage directories');
    cms_order_chatgpt_storage_bootstrap();
    $assert(is_dir(cms_order_chatgpt_private_root().'/orders')&&is_dir(cms_order_chatgpt_private_root().'/deliveries')&&is_dir(cms_order_chatgpt_private_root().'/artifacts'),'central orders, deliveries and artifacts use private local storage');
    $centralDeliveryDirectory=cms_order_chatgpt_private_root().'/deliveries/google_reports';
    if(!is_dir($centralDeliveryDirectory)&&!@mkdir($centralDeliveryDirectory,0700,true))throw new RuntimeException('test delivery directory could not be created');
    $centralDeliveryFile=$centralDeliveryDirectory.'/inventory-test.json';
    file_put_contents($centralDeliveryFile,"{}\\n");
    $centralDeliveryFiles=google_reports_json_files($centralDeliveryDirectory);
    $assert(count($centralDeliveryFiles)===1&&basename($centralDeliveryFiles[0])==='inventory-test.json','central delivery inventory returns regular JSON files');
    if(function_exists('symlink')&&@symlink($centralDeliveryFile,$centralDeliveryDirectory.'/inventory-link.json')){
        $throws(static fn()=>google_reports_json_files($centralDeliveryDirectory),'central delivery inventory rejects symbolic links');
        @unlink($centralDeliveryDirectory.'/inventory-link.json');
    }
    @unlink($centralDeliveryFile);
    $googleSource=file_get_contents(dirname(__DIR__).'/google.php');
    $assert(is_string($googleSource)&&preg_match('/function google_reports_access_token\(\): string \{[\s\S]*?\$lock=google_reports_open_private_lock\(\$lockPath\)/',$googleSource)===1,'OAuth token refresh uses the shared hardened private-lock helper');
    $librarySource=file_get_contents(dirname(__DIR__).'/lib.php');
    $assert(is_string($librarySource)&&preg_match('/function google_reports_sync_deliveries\\(\\): array \\{\\s*\$lock=google_reports_open_private_lock\\(/',$librarySource)===1,'delivery synchronization uses the shared hardened private-lock helper');
    $inventoryFile=$firstRoot.'/requests/inventory-test.json';
    google_reports_json_write($inventoryFile,['schema'=>1,'request_id'=>'inventory-test']);
    $inventoryFiles=google_reports_json_files($firstRoot.'/requests');
    $assert(in_array('inventory-test.json',array_map('basename',$inventoryFiles),true),'private JSON inventory returns regular JSON files');
    if(function_exists('symlink')&&@symlink($inventoryFile,$firstRoot.'/requests/inventory-link.json')){
        $throws(static fn()=>google_reports_json_files($firstRoot.'/requests'),'private JSON inventory rejects symbolic links instead of silently skipping them');
        @unlink($firstRoot.'/requests/inventory-link.json');
    }
    @unlink($inventoryFile);
    $lockHandle=google_reports_open_private_lock($firstRoot.'/queue/private.lock');
    $assert(is_resource($lockHandle)&&flock($lockHandle,LOCK_EX|LOCK_NB),'private lock helper creates and exclusively locks a regular private file');
    flock($lockHandle,LOCK_UN);fclose($lockHandle);
    if(function_exists('symlink')&&@symlink($firstRoot.'/queue/private.lock',$firstRoot.'/queue/lock-link')){
        $throws(static fn()=>google_reports_open_private_lock($firstRoot.'/queue/lock-link'),'private lock helper rejects symbolic links');
        @unlink($firstRoot.'/queue/lock-link');
    }
    $oauthState=bin2hex(random_bytes(32));
    $oauthVerifier=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
    google_reports_oauth_transaction_store($oauthState,$oauthVerifier);
    $assert(google_reports_oauth_transaction_consume($oauthState)===$oauthVerifier,'OAuth state is consumed once without CMS-user ownership');
    $throws(static fn()=>google_reports_oauth_transaction_consume($oauthState),'OAuth state cannot be replayed');

    $sample=['schema'=>1,'value'=>'گزارش آزمایشی','rows'=>[1,2]];
    $path=$firstRoot.'/snapshots/test.json';
    google_reports_json_write($path,$sample);
    $assert(google_reports_json_read($path)===$sample,'private JSON round trip');
    $oversizedPath=$firstRoot.'/snapshots/oversized.json';
    file_put_contents($oversizedPath,str_repeat('x',GOOGLE_REPORTS_MAX_JSON_BYTES+1));
    $throws(static fn()=>google_reports_json_read($oversizedPath),'private JSON reader rejects oversized files before decoding');
    @unlink($oversizedPath);
    if(function_exists('symlink')&&@symlink($path,$firstRoot.'/snapshots/link.json')){
        $throws(static fn()=>google_reports_json_read($firstRoot.'/snapshots/link.json'),'private JSON reader rejects symbolic links');
        @unlink($firstRoot.'/snapshots/link.json');
    }

    google_reports_json_write($path,['schema'=>1,'value'=>'نسخه جایگزین']);
    $assert(google_reports_json_read($path)===['schema'=>1,'value'=>'نسخه جایگزین'],'atomic JSON replacement preserves the complete new document');
    $assert((glob($firstRoot.'/snapshots/.test.json.tmp.*')?:[])===[],'atomic JSON replacement leaves no temporary files behind');
    $invalidTarget=$firstRoot.'/snapshots/invalid-target.json';
    if(function_exists('symlink')&&@symlink($path,$invalidTarget)){
        $throws(static fn()=>google_reports_json_write($invalidTarget,['blocked'=>true]),'atomic JSON writer refuses a symbolic-link destination');
        @unlink($invalidTarget);
    }
    $throws(static fn()=>google_reports_json_write($firstRoot.'/snapshots/too-large.json',['payload'=>str_repeat('x',GOOGLE_REPORTS_MAX_JSON_BYTES)]),'atomic JSON writer enforces the serialized byte limit');
    $assert((glob($firstRoot.'/snapshots/.test.json.tmp.*')?:[])===[],'atomic JSON writer removes only its owned temporary files after successful replacement');

    if(PHP_OS_FAMILY!=='Windows')$assert((fileperms($path)&0777)===0600,'private JSON files retain restrictive 0600 permissions');

    @unlink($path);
    $snapshotIds=[];
    for($index=0;$index<7;$index++){
        $snapshotId='snap-20261219-'.sprintf('%06d',$index).'-'.str_pad(dechex($index+1),6,'0',STR_PAD_LEFT);
        $snapshotIds[]=$snapshotId;
        $snapshotFile=$firstRoot.'/snapshots/'.$snapshotId.'.json';
        google_reports_json_write($snapshotFile,['module'=>'google_reports','snapshot_id'=>$snapshotId,'created_at'=>gmdate(DATE_ATOM,time()-6+$index),'site'=>['url'=>'example.com'],'period'=>['start_date'=>'2026-12-01','end_date'=>'2026-12-18'],'data'=>[]]);
        touch($snapshotFile,time()-6+$index);
    }
    $pendingSnapshotId=$snapshotIds[0];
    $pendingRequest=['request_id'=>'gr-20261219-121212-abcdef12','snapshot_id'=>$pendingSnapshotId,'status'=>'sent','imported'=>false,'created_at'=>gmdate(DATE_ATOM)];
    google_reports_json_write($firstRoot.'/requests/'.$pendingRequest['request_id'].'.json',$pendingRequest);
    $recentArchive=google_reports_snapshot_archive(5);
    $assert(count($recentArchive)===5,'report archive exposes exactly the five most recent snapshots');
    $assert(is_file($firstRoot.'/snapshots/'.$pendingSnapshotId.'.json'),'older snapshot is retained privately while an analysis order still depends on it');
    $assert(!in_array($pendingSnapshotId,array_column($recentArchive,'snapshot_id'),true),'pending older snapshot is not shown in the five-report archive');
    $pendingRequest['imported']=true;
    google_reports_json_write($firstRoot.'/requests/'.$pendingRequest['request_id'].'.json',$pendingRequest);
    google_reports_snapshot_archive(5);
    $assert(!is_file($firstRoot.'/snapshots/'.$pendingSnapshotId.'.json'),'older snapshot is deleted after its analysis order is imported');
    $invalidSnapshotId='invalid-retained';
    $invalidSnapshotPath=$firstRoot.'/snapshots/'.$invalidSnapshotId.'.json';
    google_reports_json_write($invalidSnapshotPath,['module'=>'unexpected','snapshot_id'=>$invalidSnapshotId]);
    $archiveWithInvalidSnapshot=google_reports_snapshot_archive(5);
    $archiveWithInvalidIds=array_column($archiveWithInvalidSnapshot,'snapshot_id');
    $assert(!in_array($invalidSnapshotId,$archiveWithInvalidIds,true)&&is_file($invalidSnapshotPath)
        &&count($archiveWithInvalidSnapshot)===5,
        'a malformed snapshot is logged and skipped without blocking valid reports or deleting the damaged source file');
    @unlink($invalidSnapshotPath);


    $secret='google-module-secret-'.bin2hex(random_bytes(8));
    $box=google_reports_encrypt($secret);
    $assert(google_reports_decrypt($box)===$secret,'AES-GCM secret round trip');
    $keyPath=$firstRoot.'/secret.key';
    $keyStat=@lstat($keyPath);
    $assert(is_array($keyStat)&&(($keyStat['mode']&0170000)===0100000)&&($keyStat['size']??null)===32&&!is_link($keyPath),'encryption key is a regular non-symlink file containing exactly 32 bytes');
    if(PHP_OS_FAMILY!=='Windows')$assert((fileperms($keyPath)&0777)===0600,'encryption key retains restrictive 0600 permissions');

    $tls=google_reports_curl_tls_options();
    $assert(($tls[CURLOPT_SSL_VERIFYPEER]??false)===true,'TLS peer verification remains enabled');
    $assert(($tls[CURLOPT_SSL_VERIFYHOST]??0)===2,'TLS hostname verification remains enabled');
    $assert(google_reports_http_multi([], '')===[],'empty concurrent Google request batches return an empty result');
    $assert(google_reports_extract_page_title('<html><head><title>عنوان اصلی</title><meta property="og:title" content="عنوان شبکه"></head></html>')==='عنوان اصلی','page title extraction prefers the document title');
    $assert(google_reports_extract_page_title('<html><head><meta content="عنوان شبکه" property="og:title"></head></html>')==='عنوان شبکه','page title extraction supports Open Graph title metadata');
    $assert(google_reports_extract_page_title('<html><head><meta name="twitter:title" content="عنوان توییتر"></head></html>')==='عنوان توییتر','page title extraction supports Twitter title metadata');
    $assert(google_reports_extract_page_title("<html><head><meta property='og:title' content='عنوان تک‌نقل‌قول'></head></html>")==='عنوان تک‌نقل‌قول','page title extraction supports single-quoted metadata attributes');
    $assert(google_reports_extract_page_title('<html><body><h1>عنوان تیتر</h1></body></html>')==='','page title extraction does not mislabel H1 as document title');
    $headingMap=[];
    $assert(google_reports_fetch_page_titles([], 'sc-domain:example.com', $headingMap)===[]&&$headingMap===[],'empty page enrichment returns without network requests');
    $multiGuard=google_reports_http_multi(['invalid'=>['url'=>'https://not-google.example.com/','method'=>'GET']], '');
    $assert(isset($multiGuard['invalid']['_error']),'concurrent Google requests reject non-Google hosts before network access');
    $assert(google_reports_gsc_permission_allows_read('siteOwner')&&google_reports_gsc_permission_allows_read('siteFullUser'),'Search Console owner and full-user permissions are accepted');
    $assert(!google_reports_gsc_permission_allows_read('siteRestrictedUser')&&!google_reports_gsc_permission_allows_read('siteUnverifiedUser'),'restricted and unverified Search Console access are rejected');

    google_reports_json_write(google_reports_schedule_path(),['enabled'=>false,'report_days'=>45]);
    $legacySchedule=google_reports_schedule();
    $assert($legacySchedule['interval_days']===30&&$legacySchedule['report_days']===45&&$legacySchedule['last_run_at']===''&&$legacySchedule['next_run_at']==='','partial legacy schedules inherit safe defaults without losing valid settings');
    $badStoredSchedule=$legacySchedule;$badStoredSchedule['next_run_at']='2026-02-31T08:00:00+03:30';
    google_reports_json_write(google_reports_schedule_path(),$badStoredSchedule);
    $throws(static fn()=>google_reports_schedule(),'invalid persisted schedule timestamps are rejected before worker execution');
    $unknownStoredSchedule=$legacySchedule;$unknownStoredSchedule['unrecognized_legacy_flag']=true;
    google_reports_json_write(google_reports_schedule_path(),$unknownStoredSchedule);
    $throws(static fn()=>google_reports_schedule(),'unknown persisted schedule fields are rejected on read, not deferred until the next update');

    google_reports_json_write(google_reports_schedule_path(),['enabled'=>false,'report_days'=>45]);
    $futureJalali='1406/01/01';
    $schedule=google_reports_schedule_save(['enabled'=>'1','interval_days'=>'14','start_date'=>$futureJalali]);
    $assert($schedule['interval_days']===14,'automatic collection interval saved');
    $assert($schedule['report_days']===60,'report period is independent and defaults to 60 days');
    $requestSchema=json_decode((string)file_get_contents(dirname(__DIR__).'/analysis-request.schema.json'),true,64,JSON_THROW_ON_ERROR);
    $assert(isset($requestSchema['properties']['brand_reference']['properties']['entrypoint']) && isset($requestSchema['properties']['task']['properties']['brand_reference']['properties']['entrypoint']), 'Google Reports schema accepts central brand reference at root and inside task');
    $assert(in_array('site_id',$requestSchema['required']??[],true)&&($requestSchema['properties']['site_id']['pattern']??'')==='^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$','analysis request schema requires a UUIDv4 site owner');
    $assert(($requestSchema['properties']['order_id']['pattern']??'')==='^(google-reports-[1-5]|gr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8})$' && ($requestSchema['properties']['internal_order_id']['pattern']??'')==='^gr-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$', 'Google Reports schema distinguishes readable request IDs from unique internal order IDs');
    $daysSchema=$requestSchema['properties']['period']['properties']['days']??[];
    $assert(($daysSchema['minimum']??null)===1&&($daysSchema['maximum']??null)===90,'analysis request schema accepts configured 1–90 day periods');
    foreach(['ga4','gsc'] as $sourceName)$assert(in_array('skipped',$requestSchema['properties']['data']['properties'][$sourceName]['properties']['status']['enum']??[],true),'analysis request schema supports skipped '.$sourceName.' source');
    $contractPackage=google_reports_analysis_package_build(['site'=>[],'period'=>['days'=>14],'data'=>['ga4'=>['status'=>'ok'],'gsc'=>['status'=>'skipped']]],'google-reports-1','manual');
    $assert(($contractPackage['period']['days']??0)===14&&($contractPackage['data']['gsc']['status']??'')==='skipped','analysis package preserves custom report period and skipped source status');
    $throws(static fn()=>google_reports_analysis_package_build(['site'=>[],'period'=>[],'data'=>[]],'google-reports-1','unexpected'),'analysis package rejects unsupported trigger values');
    $assert(!array_key_exists('timezone',$schedule),'schedule timezone is fixed by module policy');
    $assert(google_reports_next_due($schedule)===false,'scheduled report waits until start date');
    $throws(static fn()=>google_reports_schedule_save(['enabled'=>'1','interval_days'=>'0','start_date'=>$futureJalali]),'zero-day interval rejected');
    $throws(static fn()=>google_reports_schedule_save(['enabled'=>'1','interval_days'=>'7','report_days'=>'0','start_date'=>$futureJalali]),'zero-day report period rejected');
    $throws(static fn()=>google_reports_schedule_save(['enabled'=>'1','interval_days'=>'7','start_date'=>'1406/99/99']),'invalid Jalali date rejected');

    $centralRepositorySettings=cms_github_repository_settings();
    $assert(($centralRepositorySettings['repository']??'')==='akampackwp-ops/site'&&($centralRepositorySettings['branch']??'')==='main','all modules use the fixed central GitHub repository and main branch');
    $assert(!array_key_exists('repository',google_reports_config())&&!array_key_exists('branch',google_reports_config()),'Google Reports does not retain module-specific GitHub destination settings');
    clearstatcache(true,google_reports_config_path());
    $configStatBefore=@lstat(google_reports_config_path());
    google_reports_config();
    clearstatcache(true,google_reports_config_path());
    $configStatAfter=@lstat(google_reports_config_path());
    if(is_array($configStatBefore)&&is_array($configStatAfter)&&PHP_OS_FAMILY!=='Windows'){
        $assert(($configStatBefore['dev']??null)===($configStatAfter['dev']??null)&&($configStatBefore['ino']??null)===($configStatAfter['ino']??null),'reading a current Google Reports config does not atomically rewrite the file');
    }
    $storedConfig=google_reports_json_read(google_reports_config_path());
    $assert(!isset($storedConfig['github_token'])&&!isset($storedConfig['repository'])&&!isset($storedConfig['branch']),'module does not store GitHub credentials or destination settings');
    $storedConfig['oauth_client_id']='123456789-test.apps.googleusercontent.com';
    $storedConfig['ga4_properties']=[['id'=>'123456789','display_name'=>'Test property']];
    $storedConfig['selected_ga4_property']='123456789';
    google_reports_json_write(google_reports_config_path(),$storedConfig);
    $centralBeforeLegacySave=cms_github_repository_settings();
    google_reports_config_save(['repository'=>'owner/repository','branch'=>'legacy-branch']);
    $preservedConfig=google_reports_json_read(google_reports_config_path());
    $centralAfterLegacySave=cms_github_repository_settings();
    $assert(!empty($preservedConfig['ga4_properties'])&&($preservedConfig['selected_ga4_property']??'')==='123456789','saving unrelated settings preserves discovered GA4 properties');
    $assert($centralAfterLegacySave===$centralBeforeLegacySave&&!array_key_exists('repository',$preservedConfig)&&!array_key_exists('branch',$preservedConfig),'legacy module repository inputs cannot change the fixed central GitHub destination');
    

    $throws(static fn()=>google_reports_github_request('GET','sites/{site_id}/order-chatgpt/google_reports/orders/../escape.json'),'ChatGPT workspace path traversal rejected before network request');
    $throws(static fn()=>cms_order_chatgpt_remote_directory('../bad','orders'),'invalid module names are rejected by the shared order service');
    $throws(static fn()=>cms_order_chatgpt_artifact_path('google_reports','google-reports-1','../escape.png'),'artifact path traversal is rejected');
    $throws(static fn()=>google_reports_github_request('DELETE','.kaveh/orders/google_reports/example.json'),'unsupported GitHub HTTP method rejected');
    $createStart=is_string($libSource)?strpos($libSource,'function google_reports_create_analysis_package(array $snapshot,string $trigger=\'manual\'):array {'):false;
    $createEnd=is_string($libSource)?strpos($libSource,'function google_reports_retry_analysis_package',max(0,(int)$createStart)):false;
    $createSource=is_int($createStart)&&is_int($createEnd)?substr($libSource,$createStart,$createEnd-$createStart):'';
    $assert(str_contains($createSource,'google_reports_open_private_lock($root.')&&str_contains($createSource,'/snapshot-')&&str_contains($createSource,'LOCK_EX|LOCK_NB'),'analysis order creation serializes requests by snapshot ID');
    $assert(str_contains($createSource,"'/request-slots.lock'")&&str_contains($createSource,"'/request-'.\$requestId.'.lock'")&&str_contains($createSource,'$slotLockHeld')&&str_contains($createSource,'$requestLockHeld'),'analysis order creation serializes reusable slot allocation and holds the request lock through submission');
    $assert(str_contains($createSource,"'order_id'=>\$requestId")&&str_contains($createSource,"'internal_order_id'=>\$id")&&str_contains($createSource,"\$package['internal_order_id']=\$id")&&!str_contains($createSource,"\$package['order_id']=\$id"),'new Google Reports requests use the filename stem as request_id and order_id while keeping the technical ID separate');
    $assert(str_contains($createSource,'foreach(array_merge(google_reports_requests(),google_reports_history()) as $existing)')&&str_contains($createSource,'$existing[\'snapshot_id\']')&&str_contains($createSource,'$snapshotId'),'analysis order creation rechecks existing snapshot requests while holding its lock');
    $assert(str_contains($createSource,'$snapshotPath=$root.\'/snapshots/\'.$snapshotId.\'.json\'')&&str_contains($createSource,'google_reports_json_read($snapshotPath)')&&str_contains($createSource,'$snapshot=$storedSnapshot'),'analysis package creation validates and reloads the durable snapshot while holding its per-snapshot lock');
    $archiveStart=is_string($libSource)?strpos($libSource,'function google_reports_snapshot_archive(int $limit=5): array {'):false;
    $archiveEnd=is_string($libSource)?strpos($libSource,'function google_reports_delivery_is_valid',max(0,(int)$archiveStart)):false;
    $archiveSource=is_int($archiveStart)&&is_int($archiveEnd)?substr($libSource,$archiveStart,$archiveEnd-$archiveStart):'';
    $assert(str_contains($archiveSource,'($request[\'imported\']??false)!==true')&&str_contains($archiveSource,"'/snapshot-'")&&str_contains($archiveSource,'LOCK_EX|LOCK_NB')&&str_contains($archiveSource,'$stillReferenced'),'snapshot pruning preserves unimported request dependencies and coordinates with package creation under the same lock');
    $assert(str_contains((string)$workerSource,'$pending[\'retry_started_at\']??$pending[\'created_at\']??\'\''),'worker stale-send recovery measures from the most recent retry start');
    $assert(substr_count((string)$workerSource,"elseif(\$existingStatus!=='sent')")===2&&substr_count((string)$workerSource,"if(\$requestId==='')")===3&&str_contains((string)$workerSource,"ارسال مجدد فقط برای درخواست ناموفق یا ارسال نیمه‌تمام مجاز است"),'manual recovery accepts known sent orders while retry actions reject already-sent or unknown states');
    $assert(str_contains((string)$libSource,"\$requestInternalId !== \$centralId")&&str_contains((string)$libSource,"'internal_order_id' => \$orderId")&&str_contains((string)$libSource,"\$readableOrderId=(string)(\$local['request_id']??'')"),'Google Reports status and delivery sync map technical IDs separately from filename-based public IDs');
    $assert(in_array('sync_analysis_status', ['collect_ga4_report','collect_gsc_report','collect_report','collect_and_send','send_analysis_order','retry_request','sync_analysis_status'],true)&&str_contains((string)$libSource,"\$allowedActions=['collect_ga4_report','collect_gsc_report','collect_report','collect_and_send','send_analysis_order','retry_request','sync_analysis_status']"),'manual job queue explicitly permits status synchronization');
    $assert(str_contains((string)$libSource,"'synchronizing'=>'در حال بررسی وضعیت سفارش‌ها و دریافت تحویل‌ها'")&&str_contains((string)$libSource,"'synchronized'=>'وضعیت سفارش‌ها و تحویل‌ها همگام‌سازی شد'"),'status synchronization exposes dedicated progress and terminal stages');
    $assert(str_contains((string)$libSource,"\$isSync=(string)(\$job['action']??'')==='sync_analysis_status'")&&str_contains((string)$libSource,"\$job['stage']=\$isCollection?'collecting':(\$isSync?'synchronizing':'submitting')"),'queue claim starts synchronization jobs in their dedicated stage');
    $assert(str_contains((string)$workerSource,"if(\$action==='sync_analysis_status')")&&str_contains((string)$workerSource,"google_reports_sync_deliveries()")&&str_contains((string)$workerSource,"google_reports_manual_job_finish(\$jobId,'completed','synchronized')"),'Google Reports worker executes queued status synchronization and records completion');
    $assert(str_contains((string)$adminSource,"google_reports_manual_job_create('sync_analysis_status'")&&!str_contains((string)$adminSource,"elseif(\$action==='sync_analysis_status'){\n            \$sync=google_reports_sync_deliveries();"),'admin status synchronization is queued rather than executed inside the HTTP request');
    $throws(static fn()=>google_reports_retry_analysis_package('../bad'),'invalid retry request identifier rejected');
    $retryStart=is_string($libSource)?strpos($libSource,'function google_reports_retry_analysis_package(string $id):array {'):false;
    $retryEnd=is_string($libSource)?strpos($libSource,'function google_reports_json_files',max(0,(int)$retryStart)):false;
    $retrySource=is_int($retryStart)&&is_int($retryEnd)?substr($libSource,$retryStart,$retryEnd-$retryStart):'';
    $assert(str_contains($retrySource,"google_reports_open_private_lock(\$root.'/request-'")&&str_contains($retrySource,'LOCK_EX|LOCK_NB'),'Google Reports retry is protected by a per-request exclusive lock');
    $assert(str_contains($retrySource,"\$request['internal_order_id']??\$request['order_id']??''")&&str_contains($retrySource,"'internal_order_id'=>\$orderId")&&str_contains($retrySource,"'order_id'=>\$id"),'retry submission preserves readable order ID and passes technical internal ID separately');
    $assert(str_contains($retrySource,"google_reports_open_private_lock(\$root.'/snapshot-'")&&str_contains($retrySource,'flock($snapshotLock,LOCK_UN)'),'Google Reports retry holds the shared per-snapshot lock through remote submission to prevent archive pruning races');
    $assert(str_contains($retrySource,"\$request['status']='sending'")&&str_contains($retrySource,"\$request['retry_started_at']")&&str_contains($retrySource,'$retryCount>=3'),'retry claim is persisted before remote submission and enforces a three-attempt cap');
    $assert(str_contains($retrySource,"\$request['status']='send_failed'")&&str_contains($retrySource,"\$request['status']='queued'")&&str_contains($libSource,'function google_reports_update_order_transport('),'Google Reports retry returns to the local queue and central publication records the final transport state');
    $assert(!str_contains($createSource,'google_reports_sync_deliveries()')&&!str_contains($createSource,'cms_order_chatgpt_archive_remote_file(')&&str_contains($createSource,"\$request['status']='queued'")&&str_contains($createSource,'cms_order_chatgpt_submit(\'google_reports\''),'Google Reports creation only stores a local queued request; remote sync and slot archival are deferred to the GitHub dashboard');
    $assert(str_contains($retrySource,"\$request['status']='queued'")&&str_contains($libSource,'google_reports_update_order_transport'),'Google Reports retry marks the request queued until the central publisher confirms GitHub acceptance');

    google_reports_config_save(['oauth_client_id'=>'123456789-oldclient.apps.googleusercontent.com','oauth_client_secret'=>'old-secret']);
    google_reports_config_save(['oauth_client_id'=>'123456789-oldclient.apps.googleusercontent.com']);
    $assert(google_reports_config()['oauth_client_secret']==='old-secret','leaving the OAuth secret field blank preserves the encrypted saved secret');
    $rawConfig=google_reports_json_read(google_reports_config_path());
    $assert(($rawConfig['oauth_client_secret']['value']??'')!==base64_encode('old-secret')&&google_reports_config()['oauth_client_secret']==='old-secret','OAuth client secret is encrypted at rest and decrypted only in server memory');
    $rawConfig['refresh_token']=google_reports_encrypt('old-refresh');
    $rawConfig['access_token']=google_reports_encrypt('old-access');
    $rawConfig['selected_ga4_property']='123456789';
    google_reports_json_write(google_reports_config_path(),$rawConfig);
    google_reports_config_save(['oauth_client_id'=>'987654321-newclient.apps.googleusercontent.com']);
    $rotated=google_reports_json_read(google_reports_config_path());
    $assert(empty($rotated['refresh_token'])&&empty($rotated['access_token'])&&empty($rotated['selected_ga4_property']),'changing OAuth client ID clears stale tokens and selections');
    google_reports_config_save(['site_url'=>'example.com']);
    $siteConfig=google_reports_json_read(google_reports_config_path());
    $siteConfig['selected_gsc_site']='https://example.com/';
    google_reports_json_write(google_reports_config_path(),$siteConfig);
    google_reports_config_save(['site_url'=>'https://example.com/']);
    $sameSiteConfig=google_reports_json_read(google_reports_config_path());
    $assert(($sameSiteConfig['selected_gsc_site']??'')==='https://example.com/','equivalent normalized site URL preserves the selected Search Console property');
    google_reports_config_save(['site_url'=>'another.example']);
    $siteChanged=google_reports_json_read(google_reports_config_path());
    $assert(empty($siteChanged['selected_gsc_site']),'changing the configured site clears the old Search Console property');

    $delivery=['schema_version'=>1,'site_id'=>CMS_SITE_ID,'module'=>'google_reports','package_type'=>'analysis_delivery','request_id'=>'google-reports-1','site'=>[],'period'=>[],'analysis'=>['overview'=>'خلاصه معتبر','findings'=>[['title'=>'یافته','interpretation'=>'توضیح مبتنی بر داده']],'actions'=>[['title'=>'اقدام','priority'=>'high','reason'=>'شاهد داده‌ای']]],'actions'=>[['title'=>'اقدام','priority'=>'high','reason'=>'شاهد داده‌ای']]];
    $assert(google_reports_delivery_is_valid($delivery,'google-reports-1.json'),'valid analysis delivery accepted');
    $missingSiteDelivery=$delivery;unset($missingSiteDelivery['site_id']);$assert(!google_reports_delivery_is_valid($missingSiteDelivery,'google-reports-1.json'),'Google Reports delivery rejects a missing site owner');
    $crossSiteDelivery=$delivery;$crossSiteDelivery['site_id']='9b6c4f03-5e8d-4a0c-9f34-8d7e6c5b4a32';$assert(!google_reports_delivery_is_valid($crossSiteDelivery,'google-reports-1.json'),'Google Reports delivery rejects a different site owner');
    $assert(!google_reports_delivery_is_valid($delivery,'different-file.json'),'delivery filename must match request ID');
    $badDelivery=$delivery;$badDelivery['analysis']['actions'][0]['priority']='urgent';
    $assert(!google_reports_delivery_is_valid($badDelivery,'google-reports-1.json'),'invalid action priority rejected');
    $extraDelivery=$delivery;$extraDelivery['unexpected']='field';
    $assert(!google_reports_delivery_is_valid($extraDelivery,'google-reports-1.json'),'unknown top-level delivery fields are rejected');
    $unicodeOverviewDelivery=$delivery;$unicodeOverviewDelivery['analysis']['overview']=str_repeat('ا',6001);
    $assert(google_reports_delivery_is_valid($unicodeOverviewDelivery,'google-reports-1.json'),'delivery text maxLength follows Unicode code points rather than UTF-8 byte length');
    $overlongUnicodeOverviewDelivery=$delivery;$overlongUnicodeOverviewDelivery['analysis']['overview']=str_repeat('ا',12001);
    $assert(!google_reports_delivery_is_valid($overlongUnicodeOverviewDelivery,'google-reports-1.json'),'delivery rejects text exceeding the schema Unicode code-point limit');
    $badDateDelivery=$delivery;$badDateDelivery['created_at']='yesterday';
    $assert(!google_reports_delivery_is_valid($badDateDelivery,'google-reports-1.json'),'invalid delivery timestamp is rejected');
    $badEvidenceDelivery=$delivery;$badEvidenceDelivery['evidence']='not-an-array';
    $assert(!google_reports_delivery_is_valid($badEvidenceDelivery,'google-reports-1.json'),'invalid evidence collection is rejected');
    $upperExtensionDelivery=$delivery;$upperExtensionDelivery['artifacts']=[['name'=>'report.PNG','mime_type'=>'image/png','content_base64'=>base64_encode('not an image')]];
    $assert(!google_reports_delivery_is_valid($upperExtensionDelivery,'google-reports-1.json'),'delivery artifact filename extension case matches the case-sensitive JSON schema');
    $badArtifactDelivery=$delivery;$badArtifactDelivery['artifacts']=[['name'=>'report.png','mime_type'=>'image/png','content_base64'=>base64_encode('not an image')]];
    $assert(!google_reports_delivery_is_valid($badArtifactDelivery,'google-reports-1.json'),'delivery artifacts must contain a real image matching the declared MIME and extension');
    $extraArtifactDelivery=$delivery;$extraArtifactDelivery['artifacts']=[['name'=>'report.png','mime_type'=>'image/png','content_base64'=>base64_encode('not an image'),'unexpected'=>'value']];
    $assert(!google_reports_delivery_is_valid($extraArtifactDelivery,'google-reports-1.json'),'delivery artifacts reject fields not allowed by the JSON schema');
    $nullSourceDelivery=$delivery;$nullSourceDelivery['analysis']['findings'][0]['source']=null;
    $assert(!google_reports_delivery_is_valid($nullSourceDelivery,'google-reports-1.json'),'delivery rejects null optional finding source declared as enum');
    $invalidDateDelivery=$delivery;$invalidDateDelivery['created_at']='2026-02-31T12:00:00Z';
    $assert(!google_reports_delivery_is_valid($invalidDateDelivery,'google-reports-1.json'),'delivery rejects impossible calendar dates in optional date-time');
    $validFractionalDateDelivery=$delivery;$validFractionalDateDelivery['created_at']='2024-02-29T12:00:00.123Z';
    $assert(google_reports_delivery_is_valid($validFractionalDateDelivery,'google-reports-1.json'),'delivery accepts valid leap-day timestamp with fractional seconds');
    $nullCreatedAtDelivery=$delivery;$nullCreatedAtDelivery['created_at']=null;
    $assert(!google_reports_delivery_is_valid($nullCreatedAtDelivery,'google-reports-1.json'),'delivery rejects null optional date-time field');
    $listAnalysisDelivery=$delivery;$listAnalysisDelivery['analysis']=['bad-list'];
    $assert(!google_reports_delivery_is_valid($listAnalysisDelivery,'google-reports-1.json'),'delivery rejects list-shaped analysis object');
    $listFindingDelivery=$delivery;$listFindingDelivery['analysis']['findings']=[['bad-list']];
    $assert(!google_reports_delivery_is_valid($listFindingDelivery,'google-reports-1.json'),'delivery rejects list-shaped finding object');
    $listAnalysisActionDelivery=$delivery;$listAnalysisActionDelivery['analysis']['actions']=[['bad-list']];
    $assert(!google_reports_delivery_is_valid($listAnalysisActionDelivery,'google-reports-1.json'),'delivery rejects list-shaped analysis action object');
    $topLevelExtraActionDelivery=$delivery;$topLevelExtraActionDelivery['actions'][0]['expected_effect']=['schema-allows-extra-property'];
    $assert(google_reports_delivery_is_valid($topLevelExtraActionDelivery,'google-reports-1.json'),'top-level action additional properties follow the permissive JSON schema');
    $nestedExtraActionDelivery=$delivery;$nestedExtraActionDelivery['analysis']['actions'][0]['expected_effect']=['must-be-string'];
    $assert(!google_reports_delivery_is_valid($nestedExtraActionDelivery,'google-reports-1.json'),'analysis action declared optional fields remain strings');
    $listActionDelivery=$delivery;$listActionDelivery['actions']=[['bad-list']];
    $assert(!google_reports_delivery_is_valid($listActionDelivery,'google-reports-1.json'),'delivery rejects list-shaped top-level action object');
    $listSiteDelivery=$delivery;$listSiteDelivery['site']=['not-an-object'];
    $assert(!google_reports_delivery_is_valid($listSiteDelivery,'google-reports-1.json'),'delivery rejects list-shaped site metadata');
    $listPeriodDelivery=$delivery;$listPeriodDelivery['period']=['not-an-object'];
    $assert(!google_reports_delivery_is_valid($listPeriodDelivery,'google-reports-1.json'),'delivery rejects list-shaped period metadata');
    $listEvidenceItemDelivery=$delivery;$listEvidenceItemDelivery['evidence']=[['not-an-object']];
    $assert(!google_reports_delivery_is_valid($listEvidenceItemDelivery,'google-reports-1.json'),'delivery rejects list-shaped evidence objects');
    $nullEvidenceDelivery=$delivery;$nullEvidenceDelivery['evidence']=null;
    $assert(!google_reports_delivery_is_valid($nullEvidenceDelivery,'google-reports-1.json'),'delivery rejects null optional evidence array');
    $nullArtifactsDelivery=$delivery;$nullArtifactsDelivery['artifacts']=null;
    $assert(!google_reports_delivery_is_valid($nullArtifactsDelivery,'google-reports-1.json'),'delivery rejects null optional artifacts array');
    $badMetricDelivery=$delivery;$badMetricDelivery['analysis']['findings'][0]['metric']=['not','a','string'];
    $assert(!google_reports_delivery_is_valid($badMetricDelivery,'google-reports-1.json'),'delivery rejects a non-string optional finding metric');
    $badFindingEvidenceDelivery=$delivery;$badFindingEvidenceDelivery['analysis']['findings'][0]['evidence']=['valid',['invalid']];
    $assert(!google_reports_delivery_is_valid($badFindingEvidenceDelivery,'google-reports-1.json'),'delivery rejects non-string finding evidence items');
    $badActionOwnerDelivery=$delivery;$badActionOwnerDelivery['analysis']['actions'][0]['owner']=['invalid'];
    $assert(!google_reports_delivery_is_valid($badActionOwnerDelivery,'google-reports-1.json'),'delivery rejects non-string optional action owner');
    $deliveryValidatorStart=strpos($libSource,'function google_reports_delivery_is_valid(');
    $deliveryValidatorEnd=strpos($libSource,'function google_reports_mark_order_needs_revision',max(0,(int)$deliveryValidatorStart));
    $deliveryValidatorSource=is_int($deliveryValidatorStart)&&is_int($deliveryValidatorEnd)?substr($libSource,$deliveryValidatorStart,$deliveryValidatorEnd-$deliveryValidatorStart):'';
    $assert(str_contains($deliveryValidatorSource,"array_key_exists('metric',\$finding)")&&str_contains($deliveryValidatorSource,"array_key_exists('evidence',\$finding)")&&str_contains($deliveryValidatorSource,"array_key_exists('owner',\$action)"),'delivery validator checks optional typed fields declared in the JSON schema');
    $deliverySyncStart=strpos($libSource,'function google_reports_sync_deliveries_unlocked(');
    $deliverySyncEnd=strpos($libSource,'function google_reports_sync_deliveries()',max(0,(int)$deliverySyncStart));
    $deliverySyncSource=is_int($deliverySyncStart)&&is_int($deliverySyncEnd)?substr($libSource,$deliverySyncStart,$deliverySyncEnd-$deliverySyncStart):'';
    $assert(str_contains($deliverySyncSource,"cms_order_chatgpt_save_artifacts('google_reports', \$orderId, \$delivery)")&&str_contains($deliverySyncSource,"['artifacts' => \$artifactMetadata]")&&str_contains($deliverySyncSource,"'artifacts' => \$artifactMetadata"),'new delivery image artifacts are stored privately and their metadata is persisted for report rendering');

    $deliveryValidatorStart=strpos($libSource,'function google_reports_delivery_is_valid(');
    $deliveryValidatorEnd=strpos($libSource,'function google_reports_mark_order_needs_revision',max(0,(int)$deliveryValidatorStart));
    $deliveryValidatorSource=is_int($deliveryValidatorStart)&&is_int($deliveryValidatorEnd)?substr($libSource,$deliveryValidatorStart,$deliveryValidatorEnd-$deliveryValidatorStart):'';
    $assert(str_contains($deliveryValidatorSource,'strlen($binary)>131072')&&str_contains($deliveryValidatorSource,'$artifactTotalBytes>393216')&&str_contains($deliveryValidatorSource,'$width>10000')&&str_contains($deliveryValidatorSource,'($width*$height)>20000000')&&str_contains($deliveryValidatorSource,'$artifactNames[$normalizedArtifactName]'),'delivery image validation matches central storage byte, aggregate, dimension and duplicate-name limits');


    $throws(static fn()=>google_reports_collect_snapshot('manual'),'collection requires selected GA4 and Search Console properties');
    $throws(static fn()=>google_reports_assert_gsc_analytics_available(0,8),'Search Console cannot be marked successful when every analytics query fails');
    google_reports_assert_gsc_analytics_available(1,8);
    $assert(true,'Search Console accepts partial analytics results when at least one query succeeds');
    $warningList=google_reports_snapshot_warnings([
        'ga4'=>['reports'=>['daily'=>['_error'=>'timeout'],'pages'=>['_meta'=>['truncated'=>true]]]],
        'gsc'=>['reports'=>['queries'=>['_error'=>'permission'],'sitemaps'=>['errors'=>['unavailable'],'truncated'=>true],'indexing'=>['errors'=>[['url'=>'https://example.com/']]]]]
    ]);
    $assert(count($warningList)>=5,'partial report failures and truncation are retained as warnings');

    $disabled=google_reports_schedule_save(['enabled'=>'0','interval_days'=>'14','start_date'=>$futureJalali]);
    $assert(empty($disabled['enabled']),'explicit OFF switch persists disabled schedule state');
    $assert(google_reports_next_due($disabled)===false,'disabled schedule never becomes due');
    $reEnabled=google_reports_schedule_save(['enabled'=>'1','interval_days'=>'14','start_date'=>$futureJalali]);
    $assert(!empty($reEnabled['enabled']),'explicit ON switch re-enables automatic collection');

    $contentStudioSource=file_get_contents(dirname(__DIR__,2).'/content_studio/lib.php');
    $seoPackageSource=file_get_contents(dirname(__DIR__,3).'/seo/package_service.php');
    $contentStudioSchema=file_get_contents(dirname(__DIR__,2).'/content_studio/order.schema.json');
    $assert(is_string($contentStudioSource)&&str_contains($contentStudioSource,"cms_seo_report_get_safe()")&&str_contains($contentStudioSource,"'google_reports_context'=>\$googleReportsContext")&&str_contains($contentStudioSource,'reports[0] و snapshot_id آن جدیدترین گزارش')&&!str_contains($contentStudioSource,'google_reports_recent_context'),'Content Studio receives the persistent core SEO report without loading the optional Google Reports module');
    $assert(is_string($seoPackageSource)&&str_contains($seoPackageSource,"cms_seo_report_get_safe()")&&str_contains($seoPackageSource,"\$package['google_reports_context']")&&str_contains($seoPackageSource,'reports[0] جدیدترین گزارش'),'SEO packages consume the same persistent core-owned report and prioritize the newest report');
    $assert(is_string($contentStudioSchema)&&str_contains($contentStudioSchema,'"google_reports_context"')&&str_contains($orderSource,"modules/content_studio/order.schema.json"),'Content Studio order schema and ChatGPT reference list explicitly allow the shared Google Reports context');

$assert(str_contains($orderSource,'function cms_order_chatgpt_remote_record_belongs_to_site(array $record): bool')&&str_contains($orderSource,'cms_order_chatgpt_remote_record_belongs_to_site($remoteOrder)')&&str_contains($orderSource,'cms_order_chatgpt_remote_record_belongs_to_site($archivedOrder)'),'Google Reports remote completion and archive paths require exact site ownership');
    $assert(str_contains($libSource,'cms_seo_report_store($coreReport)')
        &&str_contains($libSource,'cms_seo_report_publish_to_github()')
        &&str_contains($libSource,'google_reports_recent_context(5)'),
        'successful Google delivery persists the latest-five report in core SEO and publishes it to the site GitHub path');
    $githubAdminSource=(string)file_get_contents(dirname(__DIR__,3).'/admin/github.php');
    $assert(str_contains($githubAdminSource,'cms_seo_report_pull_from_github()')
        &&str_contains($githubAdminSource,'گزارش مستقل سئو')
        &&str_contains($githubAdminSource,'$hasSeoReportUpdate'),
        'manual GitHub refresh imports the independent SEO report even when optional modules are absent');
    $seoAdminSource=(string)file_get_contents(dirname(__DIR__,3).'/admin/seo.php');
    $coreSeoSource=(string)file_get_contents(dirname(__DIR__,3).'/app/seo.php');
    $assert(str_contains($seoAdminSource,'cms_seo_report_get()')
        &&str_contains($seoAdminSource,'seo_keyword_analysis')
        &&str_contains($seoAdminSource,'seo-keyword-groups')
        &&str_contains($seoAdminSource,'عملکرد خوب')
        &&str_contains($seoAdminSource,'فرصت‌های مهم')
        &&!str_contains($seoAdminSource,'seo-google-table')
        &&str_contains($seoAdminSource,'query_rows_truncated')
        &&str_contains($seoAdminSource,"if (empty(\$googleReportsContext['available']))")
        &&str_contains($seoAdminSource,'google_reports_recent_context(5)')
        &&str_contains($seoAdminSource,'cms_seo_report_store($legacyGoogleReportsContext)')
        &&str_contains($coreSeoSource,'function cms_seo_report_store(array $report): array')
        &&str_contains($coreSeoSource,'function cms_seo_report_get(): array')
        &&str_contains($coreSeoSource,'function cms_seo_report_publish_to_github(): array')
        &&str_contains($coreSeoSource,'function cms_seo_report_pull_from_github(): array'),
        'SEO dashboard reads core storage and performs only a one-time migration from an existing optional Google Reports archive');
    echo 'Google Reports module tests passed ('.$checks." assertions).\n";
} finally {
    $remove($root);
}
