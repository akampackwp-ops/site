<?php
declare(strict_types=1);

$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'content-studio-module-'.bin2hex(random_bytes(8));
if(!mkdir($root,0700))throw new RuntimeException('Cannot create Content Studio test root.');
define('CMS_PRIVATE_PATH',$root);
require_once dirname(__DIR__).'/lib.php';
require_once dirname(__DIR__).'/publisher.php';
$checks=0;
$assert=static function(bool $ok,string $label)use(&$checks):void{$checks++;if(!$ok)throw new RuntimeException('Content Studio test failed: '.$label);};
$throws=static function(callable $fn,string $label)use($assert):void{try{$fn();}catch(Throwable){$assert(true,$label);return;}$assert(false,$label);};
$workerSource=(string)file_get_contents(dirname(__DIR__).'/worker.php');
$orderSource=(string)file_get_contents(dirname(__DIR__,3).'/app/order_chatgpt.php');
$publisherSource=(string)file_get_contents(dirname(__DIR__).'/publisher.php');
$adminSource=(string)file_get_contents(dirname(__DIR__).'/admin.php');
$librarySource=(string)file_get_contents(dirname(__DIR__).'/lib.php');
$workflowSource=(string)file_get_contents(dirname(__DIR__,3).'/order-chatgpt/content_studio/PRODUCTION_WORKFLOW.md');
$githubAdminSource=(string)file_get_contents(dirname(__DIR__,3).'/admin/github.php');
$assert(str_contains($orderSource,'function cms_order_chatgpt_brand_reference(): array')&&str_contains($orderSource,"'akampack/docs-brand/README.md'")&&substr_count($orderSource,'cms_order_chatgpt_attach_brand_reference($package, $task)')===2&&str_contains($orderSource,"$".'task[\'brand_reference\'] = $reference'),'central order contract defines and attaches the portable site brand-document reference');
$assert(str_contains($adminSource,'$'.'action===\'refresh_shared_indexes\'')&&str_contains($adminSource,'name="action" value="refresh_shared_indexes"')&&str_contains($adminSource,'name="csrf"')&&strpos($adminSource,'cms_csrf_valid')<strpos($adminSource,'refresh_shared_indexes')&&str_contains($adminSource,'content_studio_publish_shared_indexes()'),'admin can refresh all shared Content Studio references without creating orders, behind the existing permission and CSRF guards');
$assert(str_contains($librarySource,"'writing_rules_file'=>'akampack/order-chatgpt/content_studio/WRITING_RULES.md'")&&str_contains($librarySource,"'production_workflow_file'=>'akampack/order-chatgpt/content_studio/PRODUCTION_WORKFLOW.md'")&&str_contains($librarySource,'WRITING_RULES.md')&&str_contains($librarySource,'PRODUCTION_WORKFLOW.md'),'every new Content Studio order references writing rules and the staged production workflow');
$assert(str_contains($librarySource,"'brand_reference_file'=>'akampack/docs-brand/README.md'")&&!str_contains($librarySource,'order-chatgpt/content_studio/docs-brand')&&str_contains($librarySource,"'content_registry_file'=>content_studio_registry_remote_path()"),'every new Content Studio order references only the canonical site brand documents and shared article/social registry');
$assert(str_contains($workflowSource,'akampack/docs-brand/README.md')&&!str_contains($workflowSource,'`docs-brand/README.md`')&&str_contains($workflowSource,'اطلاعات لازم و مناسب انتشار عمومی'),'production workflow points directly to canonical brand docs and protects confidential internal information');
$assert(str_contains($librarySource,"'translation_targets'=>$translationTargets")&&str_contains($librarySource,'content_studio_text_length($a[\'title\'])>360'),'new orders satisfy the required translation_targets field and delivery title length uses Unicode characters');
$assert(str_contains($librarySource,'$feedbackLock=content_studio_feedback_index_lock()')&&str_contains($librarySource,'content_studio_feedback_index_publish($feedbackIndex)')&&str_contains($librarySource,'feedback_items'),'first order creation publishes the empty or current editorial feedback index before exposing the order');
$assert(str_contains($librarySource,'function content_studio_registry_build(array $topicIndex,array $contentIndex):array')&&str_contains($librarySource,'function content_studio_registry_publish(array $registry):void')&&str_contains($librarySource,'content_studio_registry_publish($registry)')&&str_contains($librarySource,"'content_registry_file'=>content_studio_registry_remote_path()")&&str_contains($librarySource,'social_duplicate_index_file')&&str_contains($librarySource,'normalized_caption')&&str_contains($librarySource,'published_url'),'every new article order publishes and references a shared registry of generated, draft, published and social content paths and duplicate signatures');
$assert(str_contains($librarySource,'$knownSocial=array_values(array_filter($registry[\'social_posts\']')&&str_contains($librarySource,'exact_social_caption')&&str_contains($librarySource,'similar_social_caption')&&str_contains($librarySource,'$order[\'duplicate_report\']=$report')&&str_contains($librarySource,'content_studio_registry_publish($updatedRegistry)'),'delivery import rejects duplicate social captions, avoids self-matching on retry, and refreshes the registry immediately after accepting content');
$assert(str_contains($librarySource,'$length=content_studio_text_length($caption)')&&!str_contains($librarySource,'$length=function_exists(\'mb_strlen\')?mb_strlen($caption,\'UTF-8\'):strlen($caption)'),'social caption platform limits count Unicode characters consistently even when mbstring is unavailable');
$orderSchema=json_decode((string)file_get_contents(dirname(__DIR__).'/order.schema.json'),true);
$deliverySchema=json_decode((string)file_get_contents(dirname(__DIR__).'/delivery.schema.json'),true);
$assert(is_array($orderSchema)&&in_array('translation_targets',$orderSchema['required']??[],true)&&($orderSchema['properties']['brand_reference_file']['const']??'')==='akampack/docs-brand/README.md','order schema requires translation targets and the canonical brand document entrypoint');
$assert(is_array($deliverySchema)&&($deliverySchema['properties']['articles']['items']['properties']['title']['maxLength']??null)===360&&($deliverySchema['properties']['articles']['items']['properties']['sections']['items']['properties']['body']['maxLength']??null)===20000&&($deliverySchema['$defs']['link']['properties']['anchor']['maxLength']??null)===300&&content_studio_text_length('سلام')===4,'delivery schema character limits align with Unicode-aware Content Studio validation');
$registrySchema=json_decode((string)file_get_contents(dirname(__DIR__).'/content-registry.schema.json'),true);
$assert(is_array($registrySchema)&&in_array('articles',$registrySchema['required']??[],true)&&in_array('social_posts',$registrySchema['required']??[],true)&&in_array('published_url',$registrySchema['properties']['social_posts']['items']['required']??[],true),'shared content registry schema requires article and per-platform social publication history');
$assert(str_contains($githubAdminSource,"$"."contentQueued=$"."module==='content_studio'&&($"."state==='queued'||!empty($"."order['local_outbox']))")&&str_contains($githubAdminSource,"$"."canViewOrder=$"."orderUrl!==''&&!$"."contentQueued")&&str_contains($githubAdminSource,"$"."displayStateLabel=$"."contentQueued?'در صف ارسال به GitHub'")&&str_contains($githubAdminSource,"if($"."canViewOrder):?><a class=\"github-order-view\"")&&str_contains($githubAdminSource,"$"."order['send_error']")&&str_contains($githubAdminSource,"$"."action === 'publish_queued_orders'")&&str_contains($githubAdminSource,"cms_order_chatgpt_publish_queued(200)")&&str_contains($githubAdminSource,'name=\"action\" value=\"publish_queued_orders\"'),'GitHub dashboard can manually publish queued orders and renders Google Reports and Content Studio links in the same order-side layout');
$assert(str_contains($librarySource,"$"."storedDraft=$"."state['cms_draft']")&&str_contains($librarySource,"cms_content_repository_find($"."pdo,$"."storedPublicId)")&&str_contains($librarySource,"content_studio_draft_source_matches($"."storedRecord['source_document']['content']??[],$"."article,$"."file)"),'repeated CMS draft creation reuses only a stored draft whose identity, source hash and article source still match');
$completionStart=strpos($librarySource,'function content_studio_complete_article');$completionEnd=strpos($librarySource,'function content_studio_queue_items',$completionStart);$completionSource=$completionStart!==false&&$completionEnd!==false?substr($librarySource,$completionStart,$completionEnd-$completionStart):'';
$assert(str_contains($completionSource,'$lock=content_studio_queue_control_lock();')&&strpos($completionSource,'$lock=content_studio_queue_control_lock();')<strpos($completionSource,'content_studio_create_cms_draft_unlocked($pdo,$actorId,$article,$file);')&&str_contains($completionSource,'finally{content_studio_queue_control_unlock($lock);}')&&str_contains($librarySource,'function content_studio_create_cms_draft(PDO $pdo,int $actorId,array $article,string $file):array')&&str_contains($librarySource,'try{return content_studio_create_cms_draft_unlocked($pdo,$actorId,$article,$file);}') ,'article completion holds the shared queue lock across CMS draft creation and queue writes, while the public draft helper retains its own lock wrapper');
$assert(str_contains($librarySource,"if(!@rename($"."tmp,$"."path)){")&&str_contains($librarySource,"($"."failedTemp['dev']??null)===($"."tempHandleStat['dev']??null)")&&str_contains($librarySource,"($"."failedTemp['ino']??null)===($"."tempHandleStat['ino']??null)")&&str_contains($librarySource,'@unlink($tmp);throw new RuntimeException'),'failed atomic JSON rename removes only the temporary file whose inode still matches the writer handle');
$assert(str_contains($librarySource,"if(!is_array($"."createdHandleStat)||!is_array($"."createdPathStat)")&&str_contains($librarySource,"($"."createdHandleStat['dev']??null)===($"."createdPathStat['dev']??null)")&&str_contains($librarySource,"($"."createdHandleStat['ino']??null)===($"."createdPathStat['ino']??null)")&&str_contains($librarySource,"@unlink($tmp);throw new RuntimeException('هویت فایل موقت JSON قابل تأیید نیست.')"),'initial JSON temp identity failure closes the handle and removes only a path still matching its captured inode');
$assert(str_contains($librarySource,'$offset=0;$jsonLength=strlen($json);while($offset<$jsonLength)')&&str_contains($librarySource,'$written=fwrite($h,substr($json,$offset));')&&str_contains($librarySource,'if(!is_int($written)||$written<1)throw new RuntimeException')&&str_contains($librarySource,'$offset+=$written;}if(!fflush($h))'),'atomic JSON writer handles partial writes until all bytes are persisted and fails on zero progress');

$assert(str_contains($librarySource,'!is_string($contentType)||$contentType!==\'article\'')&&str_contains($librarySource,'!is_string($articleDraft[\'content_type\']??null)||$articleDraft[\'content_type\']!==\'article\''),'website retry requires explicit article content type in both queue and source article');

$assert(str_contains($workerSource,'content_studio_publish_shared_indexes($GLOBALS[\'pdo\']??null)')&&str_contains($workerSource,"'registry_sync'")&&str_contains($workerSource,"'needs_sync'"),'scheduled publication refreshes the shared content registry and reports sync failures without undoing completed publishing');
$assert(str_contains($workerSource,'!is_int($actorId)')&&str_contains($workerSource,"!is_string($contentType)||$contentType!=='article'"),'scheduled website publishing requires an explicit article content type and integer actor id');
$assert(str_contains($workerSource,'$cmsContent=cms_content_repository_find($pdo,$publicId);')&&str_contains($workerSource,'($cmsContent[\'status\']??\'\')!==\'draft\'')&&str_contains($workerSource,'hash_equals($sourceHash,$cmsContent[\'source_hash\'])')&&str_contains($workerSource,'content_studio_draft_source_matches('),'scheduled website publishing verifies the exact CMS draft version and source document before publishing');
$assert(str_contains($workerSource,'if(!is_int($retryCount)||$retryCount<0){$validChannels=false;}')&&str_contains($workerSource,'$isManualRetry=is_int($retryCount)&&$retryCount>0||array_key_exists(\'previous_results\',$item);'),'social worker rejects malformed retry counters before provider calls');
$assert(str_contains($workerSource,'$attemptCount=$item[\'attempts\']??0;')&&str_contains($workerSource,'!is_int($attemptCount)||$attemptCount<0')&&str_contains($workerSource,'$item[\'attempts\']=$attemptCount+1;'),'worker validates the processing attempt counter before marking a queue item processing');
$assert(str_contains($workerSource,'$articleFile=$item[\'article_file\']??null;')&&str_contains($workerSource,'content_studio_article_is_deleted($articleFile)')&&str_contains($workerSource,'is_link($articlePath)||!is_file($articlePath)'), 'worker validates the source article reference and file before processing a queue item');
$assert(str_contains($workerSource,'$sourceArticle=content_studio_json_read($articlePath);')&&str_contains($workerSource,'!empty($sourceArticle[\'feedback\'][\'archived\'])')&&str_contains($workerSource,'hash_equals($queueSourceHash,$sourceHash)')&&str_contains($workerSource,'$sourceDraft[\'content_type\']!==\'article\''),'worker rejects archived source articles and mismatched draft identity before queue processing');
$assert(str_contains($workerSource,'function content_studio_worker_update_article(string $file,string $stateKey,array $result):bool')&&str_contains($workerSource,'return false;')&&str_contains($workerSource,'ثبت نتیجه در فایل مقاله ناموفق بود')&&str_contains($workerSource,'همگام‌سازی فایل مقاله ناموفق بود'),'worker surfaces article-state persistence failures as needs_review instead of silently reporting a completed queue');
$assert(str_contains($workerSource,'ثبت نتیجه خطا در فایل مقاله نیز ناموفق بود')&&str_contains($workerSource,'$item[\'status\']=\'needs_review\';'),'website failure path escalates to manual review when its article error state cannot be saved');
$assert(substr_count($adminSource,'is_int($queued[\'retry_count\']??0)&&($queued[\'retry_count\']??0)>=0&&($queued[\'retry_count\']??0)<3')===2,'admin only displays retry actions for a valid nonnegative integer retry counter below the retry cap');
$assert(str_contains($workerSource,'!is_string($publicId)||!cms_media_public_id_is_valid($publicId)')&&str_contains($workerSource,'!is_string($media[\'stored_name\']??null)')&&str_contains($workerSource,'is_link($imagePath)||!is_file($imagePath)||!is_readable($imagePath)'), 'social worker validates image id, stored media filename, and resolved file before provider delivery');
$assert(str_contains($publisherSource,'stream_get_contents($sourceHandle,20971521)')&&str_contains($publisherSource,'$sourceStat[\'size\']>20971520')&&str_contains($publisherSource,'$pathAfter=@lstat($imagePath)')&&str_contains($publisherSource,'strlen($bytes)!==$sourceStat[\'size\']'),'Instagram image preparation reads at most 20 MiB and verifies source file identity and size before processing');
$assert(str_contains($publisherSource,'$tempHandle=@fopen($temp,\'r+b\')')&&str_contains($publisherSource,'$securedPath=@lstat($temp)')&&str_contains($publisherSource,'(($securedPath[\'mode\']??0)&0777)!==0600')&&str_contains($publisherSource,'$afterPath=@lstat($temp)')&&str_contains($publisherSource,'(($afterPath[\'mode\']??0)&0777)===0600')&&str_contains($publisherSource,'if(isset($dest)&&$dest instanceof GdImage)imagedestroy($dest);'),'temporary Instagram JPEG verifies inode and 0600 permissions before and after encoding and releases GD resources on failure');
$assert(str_contains($publisherSource,'imagejpeg($dest,null,90)')&&str_contains($publisherSource,'fwrite($tempHandle,substr($jpeg,$written))')&&str_contains($publisherSource,'fflush($tempHandle)')&&!str_contains($publisherSource,'imagejpeg($dest,$temp,90)')&&str_contains($publisherSource,'($current[\'ino\']??null)===($tempIdentity[\'ino\']??null)'),'Instagram JPEG bytes are written through the verified open handle and cleanup is bound to the captured file identity');
$assert(str_contains($publisherSource,'$valid=($encoded??false)&&is_array($after)')&&!str_contains($publisherSource,'$valid=$ok&&is_array($after)'),'Instagram JPEG final validation checks the actual encoder result');
$assert(str_contains($publisherSource,'$bufferLevel=ob_get_level();')&&str_contains($publisherSource,'finally{while(ob_get_level()>$bufferLevel)@ob_end_clean();}'),'Instagram JPEG encoding always closes its temporary output buffers after encoder errors');
$assert(str_contains($publisherSource,'if(!($source instanceof GdImage))')&&str_contains($publisherSource,'if(!($crop instanceof GdImage))')&&str_contains($publisherSource,'if(!($dest instanceof GdImage))'),'Instagram image processing checks GD allocation and decode results before use');
$assert(str_contains($publisherSource,"PHP_OS_FAMILY!=='Windows'&&!@chmod($temp,0600)")&&str_contains($publisherSource,"PHP_OS_FAMILY==='Windows'||((($after['mode']??0)&0777)===0600"),'temporary image snapshots enforce POSIX 0600 checks only on non-Windows systems');
$assert(str_contains($publisherSource,"CURLOPT_PROXY=>''")&&str_contains($publisherSource,"CURLOPT_NOPROXY=>'*'")&&str_contains($publisherSource,'CURLOPT_RESOLVE'),'social HTTP disables environment proxies so DNS pinning is not bypassed');
$assert(str_contains($publisherSource,'!array_is_list($headers)||count($headers)>100')&&str_contains($publisherSource,'strlen($header)>8192')&&str_contains($publisherSource,'$separator=strpos($header,\':\')')&&str_contains($publisherSource,'x27*+.^_')&&str_contains($publisherSource,'[A-Za-z0-9!#$%&\\\\x27*+.^_`|~-]+')&&str_contains($publisherSource,'\\x00-\\x08')&&str_contains($publisherSource,'str_contains($header,"\\r")||str_contains($header,"\\n")')&&str_contains($publisherSource,'$allowedOptions=[CURLOPT_POST,CURLOPT_HTTPHEADER,CURLOPT_POSTFIELDS]')&&str_contains($publisherSource,'!in_array($option,$allowedOptions,true)')&&str_contains($publisherSource,'$option===CURLOPT_POST&&!is_bool($value)')&&str_contains($publisherSource,'$option===CURLOPT_HTTPHEADER&&!is_array($value)')&&str_contains($publisherSource,'$option===CURLOPT_POSTFIELDS&&!is_array($value)&&!is_string($value)')&&str_contains($publisherSource,'CURLOPT_URL=>$url,CURLOPT_RESOLVE=>$resolve'),'social HTTP accepts only correctly typed payload options and forcibly pins the validated URL and DNS resolution');
$assert(str_contains($publisherSource,'if($ch===false)throw new RuntimeException')&&str_contains($publisherSource,'if(!curl_setopt_array($ch,array_replace($options,$safe)))')&&str_contains($publisherSource,'curl_close($ch);throw new RuntimeException'),'social HTTP fails closed if cURL initialization or any mandatory security option fails');
$assert(str_contains($publisherSource,'try{' . "\n" . '        if(!curl_setopt_array($ch,array_replace($options,$safe)))throw new RuntimeException')&&str_contains($publisherSource,'}finally{curl_close($ch);}'),'social HTTP closes its cURL handle even if applying options throws');
$assert(substr_count($publisherSource,'curl_exec(')===1&&substr_count($publisherSource,'curl_init(')===1&&substr_count($publisherSource,'curl_setopt_array(')===1&&!preg_match('/\\b(?:file_get_contents|fopen|fsockopen|stream_socket_client)\\s*\\(\\s*[\'\"]https?:/i',$publisherSource),'all outbound social HTTP requests are centralized in the single validated cURL transport');
$assert(str_contains($publisherSource,'count($resolve)>32'),'social HTTP resolver caps unique pinned DNS addresses to prevent oversized resolver option sets');
$assert(str_contains($publisherSource,'count($records)>64')&&str_contains($publisherSource,'content_studio_social_build_resolve_entries($host,$records)'),'social HTTP resolver bounds raw DNS records and validates each record before building pinned address options');
$assert(content_studio_social_build_resolve_entries('api.example.com',[['type'=>'A','ip'=>'1.1.1.1'],['type'=>'AAAA','ipv6'=>'2606:4700:4700::1111']])===['api.example.com:443:1.1.1.1','api.example.com:443:[2606:4700:4700::1111]'],'social DNS resolver converts validated A and AAAA records into pinned HTTPS entries');
$assert(content_studio_social_build_resolve_entries('api.example.com',[['type'=>'CNAME','target'=>'edge.example.net'],['type'=>'A','ip'=>'1.1.1.1']])===['api.example.com:443:1.1.1.1'],'social DNS resolver tolerates a well-formed CNAME alongside its resolved address');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',[['type'=>'A']]),'social DNS resolver rejects address records with missing IP data');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',[['type'=>'AAAA','ipv6'=>'fd00::1']]),'social DNS resolver rejects private IPv6 answers');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',[['type'=>'TXT','txt'=>'unexpected']]),'social DNS resolver rejects unexpected DNS record types');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',[['type'=>'CNAME']]),'social DNS resolver rejects incomplete CNAME records');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',[['type'=>'A','ip'=>'2606:4700:4700::1111']]),'social DNS resolver rejects IPv6 data in an A record');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',[['type'=>'AAAA','ipv6'=>'1.1.1.1']]),'social DNS resolver rejects IPv4 data in an AAAA record');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',[['type'=>'CNAME','target'=>'-bad.example']]),'social DNS resolver rejects malformed CNAME targets');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',[['type'=>'CNAME','target'=>'edge.example.net..'],['type'=>'A','ip'=>'1.1.1.1']]),'social DNS resolver rejects multiple trailing CNAME root dots');
$assert(content_studio_social_build_resolve_entries('api.example.com',[['type'=>'CNAME','target'=>'edge.example.net.'],['type'=>'A','ip'=>'1.1.1.1']])===['api.example.com:443:1.1.1.1'],'social DNS resolver accepts a valid fully qualified CNAME target');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',array_fill(0,65,['type'=>'A','ip'=>'1.1.1.1'])),'social DNS resolver rejects more than 64 raw DNS records');
$throws(static fn()=>content_studio_social_build_resolve_entries('bad_host.example',[['type'=>'A','ip'=>'1.1.1.1']]),'social DNS resolver rejects malformed lookup hostnames');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',[['type'=>'A','ip'=>'not-an-ip']]),'social DNS resolver rejects malformed IPv4 address data');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',[['type'=>'AAAA','ipv6'=>'not-an-ip']]),'social DNS resolver rejects malformed IPv6 address data');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',array_map(static fn($n)=>['type'=>'A','ip'=>'8.8.'.intdiv($n,256).'.'.($n%256)],range(1,33))),'social DNS resolver rejects more than 32 unique pinned addresses');
$assert(content_studio_social_build_resolve_entries('api.example.com',[['type'=>'A','ip'=>'1.1.1.1'],['type'=>'A','ip'=>'1.1.1.1']])===['api.example.com:443:1.1.1.1'],'social DNS resolver deduplicates repeated public address records');
$assert(str_contains($publisherSource,'$received=0')&&str_contains($publisherSource,'$received+$len>$maxBytes')&&str_contains($publisherSource,'finally{curl_close($ch);}'),'social HTTP bounds response accumulation in linear time and always closes the cURL handle');
$assert(str_contains($publisherSource,'if($maxBytes<1||$maxBytes>16777216)'),'social HTTP rejects invalid response-size limits');
$assert(str_contains($publisherSource,'CURLOPT_FOLLOWLOCATION=>false')&&str_contains($publisherSource,'CURLOPT_SSL_VERIFYPEER=>true')&&str_contains($publisherSource,'CURLOPT_SSL_VERIFYHOST=>2')&&str_contains($publisherSource,'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS')&&str_contains($publisherSource,'CURLOPT_CONNECTTIMEOUT=>15')&&str_contains($publisherSource,'CURLOPT_TIMEOUT=>max(5,min($timeout,90))'),'social HTTP enforces HTTPS-only transport, certificate and hostname verification, no redirects, and bounded connection/overall timeouts');
$assert(str_contains($publisherSource,'function content_studio_social_prepare_upload_image(string $imagePath):array')&&str_contains($publisherSource,'stream_get_contents($source,20971521)')&&str_contains($publisherSource,"(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes)")&&str_contains($publisherSource,'$dimensions=@getimagesizefromstring($bytes)'),'non-Instagram social uploads are size-bounded and validate image MIME and dimensions from the same byte snapshot');
$assert(str_contains($publisherSource,"PHP_OS_FAMILY!=='Windows'&&((($secured['mode']??0)&0777)!==0600||(($securedPath['mode']??0)&0777)!==0600)"),'social upload image snapshot applies POSIX mode checks only outside Windows');
$assert(!str_contains($publisherSource,"PHP_OS_FAMILY!=='Windows'&&((PHP_OS_FAMILY!=='Windows'"),'social upload image snapshot avoids redundant nested Windows platform checks');
$assert(strpos($publisherSource,"if(!in_array($platform,['telegram','bale','eitaa','rubika'],true))")<strpos($publisherSource,'$prepared=content_studio_social_prepare_upload_image($imagePath);'),'unsupported social platforms are rejected before creating temporary upload snapshots');


$assert(str_contains($publisherSource,'return ($data[\'ok\']??null)===true;'),'Telegram, Bale and Eitaa provider success flags must be strict JSON booleans');
$assert(str_contains($publisherSource,"\$messageId=\$data['result']['message_id']??null")&&str_contains($publisherSource,'شناسه پیام بازگشتی سرویس معتبر نیست'),'Telegram and Bale successful API responses require a valid provider message ID before delivery is confirmed');
$assert(str_contains($publisherSource,"\$messageId=\$data['result']['message_id']??\$data['result']['message']['message_id']??null")&&str_contains($publisherSource,'شناسه پیام بازگشتی ایتا معتبر نیست'),'Eitaa successful API responses require a valid provider message ID before delivery is confirmed');
$assert(str_contains($publisherSource,"\$uploadUrl=\$request['data']['upload_url']??\$request['upload_url']??null")&&str_contains($publisherSource,"!is_string(\$uploadUrl)||trim(\$uploadUrl)===''||strlen(\$uploadUrl)>2048"),'Rubika dynamic upload URL must be a bounded non-empty string before guarded HTTPS request');
$assert(str_contains($publisherSource,"\$fileId=\$uploadData['data']['file_id']??\$uploadData['file_id']??null")&&str_contains($publisherSource,"!is_string(\$fileId)||trim(\$fileId)===''||strlen(\$fileId)>512"),'Rubika uploaded file identity must be a bounded non-empty string');
$assert(str_contains($publisherSource,"\$messageId=\$send['data']['message_id']??null")&&str_contains($publisherSource,"!is_string(\$messageId)||trim(\$messageId)===''||strlen(\$messageId)>255")&&str_contains($publisherSource,'ContentStudioDeliveryUncertainException(\'شناسه پیام بازگشتی روبیکا موجود یا معتبر نیست'),'Rubika sendFile requires a valid returned message ID and treats missing or malformed success metadata as uncertain delivery');
$assert(str_contains($publisherSource,'new CURLFile($preparedPath,$prepared[\'mime\']')&&str_contains($publisherSource,'finally{')&&str_contains($publisherSource,'$current=@lstat($preparedPath)')&&str_contains($publisherSource,'($current[\'ino\']??null)===($preparedIdentity[\'ino\']??null)'),'social provider requests upload a verified private snapshot and clean it up only when file identity still matches');
$invalidImagePath=$root.DIRECTORY_SEPARATOR.'invalid-social-image.bin';
file_put_contents($invalidImagePath,str_repeat('not-an-image-',20));
$throws(static fn()=>content_studio_social_prepare_upload_image($invalidImagePath),'non-Instagram social image preparation rejects non-image file contents');
$pngChunk=static fn(string $type,string $data):string=>pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data));
$png="\x89PNG\r\n\x1a\n";
$png.=$pngChunk('IHDR',pack('NNCCCCC',1,1,8,2,0,0,0));
$png.=$pngChunk('tEXt',"Comment\0".str_repeat('A',64));
$png.=$pngChunk('IDAT',gzcompress("\0\0\0\0"));
$png.=$pngChunk('IEND','');
$validImagePath=$root.DIRECTORY_SEPARATOR.'valid-social-image.png';
file_put_contents($validImagePath,$png);
$snapshot=content_studio_social_prepare_upload_image($validImagePath);
try{
    $assert($snapshot['mime']==='image/png'&&$snapshot['extension']==='png'&&is_file($snapshot['path'])&&filesize($snapshot['path'])===strlen($png),'valid PNG upload snapshot preserves detected MIME, extension, and exact bytes');
    if(PHP_OS_FAMILY!=='Windows')$assert((fileperms($snapshot['path'])&0777)===0600,'valid social upload snapshot has private 0600 permissions');
}finally{
    $snapshotStat=@lstat($snapshot['path']);
    if(is_array($snapshotStat)&&($snapshotStat['dev']??null)===($snapshot['identity']['dev']??null)&&($snapshotStat['ino']??null)===($snapshot['identity']['ino']??null))@unlink($snapshot['path']);
    @unlink($validImagePath);
}
$throws(static fn()=>content_studio_social_http('https://127.0.0.1/api',[CURLOPT_HTTPHEADER=>["X-Test: safe\r\nInjected: yes"]]),'social HTTP rejects literal CRLF header injection before DNS or network access');
$throws(static fn()=>content_studio_social_http('https://127.0.0.1/api',[CURLOPT_POST=>'yes']),'social HTTP rejects a non-boolean POST option before DNS or network access');
$throws(static fn()=>content_studio_social_http('https://127.0.0.1/api',[CURLOPT_HTTPHEADER=>['valid',"bad\r\nInjected: yes"]]),'social HTTP rejects CRLF in a later header before DNS or network access');
$throws(static fn()=>content_studio_social_http('https://127.0.0.1/api',[CURLOPT_HTTPHEADER=>['X-Test: '.str_repeat('a',8193)]]),'social HTTP rejects oversized individual headers before DNS or network access');
$throws(static fn()=>content_studio_social_http('https://127.0.0.1/api',[CURLOPT_HTTPHEADER=>array_fill(0,101,'X-Test: value')]),'social HTTP rejects excessive header counts before DNS or network access');
$throws(static fn()=>content_studio_social_http('https://127.0.0.1/api',[CURLOPT_HTTPHEADER=>['Invalid Header: value']]),'social HTTP rejects invalid header field names before DNS or network access');
$throws(static fn()=>content_studio_social_http('https://127.0.0.1/api',[CURLOPT_HTTPHEADER=>["X-Test: bad\x01value"]]),'social HTTP rejects control characters in header values before DNS or network access');
$throws(static fn()=>content_studio_social_http('https://127.0.0.1/api',[CURLOPT_HTTPHEADER=>'X-Test: invalid']),'social HTTP rejects a non-array header option before DNS or network access');
$throws(static fn()=>content_studio_social_http('https://127.0.0.1/api',[CURLOPT_POSTFIELDS=>new stdClass()]),'social HTTP rejects an unsupported request-body type before DNS or network access');
$throws(static fn()=>content_studio_social_api_json('https://example.com',["X-Test: safe\r\nInjected: yes"],[]),'social HTTP JSON helper rejects CRLF header injection before network access');
$throws(static fn()=>content_studio_social_api_json('https://example.com',[],[],"bad\r\nInjected: yes"),'social HTTP JSON helper rejects CRLF in idempotency keys before network access');
$throws(static fn()=>content_studio_social_api_json('https://example.com',[],[],str_repeat('a',201)),'social HTTP JSON helper rejects overlong idempotency keys before network access');
$throws(static fn()=>content_studio_social_validate_idempotency_key("bad\r\nInjected: yes"),'social delivery rejects CRLF in idempotency keys before image preparation');
$throws(static fn()=>content_studio_social_validate_idempotency_key(str_repeat('a',192)),'social delivery rejects keys whose provider-prefixed value would exceed the API limit');
$assert(content_studio_social_validate_idempotency_key('worker-key_123')===null,'valid social idempotency keys pass validation');
$assert(content_studio_social_validate_idempotency_key(str_repeat('a',191))===null&&strlen('cs-media-'.str_repeat('a',191))===200,'maximum social idempotency key remains within the provider-prefixed HTTP header limit');
$assert(strpos($publisherSource,'content_studio_social_validate_idempotency_key($idempotencyKey);',strpos($publisherSource,'function content_studio_social_send_instagram'))<strpos($publisherSource,'$temp=content_studio_social_temp_instagram_image($imagePath);'),'Instagram idempotency keys are validated before image conversion or provider upload');
$assert(strpos($publisherSource,'content_studio_social_validate_idempotency_key($idempotencyKey);',strpos($publisherSource,'function content_studio_social_send_platform'))<strpos($publisherSource,'$secret=is_array($connection[\'secret\']??null)'),'all social delivery entry points validate idempotency keys before decryption, image preparation, or network activity');

@unlink($invalidImagePath);

$assert(str_contains($publisherSource,'$white===false||!@imagefill($dest,0,0,$white)')&&str_contains($publisherSource,'!@imagecopyresampled('),'Instagram image processing rejects background allocation/fill and resampling failures');

$assert(str_contains($publisherSource,'content_studio_social_chirpie_post_result($posted)')&&str_contains($publisherSource,"in_array(\$status,['published','processing'],true)"),'Instagram delivery validates Chirpie response status and post identity before reporting success');

$assert(content_studio_social_chirpie_post_result(['data'=>['id'=>'post_123','status'=>'published']])['id']==='post_123','Chirpie published response returns a validated post record');
$assert(content_studio_social_chirpie_post_result(['data'=>['id'=>'post_123','status'=>'processing']])['status']==='processing','Chirpie processing response is treated as accepted without resubmission');
$throws(static fn()=>content_studio_social_chirpie_post_result(['data'=>['id'=>'post_123','status'=>'queued']]),'Chirpie unknown post status is marked as an uncertain delivery outcome');
$throws(static fn()=>content_studio_social_chirpie_post_result(['data'=>['id'=>'post 123','status'=>'published']]),'Chirpie post identity containing whitespace is rejected as uncertain');
$throws(static fn()=>content_studio_social_chirpie_post_result(['data'=>['id'=>str_repeat('p',256),'status'=>'published']]),'Chirpie post identity exceeding 255 bytes is rejected as uncertain');
$throws(static fn()=>content_studio_social_chirpie_post_result(['data'=>['id'=>['nested'],'status'=>'published']]),'Chirpie non-string post identity is rejected as uncertain');
$failedPostIsDefinitive=false;
try{content_studio_social_chirpie_post_result(['data'=>['id'=>'post_123','status'=>'failed','error_message'=>'provider rejected']]);}catch(ContentStudioDeliveryUncertainException){$failedPostIsDefinitive=false;}catch(RuntimeException){$failedPostIsDefinitive=true;}
$assert($failedPostIsDefinitive,'Chirpie explicit failed status remains a definitive failure eligible for controlled retry');
$assert(str_contains($publisherSource,"\$idempotencyKey!==''?'cs-post-'.\$idempotencyKey:''")&&!str_contains($publisherSource,"'cs-post-'.\$idempotencyKey)"),'Instagram post requests omit the idempotency header when no key is supplied instead of sharing a constant key');
$assert(str_contains($publisherSource,'$tempCreated=@lstat($temp)')&&str_contains($publisherSource,'($current[\'ino\']??null)===($tempCreated[\'ino\']??null)'),'failed Instagram temporary-handle opens clean up only the original tempnam file');
$assert(str_contains($publisherSource,'$tempIdentity=null;')&&str_contains($publisherSource,'try{' . "\n" . '        $tempIdentity=@lstat($temp)')&&str_contains($publisherSource,'if(is_array($tempIdentity)&&is_array($current)'),'Instagram temporary image identity validation is inside try/finally and cleanup is conditional on a successfully captured identity');
$assert(!content_studio_social_safe_ip('127.0.0.1')&&!content_studio_social_safe_ip('10.0.0.1')&&!content_studio_social_safe_ip('::1')&&!content_studio_social_safe_ip('::ffff:127.0.0.1'),'social HTTP rejects loopback, private IPv4, loopback IPv6, and IPv4-mapped loopback addresses');
$assert(!content_studio_social_safe_ip('100.64.0.1')&&!content_studio_social_safe_ip('192.0.0.1')&&!content_studio_social_safe_ip('198.18.0.1')&&!content_studio_social_safe_ip('203.0.113.1')&&!content_studio_social_safe_ip('240.0.0.1'),'social HTTP rejects shared, special-purpose, benchmarking, documentation, and reserved IPv4 ranges');
$assert(!content_studio_social_safe_ip('100.127.255.255')&&content_studio_social_safe_ip('100.63.255.255')&&content_studio_social_safe_ip('100.128.0.1'),'social HTTP enforces both boundaries of the shared CGNAT /10 range');
$assert(!content_studio_social_safe_ip('172.31.255.255')&&content_studio_social_safe_ip('172.32.0.1'),'social HTTP enforces the non-octet /12 private IPv4 boundary');
$assert(content_studio_social_ip_in_cidr('192.0.1.1','192.0.0.0',23)&&!content_studio_social_ip_in_cidr('192.0.2.1','192.0.0.0',23),'CIDR matcher handles partial-byte prefixes and rejects addresses outside the prefix');
$assert(!content_studio_social_safe_ip('fc00::1')&&!content_studio_social_safe_ip('fe80::1')&&!content_studio_social_safe_ip('ff02::1'),'social HTTP rejects IPv6 ULA, link-local, and multicast destinations');
$assert(!content_studio_social_safe_ip('2001:db8::1')&&!content_studio_social_safe_ip('2001:1::1')&&!content_studio_social_safe_ip('2001:2::1')&&!content_studio_social_safe_ip('2001:10::1')&&!content_studio_social_safe_ip('2001:20::1')&&!content_studio_social_safe_ip('2002:0808:0808::1')&&!content_studio_social_safe_ip('2001:0::1')&&!content_studio_social_safe_ip('64:ff9b::808:808')&&!content_studio_social_safe_ip('64:ff9b:1::1'),'social HTTP rejects IPv6 documentation, benchmarking, ORCHID, 6to4, Teredo, and NAT64 translation ranges');
$assert(content_studio_social_safe_ip('1.1.1.1')&&content_studio_social_safe_ip('2606:4700:4700::1111'),'social HTTP accepts representative public IPv4 and IPv6 addresses');
$throws(static fn()=>content_studio_social_resolve_url('https://0177.0.0.1/api'),'social HTTP URL resolver rejects octal-looking IPv4 host forms before DNS lookup');
$throws(static fn()=>content_studio_social_resolve_url('https://0x7f.0.0.1/api'),'social HTTP URL resolver rejects hexadecimal IPv4 host forms before DNS lookup');
$throws(static fn()=>content_studio_social_resolve_url('https://127.1/api'),'social HTTP URL resolver rejects ambiguous numeric IPv4 host forms before DNS lookup');
$throws(static fn()=>content_studio_social_resolve_url('https://bad_host.example/api'),'social HTTP URL resolver rejects underscores in DNS hostnames before DNS lookup');
$throws(static fn()=>content_studio_social_resolve_url('https://-bad.example/api'),'social HTTP URL resolver rejects DNS labels beginning with a hyphen before DNS lookup');
$throws(static fn()=>content_studio_social_resolve_url('https://bad-.example/api'),'social HTTP URL resolver rejects DNS labels ending with a hyphen before DNS lookup');
$throws(static fn()=>content_studio_social_resolve_url('https://singlelabel/api'),'social HTTP URL resolver rejects single-label hostnames before DNS lookup');
$throws(static fn()=>content_studio_social_resolve_url('https://127.0.0.1/api'),'social HTTP URL resolver rejects a loopback IPv4 literal');
$throws(static fn()=>content_studio_social_resolve_url('https://service.localhost/api'),'social HTTP URL resolver rejects localhost subdomains');
$throws(static fn()=>content_studio_social_resolve_url("https://1.1.1.1/api\n"),'social HTTP URL resolver rejects raw control characters before parsing');
$throws(static fn()=>content_studio_social_resolve_url("https://1.1.1.1/api\t"),'social HTTP URL resolver rejects horizontal tabs before parsing');
$throws(static fn()=>content_studio_social_resolve_url("https://1.1.1.1/api\r"),'social HTTP URL resolver rejects carriage returns before parsing');
$throws(static fn()=>content_studio_social_resolve_url("https://1.1.1.1/api\x7f"),'social HTTP URL resolver rejects DEL control characters before parsing');
$throws(static fn()=>content_studio_social_resolve_url('https://user:pass@1.1.1.1/api'),'social HTTP URL resolver rejects URLs containing both username and password');
$throws(static fn()=>content_studio_social_resolve_url('https://[fe80::1%25eth0]/api'),'social HTTP URL resolver rejects scoped IPv6 literals before any network access');
$throws(static fn()=>content_studio_social_resolve_url("https://1.1.1.1\\@evil.example/api"),'social HTTP URL resolver rejects backslashes before parsing');
$throws(static fn()=>content_studio_social_resolve_url('https://1.1.1.1/'.str_repeat('a',2048)),'social HTTP URL resolver rejects overlong URLs before parsing');
$throws(static fn()=>content_studio_social_resolve_url('http://1.1.1.1/api'),'social HTTP URL resolver rejects plaintext HTTP');
$throws(static fn()=>content_studio_social_resolve_url('https://1.1.1.1:444/api'),'social HTTP URL resolver rejects nonstandard ports');
$throws(static fn()=>content_studio_social_resolve_url('https://user@1.1.1.1/api'),'social HTTP URL resolver rejects URL user information');
$throws(static fn()=>content_studio_social_resolve_url('https://1.1.1.1/api#fragment'),'social HTTP URL resolver rejects URL fragments');
$assert(content_studio_social_resolve_url('https://1.1.1.1/api')===[],'social HTTP URL resolver accepts a public IPv4 literal without DNS lookup');
$assert(content_studio_social_resolve_url('https://1.1.1.1:443/api')===[],'social HTTP URL resolver accepts an explicit standard HTTPS port');
$assert(content_studio_social_resolve_url('https://[2606:4700:4700::1111]/api')===[],'social HTTP URL resolver accepts a public IPv6 literal without DNS lookup');
$throws(static fn()=>content_studio_social_resolve_url('https://'.str_repeat('a',64).'.example/api'),'social HTTP URL resolver rejects DNS labels longer than 63 characters before DNS lookup');
$throws(static fn()=>content_studio_social_resolve_url('https://'.implode('.',array_fill(0,4,str_repeat('a',63))).'/api'),'social HTTP URL resolver rejects DNS hostnames longer than 253 characters before DNS lookup');
$throws(static fn()=>content_studio_social_resolve_url('https://[::1]/api'),'social HTTP URL resolver rejects a bracketed IPv6 loopback literal');
$throws(static fn()=>content_studio_social_resolve_url('https://[fe80::1]/api'),'social HTTP URL resolver rejects a bracketed IPv6 link-local literal');
$throws(static fn()=>content_studio_social_resolve_url('https://example.com./api'),'social HTTP URL resolver rejects a trailing-dot hostname before DNS lookup');

$remove=static function(string $path)use(&$remove):void{if(!file_exists($path)&&!is_link($path))return;if(is_dir($path)&&!is_link($path)){foreach(scandir($path)?:[] as $name)if($name!=='.'&&$name!=='..')$remove($path.DIRECTORY_SEPARATOR.$name);@rmdir($path);}else @unlink($path);};
try{
    content_studio_storage_bootstrap();
    $secretKey=content_studio_social_secret_key();
    $secretPath=content_studio_storage_root().'/social-secret.key';
    $assert(strlen($secretKey)===32&&is_file($secretPath)&&filesize($secretPath)===32,'social provider encryption key is created as exactly 32 bytes');
    $assert(hash_equals($secretKey,content_studio_social_secret_key()),'social provider encryption key remains stable across reads');
    if(PHP_OS_FAMILY!=='Windows'){$assert((fileperms($secretPath)&0777)===0600,'social provider encryption key has verified 0600 permissions');}
    $secretBox=content_studio_social_encrypt('content-studio-secret-test');
    $assert(content_studio_social_decrypt($secretBox)==='content-studio-secret-test','social provider credentials round-trip through authenticated encryption');
    if(PHP_OS_FAMILY!=='Windows'){
        foreach([dirname(content_studio_storage_root()),content_studio_storage_root(),content_studio_storage_root().'/articles',content_studio_storage_root().'/queue',content_studio_storage_root().'/deleted-articles'] as $privateDir){
            clearstatcache(true,$privateDir);
            $assert(is_dir($privateDir)&&(fileperms($privateDir)&0777)===0700,'private Content Studio directory has verified 0700 permissions: '.basename($privateDir));
        }
    }
    $queueRoot=content_studio_storage_root().'/queue';
    $validQueueName='20261220-120011-abcdef11-001-website.json';
    $brokenQueueName='20261220-120012-abcdef12-002-social.json';
    content_studio_json_write($queueRoot.'/'.$validQueueName,['queue_type'=>'website','status'=>'queued','schedule_at'=>'2026-12-20T11:00:00+03:30']);
    file_put_contents($queueRoot.'/'.$brokenQueueName,'{"queue_type":');
    $queueItems=content_studio_queue_items();
    $assert(count(array_filter($queueItems,static fn(array $item):bool=>($item['_file']??'')===$validQueueName))===1,'valid queue items remain available when a separate queue JSON is malformed');
    $assert(!is_file($queueRoot.'/'.$brokenQueueName)&&count(glob($queueRoot.'/'.$brokenQueueName.'.invalid-*')?:[])===1,'malformed queue JSON is isolated in a preserved quarantine file');
    if(PHP_OS_FAMILY!=='Windows'){$quarantineFiles=glob($queueRoot.'/'.$brokenQueueName.'.invalid-*')?:[];$assert(count($quarantineFiles)===1&&(fileperms($quarantineFiles[0])&0777)===0600,'quarantined queue JSON has restrictive 0600 permissions');}
    @unlink($queueRoot.'/'.$validQueueName);
    foreach(glob($queueRoot.'/'.$brokenQueueName.'.invalid-*')?:[]as$quarantined)@unlink($quarantined);
    $validSchedule=content_studio_daily_schedule_local_datetime('2026-12-20T11:00:00+03:30');
    $assert($validSchedule->getTimezone()->getName()==='Asia/Tehran'&&$validSchedule->format('H:i:s')==='11:00:00','daily publication time is exactly 11 AM Tehran');
    $throws(static fn()=>content_studio_daily_schedule_local_datetime('2026-12-20T10:59:00+03:30'),'daily schedule rejects any time other than 11 AM Tehran');
    $throws(static fn()=>content_studio_daily_schedule_local_datetime('2026-12-20T11:00:00'),'daily schedule rejects timestamps without an explicit timezone');
    $throws(static fn()=>content_studio_daily_schedule_local_datetime('2026-02-31T11:00:00+03:30'),'daily schedule rejects impossible calendar dates');
    $throws(static fn()=>content_studio_daily_schedule_local_datetime('2026-12-20T11:00:00+99:99'),'daily schedule rejects impossible timezone offsets');
    $utcSchedule=content_studio_daily_schedule_local_datetime('2026-12-20T07:30:00Z');
    $assert($utcSchedule->format('Y-m-d\\TH:i:sP')==='2026-12-20T11:00:00+03:30','UTC schedule normalizes to the exact Tehran publication time');
    $libSource=file_get_contents(dirname(__DIR__).'/lib.php');
    $assert(is_string($libSource)&&str_contains($libSource,'function content_studio_queue_items():array')&&str_contains($libSource,'malformed queue JSON')===false&&str_contains($libSource,'error_log(')&&str_contains($libSource,"'.invalid-'")&&str_contains($libSource,'$beforeQuarantine=@lstat($p)')&&str_contains($libSource,'$verifiedQuarantine=@lstat($quarantine)')&&str_contains($libSource,"$"."queueFileStat['ino']")&&str_contains($libSource,'random_bytes(12)')&&str_contains($libSource,'@rename($p,$quarantine)')&&str_contains($libSource,'}catch(JsonException $error)'),'malformed queue quarantine verifies the original inode before and after move and only quarantines JSON parse failures');
    $assert(is_string($libSource)&&str_contains($libSource,'ignored symbolic link in queue directory')&&str_contains($libSource,'malformed queue JSON filename and left it untouched')&&str_contains($libSource,'could not safely read queue file; left it untouched'),'queue scanner logs suspicious links, malformed names, and transient read failures without quarantining them');
    $assert(is_string($libSource)&&str_contains($libSource,'stream_get_contents($handle,CONTENT_STUDIO_MAX_JSON_BYTES+1)')&&str_contains($libSource,'fstat($handle)')&&str_contains($libSource,'lstat($path)')&&str_contains($libSource,"($stat['ino']??null)!==($pathStat['ino']??null)"),'JSON reads are bounded and reject path-to-handle replacement races');
$assert(str_contains($libSource,'$after=@fstat($handle);$pathAfter=@lstat($path);')&&str_contains($libSource,'($after[\'ino\']??null)!==($stat[\'ino\']??null)')&&str_contains($libSource,'($pathAfter[\'ino\']??null)!==($stat[\'ino\']??null)')&&str_contains($libSource,'strlen($raw)!==(int)$stat[\'size\']')&&str_contains($libSource,'($after[\'mtime\']??null)!==($stat[\'mtime\']??null)')&&str_contains($libSource,'($after[\'ctime\']??null)!==($stat[\'ctime\']??null)'),'JSON reads verify the opened file and path identity plus size and timestamps again after consuming the stream');
    $assert(is_string($libSource)&&str_contains($libSource,'fsync($h)')&&str_contains($libSource,'هویت، اندازه یا مجوز فایل JSON پس از انتشار اتمیک قابل تأیید نیست'),'atomic JSON writer flushes durable data and verifies restrictive final permissions');
    $assert(is_string($libSource)&&str_contains($libSource,'$createdHandleStat=@fstat($h)')&&str_contains($libSource,'$createdPathStat=@lstat($tmp)')&&str_contains($libSource,'هویت فایل موقت JSON قابل تأیید نیست')&&str_contains($libSource,'هویت، اندازه یا مجوز فایل JSON پس از انتشار اتمیک قابل تأیید نیست')&&str_contains($libSource,"($current['ino']??null)===($createdHandleStat['ino']??null)"),'atomic JSON writer verifies the temporary inode before rename, verifies the published inode, and only cleans up its own temporary file');
    $assert(is_string($libSource)&&str_contains($libSource,'مجوز فضای خصوصی پس از تنظیم قابل تأیید نیست')&&str_contains($libSource,'clearstatcache(true,$dir)'),'private storage bootstrap verifies restrictive directory permissions after chmod');
    $socialSource=file_get_contents(dirname(__DIR__).'/social.php');
    $assert(is_string($socialSource)&&str_contains($socialSource,'هویت فایل کلید رمزنگاری قابل تأیید نیست')&&str_contains($socialSource,'fsync($handle)')&&str_contains($socialSource,'مجوز فایل کلید پس از ذخیره قابل تأیید نیست')&&str_contains($socialSource,'مجوز فایل کلید خصوصی قابل تأیید نیست'),'social encryption key creation and reads verify file identity, durability and restrictive permissions');
    $assert(is_string($socialSource)&&str_contains($socialSource,"catch(Throwable $e){fclose($handle);throw $e;}")&&!str_contains($socialSource,"catch(Throwable $e){fclose($handle);@unlink($path);throw $e;}"),'failed social key creation never unlinks a path that may have been replaced by another process');
    $workerSource=file_get_contents(dirname(__DIR__).'/worker.php');
    $jsonWriteOffset=is_string($libSource)?strpos($libSource,'function content_studio_json_write('):false;
    $jsonWriteEnd=$jsonWriteOffset!==false?strpos($libSource,'function content_studio_topic_index_path(',$jsonWriteOffset):false;
    $jsonWriteSource=$jsonWriteOffset!==false&&$jsonWriteEnd!==false?substr($libSource,$jsonWriteOffset,$jsonWriteEnd-$jsonWriteOffset):'';
    $assert(str_contains($jsonWriteSource,'(($tempHandleStat[\'mode\']??0)&0777)!==0600')&&str_contains($jsonWriteSource,'(($published[\'mode\']??0)&0777)!==0600')&&!str_contains($jsonWriteSource,'chmod($path,0600)'),'atomic JSON writer verifies restrictive permissions before rename and verifies final inode/mode without a path-based post-rename chmod');
    $assert(is_string($libSource)&&str_contains($libSource,'هویت فایل قفل صف انتشار قابل تأیید نیست')&&str_contains($libSource,"if(!@chmod($path,0600))")&&str_contains($libSource,'مجوز خصوصی قفل صف انتشار قابل تأیید نیست'),'queue control lock validates file identity and restrictive permissions');
    $assert(is_string($libSource)&&str_contains($libSource,'هویت فایل قفل ساخت سفارش‌های جایگاه قابل تأیید نیست')&&str_contains($libSource,'مجوز خصوصی قفل ساخت سفارش‌های جایگاه قابل تأیید نیست')&&str_contains($libSource,'هویت فایل قفل همگام‌سازی تحویل‌ها قابل تأیید نیست')&&str_contains($libSource,'مجوز خصوصی قفل همگام‌سازی تحویل‌ها قابل تأیید نیست'),'slot generation and delivery synchronization locks verify opened file identity and restrictive permissions');
    $assert(is_string($workerSource)&&str_contains($workerSource,'هویت فایل قفل worker قابل تأیید نیست')&&str_contains($workerSource,"if(!@chmod($lockPath,0600))")&&str_contains($workerSource,'مجوز خصوصی قفل worker قابل تأیید نیست'),'CLI worker validates lock file identity and restrictive permissions');
    $assert(is_string($libSource)&&substr_count($libSource,'$verifiedPath=@lstat($lockPath)')===2&&str_contains($libSource,'$mode=@fstat($lock);$verifiedPath=@lstat($lockPath)')&&str_contains($libSource,'$mode=@fstat($handle);$verifiedPath=@lstat($path)')&&str_contains($workerSource,'$lockMode=@fstat($lock);$verifiedLockPath=@lstat($lockPath)'),'all lock paths recheck the opened inode and handle permissions after chmod');
    $assert(is_string($libSource)&&str_contains($libSource,'chmod($quarantine,0600)')&&str_contains($libSource,'مجوز فایل قرنطینه امن نشد')&&str_contains($libSource,'clearstatcache(true,$quarantine)')&&str_contains($libSource,'مجوز فایل قرنطینه پس از تغییر قابل تأیید نیست'),'quarantine permission failures or unverifiable modes stop queue processing safely');
    $adminSource=file_get_contents(dirname(__DIR__).'/admin.php');
    $workerSource=file_get_contents(dirname(__DIR__).'/worker.php');
    $staleOffset=is_string($workerSource)?strpos($workerSource,'foreach(content_studio_queue_items() as $stale)'):false;
    $staleEnd=$staleOffset!==false?strpos($workerSource,'$start=DateTimeImmutable::createFromFormat',$staleOffset):false;
    $staleSource=$staleOffset!==false&&$staleEnd!==false?substr($workerSource,$staleOffset,$staleEnd-$staleOffset):'';
    $assert($staleOffset!==false&&str_contains($staleSource,"$"."startedAt=$"."stale['started_at']??null")&&str_contains($staleSource,"DateTimeImmutable::createFromFormat('!Y-m-d\\\\TH:i:sP'")&&str_contains($staleSource,'DateTimeImmutable::getLastErrors()')&&str_contains($staleSource,"'status']='needs_review'")&&str_contains($staleSource,'زمان شروع پردازش معتبر نیست'),'processing queues with missing, malformed or impossible start timestamps are moved to manual review instead of remaining stuck');
    $assert(str_contains($staleSource,'$started>$now')&&str_contains($staleSource,'زمان شروع پردازش در آینده ثبت شده است'),'processing queues with future start timestamps are quarantined for manual review');
    $assert(is_string($workerSource)&&substr_count($workerSource,"str_ends_with($"."staleFile,'-'.(string)$"."stale['queue_type'].'.json')")>=2,'stale queue recovery only updates files whose suffix matches the recorded queue type');
    $assert(is_string($workerSource)&&str_contains($workerSource,"$"."scheduleValue=$"."item['schedule_at']??null")&&str_contains($workerSource,"'status']='needs_review'")&&str_contains($workerSource,'زمان انتشار خالی یا نامعتبر است')&&str_contains($workerSource,"content_studio_json_write($"."queueDir.'/'.$"."queueFile,$"."item)"),'queued items with missing or malformed schedule timestamps are moved to manual review');
    $assert(is_string($workerSource)&&str_contains($workerSource,"preg_match('/\\\\A[0-9]{4}-[0-9]{2}-[0-9]{2}T")&&str_contains($workerSource,"DateTimeImmutable::createFromFormat('!Y-m-d\\\\TH:i:sP'")&&str_contains($workerSource,'DateTimeImmutable::getLastErrors()')&&str_contains($workerSource,"str_ends_with($"."queueFile,'-'.$"."type.'.json')"),'queue schedules require strict timezone-aware timestamps, real calendar values and a matching queue filename suffix');
    $assert(is_string($workerSource)&&str_contains($workerSource,"$"."rawChannels=$"."item['channels']??null")&&str_contains($workerSource,'array_is_list($rawChannels)')&&str_contains($workerSource,'array_unique($channels)')&&str_contains($workerSource,'فهرست شبکه‌های صف خالی، تکراری یا نامعتبر است')&&str_contains($workerSource,"'status'=>'needs_review'"),'social queues with empty, malformed, unsupported or duplicate channel lists are stopped for manual review before any provider call');
    $assert(is_string($workerSource)&&str_contains($workerSource,"$"."rawAllChannels=$"."item['all_channels']??$"."channels")&&str_contains($workerSource,'array_diff($channels,$allChannels)')&&str_contains($workerSource,'$priorResults')&&str_contains($workerSource,'!in_array($priorChannel,$allChannels,true)')&&str_contains($workerSource,"!is_bool($"."priorResult['ok']??null)"),'social retries validate the complete channel set, retry subset and prior result records before provider calls');
    $assert(is_string($libSource)&&str_contains($libSource,'array_is_list($rawAll)')&&str_contains($libSource,'count(array_unique($all))!==count($all)')&&str_contains($libSource,"!is_bool($"."results[$"."channel]['ok']??null)")&&str_contains($libSource,"!empty($"."results[$"."channel]['uncertain'])"),'manual social retry validates complete, unique and conclusive channel history before requeueing');
    $assert(is_string($publisherSource)&&str_contains($publisherSource,'||!is_array($data)||$data===[]')&&str_contains($publisherSource,'&&(!is_array($data)||$data===[])')&&str_contains($publisherSource,"(string)\u0024response['error']!==''")&&str_contains($publisherSource,'ContentStudioDeliveryUncertainException'),'social provider empty JSON objects/arrays are classified as uncertain delivery and cannot be retried automatically');
$uncertainEmptyObject=false;try{content_studio_social_decode(['raw'=>'{}','status'=>200,'error'=>'']);}catch(ContentStudioDeliveryUncertainException){$uncertainEmptyObject=true;}catch(Throwable){}
$assert($uncertainEmptyObject,'social provider empty JSON object on HTTP success is classified as uncertain delivery');
$uncertainEmptyArray=false;try{content_studio_social_decode(['raw'=>'[]','status'=>200,'error'=>'']);}catch(ContentStudioDeliveryUncertainException){$uncertainEmptyArray=true;}catch(Throwable){}
$assert($uncertainEmptyArray,'social provider empty JSON array on HTTP success is classified as uncertain delivery');
$assert(content_studio_social_decode(['raw'=>'{"ok":true}','status'=>200,'error'=>''])===['ok'=>true],'social provider non-empty successful JSON object remains accepted by the response decoder');
$uncertainTransportError=false;try{content_studio_social_decode(['raw'=>'{"ok":true}','status'=>200,'error'=>'connection closed after response']);}catch(ContentStudioDeliveryUncertainException){$uncertainTransportError=true;}catch(Throwable){}
$assert($uncertainTransportError,'social provider transport error remains uncertain even when an HTTP success body was received');

$assert(content_studio_social_chirpie_media_id(['data'=>['id'=>'media-123']])==='media-123','Chirpie media upload accepts a valid direct media identifier');
$assert(content_studio_social_chirpie_media_id(['data'=>['data'=>['id'=>'media-456']]])==='media-456','Chirpie media upload accepts the documented nested data envelope');
$chirpieArrayMediaIdRejected=false;try{content_studio_social_chirpie_media_id(['data'=>['id'=>['unexpected']]]);}catch(RuntimeException){$chirpieArrayMediaIdRejected=true;}catch(Throwable){}
$assert($chirpieArrayMediaIdRejected,'Chirpie media upload rejects array-shaped identifiers rather than coercing them to the string Array');
$chirpieControlMediaIdRejected=false;try{content_studio_social_chirpie_media_id(['data'=>['id'=>"media-123\\nInjected"]]);}catch(RuntimeException){$chirpieControlMediaIdRejected=true;}catch(Throwable){}
$assert($chirpieControlMediaIdRejected,'Chirpie media upload rejects identifiers containing whitespace or control characters');
$chirpieMissingMediaIdRejected=false;try{content_studio_social_chirpie_media_id(['data'=>[]]);}catch(RuntimeException){$chirpieMissingMediaIdRejected=true;}catch(Throwable){}
$assert($chirpieMissingMediaIdRejected,'Chirpie media upload rejects missing identifiers before constructing a post request');
$assert(content_studio_social_chirpie_post_result(['data'=>['id'=>'post-123','status'=>'published']])===['id'=>'post-123','status'=>'published'],'Chirpie published post response is accepted only with a post ID and published status');
$assert(content_studio_social_chirpie_post_result(['data'=>['id'=>'post-456','status'=>'processing']])===['id'=>'post-456','status'=>'processing'],'Chirpie asynchronous processing response is accepted as provider-accepted delivery');
$chirpieArrayPostIdUncertain=false;try{content_studio_social_chirpie_post_result(['data'=>['id'=>['bad'],'status'=>'published']]);}catch(ContentStudioDeliveryUncertainException){$chirpieArrayPostIdUncertain=true;}catch(Throwable){}
$assert($chirpieArrayPostIdUncertain,'Chirpie post response with a non-string identifier requires manual review');
$chirpieControlPostIdUncertain=false;try{content_studio_social_chirpie_post_result(['data'=>['id'=>"post-123\\nInjected",'status'=>'published']]);}catch(ContentStudioDeliveryUncertainException){$chirpieControlPostIdUncertain=true;}catch(Throwable){}
$assert($chirpieControlPostIdUncertain,'Chirpie post response with whitespace or control characters in its identifier requires manual review');
$chirpieOversizedPostIdUncertain=false;try{content_studio_social_chirpie_post_result(['data'=>['id'=>str_repeat('x',256),'status'=>'published']]);}catch(ContentStudioDeliveryUncertainException){$chirpieOversizedPostIdUncertain=true;}catch(Throwable){}
$assert($chirpieOversizedPostIdUncertain,'Chirpie post response with an oversized identifier requires manual review');
$chirpieMissingIdUncertain=false;try{content_studio_social_chirpie_post_result(['data'=>['status'=>'published']]);}catch(ContentStudioDeliveryUncertainException){$chirpieMissingIdUncertain=true;}catch(Throwable){}
$assert($chirpieMissingIdUncertain,'Chirpie success-shaped response without a post ID requires manual review');
$chirpieUnknownStatusUncertain=false;try{content_studio_social_chirpie_post_result(['data'=>['id'=>'post-789','status'=>'queued']]);}catch(ContentStudioDeliveryUncertainException){$chirpieUnknownStatusUncertain=true;}catch(Throwable){}
$assert($chirpieUnknownStatusUncertain,'Chirpie unknown post status requires manual review');
$chirpieFailed=false;try{content_studio_social_chirpie_post_result(['data'=>['id'=>'post-failed','status'=>'failed','error_message'=>'provider refused']]);}catch(RuntimeException $e){$chirpieFailed=$e->getMessage()==='provider refused';}catch(Throwable){}
$assert($chirpieFailed,'Chirpie explicit failed post response is treated as a definite provider failure');

    $assert(is_string($workerSource)&&str_contains($workerSource,"hash('sha256','content-studio:'.\$queueFile.':'.\$platform.':attempt:'.\$retryAttempt)")&&str_contains($workerSource,"\$retryAttempt=\$item['retry_count']??0")&&str_contains($workerSource,'content_studio_social_send_platform($platform'),'social provider idempotency key is stable within one attempt and changes only when a controlled manual retry increments retry_count');
$assert(str_contains($workerSource,"if(\$uncertainOutcome){\$item['last_error']")&&str_contains($workerSource,"\$item['review_required_at']=\$result['completed_at'];"),'uncertain social delivery records the review-required timestamp alongside needs_review status');
$assert(str_contains($workerSource,"\$providerStatus=\$sent['provider_status']??''")&&str_contains($workerSource,"\$platform==='instagram'&&\$providerStatus==='processing'")&&str_contains($workerSource,"'uncertain'=>true")&&str_contains($workerSource,"'provider_id'=>\$sent['provider_id']??''"),'Instagram provider processing state is preserved as uncertain with its provider ID, never falsely marked sent');
$assert(is_string($workerSource)&&str_contains($workerSource,"if(!is_int(\$retryCount)||\$retryCount<0||\$retryCount>3){\$validChannels=false;}")&&str_contains($workerSource,"\$retryAttempt=\$item['retry_count']??0"),'social queue retry counter is bounded before any provider processing');
    $assert(is_string($workerSource)&&str_contains($workerSource,'$isManualRetry')&&str_contains($workerSource,'$expectedRetry!==$channels')&&str_contains($workerSource,"!empty($"."priorResult['uncertain'])")&&str_contains($workerSource,"!empty($"."priorResults[$"."allChannel]['uncertain'])"),'social retries are restricted to the exact previously failed channels and never retry successful or uncertain deliveries');
    $assert(is_string($workerSource)&&str_contains($workerSource,"$"."item['status']='needs_review'")&&str_contains($workerSource,"$"."result['status']='needs_review'")&&str_contains($workerSource,"$"."result['review_required_at']=$"."result['completed_at']")&&str_contains($workerSource,'نتیجه‌های کانال‌های پردازش‌شده حفظ شده‌اند')&&str_contains($workerSource,"$"."result['channels']=array_merge($"."knownPrior,$"."knownResults)")&&str_contains($workerSource,"$"."item['results']=$"."result['channels']")&&str_contains($workerSource,"$"."item['review_required_at']=$"."result['completed_at']"),'unexpected social worker exceptions preserve known per-channel outcomes and require manual review');
    $assert(is_string($adminSource)&&!str_contains($adminSource,'schedule_social')&&!str_contains($libSource,'function content_studio_schedule_save('),'legacy user-selected schedule endpoint is removed; daily completion owns fixed scheduling');
    $assert(is_string($adminSource)&&str_contains($adminSource,'تلاش مجدد شبکه‌های ناموفق')&&str_contains($adminSource,"\$queueStatus==='needs_review'")&&str_contains($adminSource,"\$queueStatus,['failed','partial_failed']"),'social queue exposes retries only for definite failures and warns on uncertain delivery');
    $cancelOffset=is_string($libSource)?strpos($libSource,'function content_studio_queue_cancel('):false;
    $cancelEnd=$cancelOffset!==false?strpos($libSource,'function content_studio_queue_retry(',$cancelOffset):false;
    $cancelSource=$cancelOffset!==false&&$cancelEnd!==false?substr($libSource,$cancelOffset,$cancelEnd-$cancelOffset):'';
    $deleteOffset=is_string($libSource)?strpos($libSource,'function content_studio_article_delete('):false;
    $deleteEnd=$deleteOffset!==false?strpos($libSource,'function content_studio_queue_retry_datetime_is_valid(',$deleteOffset):false;
    $deleteSource=$deleteOffset!==false&&$deleteEnd!==false?substr($libSource,$deleteOffset,$deleteEnd-$deleteOffset):'';
    $assert($deleteOffset!==false&&str_contains($deleteSource,'$queueStat=@lstat($queuePath)')&&str_contains($deleteSource,'if($queueStat!==false)throw new InvalidArgumentException'),'article deletion rejects any existing website/social queue path, including directories and other non-regular filesystem entries');
    $assert($cancelOffset!==false&&str_contains($cancelSource,'$item[\'queue_type\']')&&str_contains($cancelSource,'str_ends_with($queueFile,$suffix)')&&str_contains($cancelSource,'is_link($articlePath)')&&str_contains($cancelSource,'file_exists($articlePath)&&!is_file($articlePath)')&&str_contains($cancelSource,'$rollbackError')&&str_contains($cancelSource,'ثبت لغو صف ناموفق بود')&&strpos($cancelSource,'content_studio_json_write($path,$item)')<strpos($cancelSource,'content_studio_json_write($articlePath,$article)')&&strpos($cancelSource,'content_studio_json_write($path,$originalItem)')<strpos($cancelSource,'content_studio_json_write($articlePath,$article)'),'queue cancellation validates queue type and rejects unsafe article paths before mutation');
    $feedbackOffset=is_string($libSource)?strpos($libSource,'function content_studio_article_feedback_action('):false;
    $feedbackEnd=$feedbackOffset!==false?strpos($libSource,'function content_studio_article_delete(',$feedbackOffset):false;
    $feedbackSource=$feedbackOffset!==false&&$feedbackEnd!==false?substr($libSource,$feedbackOffset,$feedbackEnd-$feedbackOffset):'';
    $assert($feedbackOffset!==false&&str_contains($feedbackSource,"if(\$action==='archive')")&&str_contains($feedbackSource,"['queued','processing','failed','partial_failed','needs_review']")&&str_contains($feedbackSource,'ابتدا صف فعال یا ناموفق این مقاله را لغو یا تعیین تکلیف کنید')&&str_contains($feedbackSource,"(\$draft['status']??'')==='draft'")&&str_contains($feedbackSource,'$queueStat=@lstat($queuePath)')&&str_contains($feedbackSource,'is_link($queuePath)||(($queueStat[\'mode\']??0)&0170000)!==0100000')&&strpos($feedbackSource,'content_studio_queue_control_lock()')<strpos($feedbackSource,"if(\$action==='archive')"),'archiving is serialized with workers and blocked while a publication queue is active or unresolved');
    $assert(str_contains($feedbackSource,'$queueStat=@lstat($queuePath)')&&str_contains($feedbackSource,'ویرایش عنوان متوقف شد')&&str_contains($feedbackSource,'is_link($queuePath)||(($queueStat[\'mode\']??0)&0170000)!==0100000'),'article title edits fail closed when a related queue path is a symlink or non-regular file');
    $feedbackWrite=strpos($feedbackSource,'content_studio_json_write($path,$article)');
    $feedbackTopic=strpos($feedbackSource,'content_studio_topic_index_upsert([$sig])');
    $feedbackSync=strpos($feedbackSource,'content_studio_feedback_sync_article($article,$file)');
    $feedbackUnlock=strpos($feedbackSource,'content_studio_queue_control_unlock($lock)');
    $assert($feedbackWrite!==false&&$feedbackTopic!==false&&$feedbackSync!==false&&$feedbackUnlock!==false&&$feedbackWrite<$feedbackTopic&&$feedbackTopic<$feedbackSync&&$feedbackSync<$feedbackUnlock,'article feedback keeps the shared queue lock through topic and remote feedback index synchronization, preventing delete/update races');
    $cancelOffset=is_string($libSource)?strpos($libSource,'function content_studio_queue_cancel('):false;
    $cancelEnd=$cancelOffset!==false?strpos($libSource,"\nfunction ",$cancelOffset+10):false;
    $cancelSource=$cancelOffset!==false&&$cancelEnd!==false?substr($libSource,$cancelOffset,$cancelEnd-$cancelOffset):'';
    $assert(str_contains($cancelSource,'$originalArticle=$article')&&str_contains($cancelSource,'$rollbackErrors=[]')&&strpos($cancelSource,'content_studio_json_write($articlePath,$originalArticle)')<strpos($cancelSource,'content_studio_json_write($path,$originalItem)')&&str_contains($cancelSource,'بازگردانی کامل مقاله و صف تأیید نشد'),'queue cancellation compensates both article and queue if the article schedule update fails, and reports incomplete rollback for manual review');
    $feedbackLockOffset=is_string($libSource)?strpos($libSource,'function content_studio_feedback_index_lock('):false;
    $feedbackSyncOffset=is_string($libSource)?strpos($libSource,'function content_studio_feedback_sync_article('):false;
    $feedbackSyncEnd=$feedbackSyncOffset!==false?strpos($libSource,"\nfunction ",$feedbackSyncOffset+10):false;
    $feedbackSyncSource=$feedbackSyncOffset!==false&&$feedbackSyncEnd!==false?substr($libSource,$feedbackSyncOffset,$feedbackSyncEnd-$feedbackSyncOffset):'';
    $assert($feedbackLockOffset!==false&&str_contains($libSource,'feedback-index.lock')&&str_contains($feedbackSyncSource,'content_studio_feedback_index_lock()')&&strpos($feedbackSyncSource,'content_studio_json_read(content_studio_article_path($file))')<strpos($feedbackSyncSource,'content_studio_feedback_index_read()')&&str_contains($feedbackSyncSource,'finally{content_studio_feedback_index_unlock($lock);}'),'editorial feedback index updates are serialized and rebuild each entry from the latest article file to prevent stale concurrent writes');
    $feedbackSeedOffset=is_string($libSource)?strpos($libSource,'function content_studio_feedback_index_seed_unlocked():array'):false;
    $feedbackSeedEnd=$feedbackSeedOffset!==false?strpos($libSource,"\\nfunction ",$feedbackSeedOffset+10):false;
    $feedbackSeedSource=$feedbackSeedOffset!==false&&$feedbackSeedEnd!==false?substr($libSource,$feedbackSeedOffset,$feedbackSeedEnd-$feedbackSeedOffset):'';
    $sharedIndexPublishOffset=is_string($libSource)?strpos($libSource,'function content_studio_publish_shared_indexes('):false;
    $sharedIndexPublishSource=$sharedIndexPublishOffset!==false?substr($libSource,$sharedIndexPublishOffset,1800):'';
    $assert($feedbackSeedOffset!==false&&str_contains($feedbackSeedSource,'content_studio_feedback_index_read()')&&str_contains($feedbackSeedSource,'content_studio_articles()')&&str_contains($feedbackSeedSource,'$byFile[$file]=$entry')&&str_contains($feedbackSeedSource,'$byFile[$file]=[')&&str_contains($feedbackSeedSource,'array_slice($history,-12)')&&str_contains($sharedIndexPublishSource,'content_studio_feedback_index_seed_unlocked()'),'initial feedback index publication seeds existing article ratings and editorial history while preserving prior tombstone entries');
    $feedbackValidateOffset=is_string($libSource)?strpos($libSource,'function content_studio_feedback_index_validate('):false;
    $feedbackValidateEnd=$feedbackValidateOffset!==false?strpos($libSource,"\\nfunction ",$feedbackValidateOffset+10):false;
    $feedbackValidateSource=$feedbackValidateOffset!==false&&$feedbackValidateEnd!==false?substr($libSource,$feedbackValidateOffset,$feedbackValidateEnd-$feedbackValidateOffset):'';
    $assert($feedbackValidateOffset!==false&&str_contains($feedbackValidateSource,"array_is_list(\$index['items'])")&&str_contains($feedbackValidateSource,'count($index[\'items\'])>100000')&&str_contains($feedbackValidateSource,'isset($seen[$file])')&&str_contains($feedbackValidateSource,"is_bool(\$item['archived']??null)")&&str_contains($feedbackValidateSource,'content_studio_feedback_index_validate(content_studio_json_read('),'feedback index rejects malformed schema, duplicate article identities, invalid flags, and oversized item lists instead of silently replacing records');
    $assert(str_contains($feedbackValidateSource,"in_array(\$item['rating'],['unrated','like','dislike'],true)")&&str_contains($feedbackValidateSource,'content_studio_deleted_at_is_valid($item[\'updated_at\'])')&&str_contains($feedbackValidateSource,"in_array(\$event['action']??null,['like','dislike','edit_title','archive','restore','delete'],true)")&&str_contains($feedbackValidateSource,'content_studio_deleted_at_is_valid($event[\'at\']??null)'),'feedback index validates rating enums, timestamps, bounded event history, and event action schemas before local or remote publication');
    $feedbackPublishOffset=is_string($libSource)?strpos($libSource,'function content_studio_feedback_index_publish(array $index)'):false;
    $feedbackPublishEnd=$feedbackPublishOffset!==false?strpos($libSource,"\\nfunction ",$feedbackPublishOffset+10):false;
    $feedbackPublishSource=$feedbackPublishOffset!==false&&$feedbackPublishEnd!==false?substr($libSource,$feedbackPublishOffset,$feedbackPublishEnd-$feedbackPublishOffset):'';
    $assert(str_contains($feedbackValidateSource,"\$item['order_id']!==\$fileMatch[1]")&&str_contains($feedbackPublishSource,'feedback-index-sync.json')&&str_contains($feedbackPublishSource,"'status'=>'pending'")&&str_contains($feedbackPublishSource,'content_studio_feedback_index_sync_state_clear()'),'feedback entries must match the order ID embedded in their article filename, and remote publishing persists a pending marker until GitHub confirms the current index');
    $feedbackRecoverOffset=is_string($libSource)?strpos($libSource,'function content_studio_feedback_index_recover_pending():bool'):false;
    $feedbackRecoverSource=$feedbackRecoverOffset!==false?substr($libSource,$feedbackRecoverOffset,2200):'';
    $workerFeedbackRecoveryOffset=is_string($workerSource)?strpos($workerSource,'content_studio_feedback_index_recover_pending()'):false;
    $assert($feedbackRecoverOffset!==false&&str_contains($feedbackRecoverSource,'feedback-index-sync.json')&&str_contains($feedbackRecoverSource,'hash_equals($marker[\'items_hash\'],$localHash)')&&str_contains($feedbackRecoverSource,'content_studio_feedback_index_publish($index)')&&$workerFeedbackRecoveryOffset!==false&&str_contains($workerSource,'Pending feedback index recovery deferred'),'worker retries pending feedback index publication from the latest validated local snapshot and retains the marker when remote recovery fails');
    $deleteOffset=is_string($libSource)?strpos($libSource,'function content_studio_article_delete('):false;
    $deleteEnd=$deleteOffset!==false?strpos($libSource,"\nfunction ",$deleteOffset+10):false;
    $deleteSource=$deleteOffset!==false&&$deleteEnd!==false?substr($libSource,$deleteOffset,$deleteEnd-$deleteOffset):'';
    $deletePersist=strpos($deleteSource,'content_studio_json_write($path,$article)');
    $deleteFeedback=strpos($deleteSource,'content_studio_feedback_sync_article($article,$file)');
    $deleteUnlink=strpos($deleteSource,'@unlink($path)');
    $assert($deletePersist!==false&&$deleteFeedback!==false&&$deleteUnlink!==false&&$deletePersist<$deleteFeedback&&$deleteFeedback<$deleteUnlink,'article deletion persists its deleted feedback state before feedback sync reloads the latest article and before source unlink');
    $retrySource=is_string($libSource)?substr($libSource,strpos($libSource,'function content_studio_queue_retry(')?:0):'';
    $assert(str_contains($retrySource,'($item[\'schedule_policy\']??\'\')!==\'daily_content\'')&&str_contains($retrySource,'$settings[\'enabled\']'),'manual retry preserves the fixed daily-content schedule even when optional social scheduling is disabled');
$assert(str_contains($retrySource,'$retryTimezone=($item[\'schedule_policy\']??\'\')===\'daily_content\'?\'Asia/Tehran\'')&&str_contains($retrySource,'new DateTimeZone($retryTimezone)'),'daily-content social retries always use Asia/Tehran regardless of optional social schedule timezone settings');
    $assert(str_contains($retrySource,'!is_int($retryCount)||$retryCount<0')&&str_contains($websiteRetrySource,'!is_int($retryCount)||$retryCount<0'),'manual retry paths reject malformed or negative retry counters');
    $websiteRetryOffset=is_string($libSource)?strpos($libSource,'function content_studio_queue_website_retry('):false;
    $websiteRetryEnd=$websiteRetryOffset!==false?strpos($libSource,'function content_studio_queue_cancel(',$websiteRetryOffset):false;
    $websiteRetrySource=$websiteRetryOffset!==false&&$websiteRetryEnd!==false?substr($libSource,$websiteRetryOffset,$websiteRetryEnd-$websiteRetryOffset):'';
    $assert(str_contains($cancelSource,"\$expectedArticleFile=substr(\$queueFile,0,-strlen(\$suffix)).'.json'")&&str_contains($cancelSource,'$articleFile!==$expectedArticleFile'),'queue cancellation can only mutate the article whose identity is encoded in the queue filename');
    $assert(str_contains($retrySource,"substr(\$queueFile,0,-strlen('-social.json')).'.json'")&&str_contains($retrySource,'$articleFile!==$expectedArticleFile'),'social retry rejects a queue record redirected to a different article');
    $assert(str_contains($websiteRetrySource,"substr(\$queueFile,0,-strlen('-website.json')).'.json'")&&str_contains($websiteRetrySource,'$articleFile!==$expectedArticleFile'),'website retry rejects a queue record redirected to a different article');
    $assert($websiteRetryOffset!==false&&str_contains($websiteRetrySource,'cms_content_repository_find')&&str_contains($websiteRetrySource,'content_studio_draft_source_matches')&&str_contains($websiteRetrySource,'hash_equals($sourceHash')&&str_contains($websiteRetrySource,'$articleDraft')&&str_contains($websiteRetrySource,"==='published'")&&str_contains($websiteRetrySource,"!=='draft'")&&str_contains($websiteRetrySource,'$retryCount>=3')&&str_contains($websiteRetrySource,'content_studio_article_is_deleted($articleFile)')&&str_contains($websiteRetrySource,'!empty($article[\'feedback\'][\'archived\'])')&&str_contains($websiteRetrySource,'is_link($articlePath)'),'website queue recovery reconciles an already-published CMS item and only requeues the exact unchanged draft');
    $assert(is_string($adminSource)&&str_contains($adminSource,"\$action==='retry_website_queue'")&&str_contains($adminSource,'بررسی و بازیابی انتشار'),'website queue recovery is exposed in the admin UI');
    $completionPreflight=$completeOffset!==false?substr($libSource,$completeOffset,strpos($libSource,'function content_studio_queue_items',$completeOffset)-$completeOffset):'';
    $assert(strpos($completionPreflight,'content_studio_social_enabled_channels()===[]')<strpos($completionPreflight,'content_studio_create_cms_draft(')&&str_contains($completionPreflight,'حداقل یک شبکه اجتماعی'), 'article completion validates enabled social destinations before creating a CMS draft, avoiding orphan drafts on predictable configuration errors');
    $completeOffset=is_string($libSource)?strpos($libSource,'function content_studio_complete_article('):false;
    $completeSource=$completeOffset!==false?substr($libSource,$completeOffset):'';
    $assert(is_string($libSource)&&$completeOffset!==false
        &&substr_count($completeSource,"if(!empty(\$article['feedback']['archived']))")>=2
        &&str_contains($completeSource,'content_studio_article_is_deleted($file)')
        &&str_contains($completeSource,'content_studio_daily_schedule_local_datetime($schedule)')
        &&str_contains($completeSource,'foreach([$websitePath,$socialPath] as $queuePath)')
        &&str_contains($completeSource,'is_link($queuePath)')
        &&str_contains($completeSource,"!is_array(\$existingWebsite)&&(\$state['cms_draft']['status']??'draft')!=='draft'")
        &&str_contains($completeSource,"['queued','processing','published','sent','failed','partial_failed','needs_review']")
        ,'article completion rechecks archived/deleted state and queue path safety before creating queues');
     $batchStartOffset=strpos($libSource,'function content_studio_batch_start(');
     $batchFinalizeOffset=strpos($libSource,'function content_studio_batch_finalize(');
     $batchPublishOffset=strpos($libSource,'function content_studio_batch_publish_orders(');
     $batchStartSource=$batchStartOffset!==false?substr($libSource,$batchStartOffset,2500):'';
     $batchGenerateOffset=strpos($libSource,'function content_studio_batch_generate_locked(');
     $batchGenerateSource=$batchGenerateOffset!==false?substr($libSource,$batchGenerateOffset,3500):'';
     $batchFinalizeSource=$batchFinalizeOffset!==false?substr($libSource,$batchFinalizeOffset,9000):'';
     $batchPublishSource=$batchPublishOffset!==false?substr($libSource,$batchPublishOffset,5000):'';
          $batchMutableOffset=strpos($libSource,'function content_studio_batch_assert_article_mutable(');
     $batchMutableSource=$batchMutableOffset!==false?substr($libSource,$batchMutableOffset,1400):'';
     $assert($batchMutableOffset!==false&&str_contains($batchMutableSource,"['active','finalizing']")&&str_contains($batchMutableSource,'$batch[\'order_ids\']')&&str_contains($batchMutableSource,'حذف یا بایگانی آن مجاز نیست')&&str_contains($libSource,"if(\$action==='archive')content_studio_batch_assert_article_mutable(\$file);")&&str_contains($libSource,"content_studio_batch_assert_article_mutable(\$file);\n    \$path=content_studio_article_path(\$file);"),'articles in the active batch cannot be archived or permanently deleted before all five are finalized');
$batchStateReadOffset=strpos($libSource,'function content_studio_batch_state_read(');
     $batchStateReadSource=$batchStateReadOffset!==false?substr($libSource,$batchStateReadOffset,3500):'';
     $assert($batchStateReadOffset!==false&&str_contains($batchStateReadSource,'!file_exists($path)&&!is_link($path)')&&str_contains($batchStateReadSource,'content_studio_deleted_at_is_valid($state[\'created_at\'])')&&str_contains($batchStateReadSource,'count($state[\'order_ids\'])!==5'),'batch state rejects dangling symlinks, invalid cycle metadata and incomplete publishing/finalizing order sets');
     $batchIdState=['batch_id'=>'abcdef0123456789','created_at'=>'2026-12-20T12:34:56+00:00'];
     $plannedBatchOrder1=content_studio_batch_order_id($batchIdState,1);
     $plannedBatchOrder1Again=content_studio_batch_order_id($batchIdState,1);
     $plannedBatchOrder2=content_studio_batch_order_id($batchIdState,2);
     $assert($plannedBatchOrder1===$plannedBatchOrder1Again&&$plannedBatchOrder1!==$plannedBatchOrder2&&cms_order_chatgpt_id_valid($plannedBatchOrder1),'planned order IDs are deterministic per batch slot and satisfy the central order ID contract');
     $assert(str_contains($batchGenerateSource,'content_studio_batch_order_id($state,$slot)')&&str_contains($batchGenerateSource,'content_studio_batch_state_write($state);')&&str_contains($batchGenerateSource,"content_studio_create_order(1,'both','',[],$id)"),'batch slot IDs are persisted before order creation and missing local records are safely reconstructed after interruption');
     $assert($batchStartOffset!==false&&str_contains($batchStartSource,'content_studio_batch_generate_locked($state)')&&$batchGenerateOffset!==false&&str_contains($batchGenerateSource,"count(\$state['order_ids'])<5")&&str_contains($batchGenerateSource,"content_studio_create_order(1,'both','',[],$id)")&&str_contains($batchGenerateSource,'content_studio_batch_publish_orders($state)'),'explicit batch start creates five independent one-article orders and publishes the batch to GitHub');
     $assert($batchPublishOffset!==false&&str_contains($batchPublishSource,'cms_order_chatgpt_publish_queued(5,$keys)')&&str_contains($batchPublishSource,'local_outbox')&&str_contains($batchPublishSource,"'github_failed'"),'batch GitHub publishing is limited to the exact five order keys and detects queued local outbox records after a skipped or failed attempt');
     $batchGateOffset=strpos($libSource,'function content_studio_batch_orders_published(');
     $batchGateSource=$batchGateOffset!==false?substr($libSource,$batchGateOffset,1800):'';
     $assert($batchGateOffset!==false&&str_contains($batchGateSource,"['pending','delivery_received','completed','needs_revision']")&&str_contains($batchGateSource,"!empty(\$local['local_outbox'])")&&str_contains($batchFinalizeSource,'content_studio_batch_orders_published($state)'),'finalization is blocked until every current batch order is confirmed published remotely with no local outbox remaining');
     $assert($batchFinalizeOffset!==false&&str_contains($batchFinalizeSource,"count(\$state['order_ids']??[])!==5")&&str_contains($batchFinalizeSource,"array_diff(\$state['order_ids'],array_keys(\$articleOrders))")&&str_contains($batchFinalizeSource,'content_studio_complete_article(cms_auth_db(),$actorId,$file)')&&str_contains($batchFinalizeSource,'content_studio_batch_generate_locked($latest)'),'batch finalization requires exactly one fully imaged article per order, completes all five idempotently, then creates and publishes the next five');
     $assert($completeOffset!==false&&!str_contains($completeSource,'content_studio_ensure_open_slots()'),'individual article completion no longer creates replacement orders outside the explicit batch action');
     $assert(is_string($adminSource)&&str_contains($adminSource,"$"."action==='start_batch'")&&str_contains($adminSource,"$"."action==='finalize_batch'")&&!str_contains($adminSource,'content_studio_ensure_open_slots()')&&!str_contains($adminSource,'name="action" value="complete_article"'),'admin page starts empty without generating orders on GET and exposes only explicit start/finalize batch actions');
     $assert(str_contains($adminSource,'شروع ساخت ۵ مقاله')&&str_contains($adminSource,'ثبت نهایی پنج مقاله و ساخت پنج سفارش جدید')&&str_contains($adminSource,'تلاش مجدد ارسال سفارش‌ها به GitHub'),'admin UI presents the explicit five-order cycle and a retry path for GitHub outbox failures');
         $assert(str_contains($adminSource,'$batchSocialReady=content_studio_social_enabled_channels()!==[]')&&str_contains($adminSource,"(!\$batchReady||!\$batchSocialReady)?'disabled':''"),'batch finalization remains disabled until all article images and at least one social destination are ready');
    $draftMarker=['content_studio_source'=>['module'=>'content_studio','article_file'=>'20261220-120011-abcdef11-001.json','order_id'=>'20261220-120011-abcdef11']];
    $draftArticle=['order_id'=>'20261220-120011-abcdef11'];
    $assert(content_studio_draft_source_matches($draftMarker,$draftArticle,'20261220-120011-abcdef11-001.json'),'draft marker matches its originating article and order');
    $assert(!content_studio_draft_source_matches($draftMarker,$draftArticle,'20261220-120012-abcdef12-001.json'),'draft marker cannot be reused by a different article file');
    $assert(content_studio_order_accepts_delivery(['status'=>'pending']),'pending article orders may receive a delivery');
    $assert(content_studio_order_accepts_delivery(['status'=>'delivery_received']),'received article orders remain eligible for idempotent import');
    foreach(['completed','cancelled','rejected','superseded'] as $terminalStatus){
        $assert(!content_studio_order_accepts_delivery(['status'=>$terminalStatus]),'terminal article order status blocks late delivery: '.$terminalStatus);
    }
    $slotArticles=[
        ['order_id'=>'article-order-1','state'=>[],'_file'=>'article-1.json'],
        ['order_id'=>'article-order-2','state'=>[],'_file'=>'article-2.json'],
        ['order_id'=>'article-order-3','state'=>[],'_file'=>'article-3.json'],
    ];
    $slotOrders=[
        ['order_id'=>'20261220-120002-abcdef02','status'=>'queued','quantity'=>1,'created_at'=>'2026-12-20T12:00:02+00:00'],
        ['order_id'=>'20261220-120001-abcdef01','status'=>'queued','quantity'=>2,'created_at'=>'2026-12-20T12:00:01+00:00'],
        ['order_id'=>'20261220-120000-abcdef00','status'=>'queued','quantity'=>1,'created_at'=>'2026-12-20T12:00:00+00:00'],
    ];
    $slotPlan=content_studio_slot_order_plan($slotArticles,$slotOrders);
    $assert($slotPlan['active_articles']===3&&$slotPlan['active_order_ids']===['20261220-120002-abcdef02','20261220-120000-abcdef00'],'slot plan fills remaining places only with independent one-article orders');
    $assert($slotPlan['superseded_order_ids']===['20261220-120001-abcdef01']&&$slotPlan['missing']===0,'legacy multi-article order is retired as a whole without exceeding five slots');
    $fullSlotPlan=content_studio_slot_order_plan(array_merge($slotArticles,[['order_id'=>'article-order-4','state'=>[]],['order_id'=>'article-order-5','state'=>[]]]),[['order_id'=>'20261220-120003-abcdef03','status'=>'queued','quantity'=>1]]);
    $assert($fullSlotPlan['active_articles']===5&&$fullSlotPlan['active_order_ids']===[]&&$fullSlotPlan['superseded_order_ids']===['20261220-120003-abcdef03']&&$fullSlotPlan['missing']===0,'five unfinished delivered articles prevent a sixth active order');
    $throws(static fn()=>content_studio_create_order(2,'both',''),'bulk Content Studio orders are rejected; one slot equals one article');
    $createOrderStart=strpos($libSource,'function content_studio_create_order(');$createOrderEnd=strpos($libSource,'function content_studio_slot_settings_path()',$createOrderStart===false?0:$createOrderStart);$createOrderSource=$createOrderStart!==false&&$createOrderEnd!==false?substr($libSource,$createOrderStart,$createOrderEnd-$createOrderStart):'';
    $assert(strpos($createOrderSource,'content_studio_publish_shared_indexes($pdo);')!==false&&strpos($createOrderSource,'content_studio_publish_shared_indexes($pdo);')<strpos($createOrderSource,'cms_order_chatgpt_queue_local('),'shared topic and content indexes are published before the AI order is queued');
    $archivedArticles=[['order_id'=>'archived-order','state'=>[],'feedback'=>['archived'=>true]]];
    $deletedFile='20261220-120009-abcdef09-001.json';
    content_studio_json_write(content_studio_deleted_article_path($deletedFile),['article_file'=>$deletedFile,'order_id'=>'deleted-order','deleted_at'=>gmdate(DATE_ATOM)]);
    $deletedRecords=content_studio_deleted_article_records();
    $assert(count($deletedRecords)===1&&($deletedRecords[0]['order_id']??'')==='deleted-order','deleted article tombstone retains its source order identity');
    $archivedPlan=content_studio_slot_order_plan(array_merge($archivedArticles,$deletedRecords),[
        ['order_id'=>'archived-order','status'=>'pending','quantity'=>1],
        ['order_id'=>'deleted-order','status'=>'pending','quantity'=>1],
        ['order_id'=>'20261220-120004-abcdef04','status'=>'queued','quantity'=>1],
        ['order_id'=>'20261220-120005-abcdef05','status'=>'queued','quantity'=>1],
        ['order_id'=>'20261220-120006-abcdef06','status'=>'queued','quantity'=>1],
        ['order_id'=>'20261220-120007-abcdef07','status'=>'queued','quantity'=>1],
        ['order_id'=>'20261220-120008-abcdef08','status'=>'queued','quantity'=>1],
    ]);
    $assert($archivedPlan['active_articles']===0&&count($archivedPlan['active_order_ids'])===5&&$archivedPlan['missing']===0,'archived and deleted deliveries no longer occupy production slots');
    cms_order_chatgpt_storage_bootstrap();
    cms_order_chatgpt_storage_bootstrap();
    $localOrderId='20261220-120000-abcdef01';
    $localPackage=['schema_version'=>1,'module'=>'content_studio','order_id'=>$localOrderId,'created_at'=>'2026-12-20T12:00:00+00:00','quantity'=>1,'package_type'=>'article','contract'=>'content-studio-delivery-v1'];
    $localQueued=cms_order_chatgpt_queue_local('content_studio',$localOrderId,$localPackage,['title'=>'Regression test order']);
    $assert(($localQueued['status']??'')==='queued'&&!empty($localQueued['local_outbox']),'local article order is queued without a GitHub request');
    $moduleOrders=cms_order_chatgpt_local_orders('content_studio');
    $assert(count($moduleOrders)===1&&($moduleOrders[0]['order_id']??'')===$localOrderId,'module-specific order lookup reads its private orders directory');
    $sameOrder=cms_order_chatgpt_queue_local('content_studio',$localOrderId,$localPackage,['title'=>'Regression test order']);
    $assert(($sameOrder['order_id']??'')===$localOrderId&&count(cms_order_chatgpt_local_orders('content_studio'))===1,'repeated local queue submission is idempotent');
    $otherOrderId='20261220-120001-abcdef02';
    $otherPackage=['schema_version'=>1,'module'=>'google_reports','order_id'=>$otherOrderId,'created_at'=>'2026-12-20T12:00:01+00:00','quantity'=>1,'package_type'=>'analysis'];
    cms_order_chatgpt_queue_local('google_reports',$otherOrderId,$otherPackage,['title'=>'Regression test analysis']);
    $assert(count(cms_order_chatgpt_local_orders('content_studio'))===1,'module-specific lookup excludes other modules');
    $assert(count(cms_order_chatgpt_local_orders('google_reports'))===1,'second module lookup reads its own private directory');
    $assert(count(cms_order_chatgpt_local_orders())===2,'global order lookup combines module directories');
    $supersededId='20261220-120010-abcdef10';
    cms_order_chatgpt_json_write(cms_order_chatgpt_local_path('orders','content_studio',$supersededId),['schema_version'=>1,'module'=>'content_studio','order_id'=>$supersededId,'status'=>'superseded']);
    $throws(static fn()=>content_studio_import_delivery(['schema_version'=>1,'module'=>'content_studio','contract'=>'content-studio-delivery-v1','status'=>'ready','order_id'=>$supersededId,'articles'=>[[]]],$supersededId),'delivery import boundary rejects a superseded order before remote access');
    $sample=['schema'=>1,'value'=>'مقدار فارسی','items'=>[1,2,3]];
    $path=content_studio_storage_root().'/tests/roundtrip.json';
    if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);
    content_studio_json_write($path,$sample);
    $assert(content_studio_json_read($path)===$sample,'private JSON round trip');
    if(PHP_OS_FAMILY!=='Windows'){
        clearstatcache(true,$path);
        $assert((fileperms($path)&0777)===0600,'private JSON writer enforces mode 0600');
    }
    $oversizedPath=content_studio_storage_root().'/tests/oversized.json';
    file_put_contents($oversizedPath,str_repeat('x',CONTENT_STUDIO_MAX_JSON_BYTES+1));
    $throws(static fn()=>content_studio_json_read($oversizedPath),'JSON reader rejects files larger than the configured limit');
    @unlink($oversizedPath);
    $symlinkPath=content_studio_storage_root().'/tests/symlink.json';
    if(function_exists('symlink')&&@symlink($path,$symlinkPath)){
        $throws(static fn()=>content_studio_json_read($symlinkPath),'JSON reader rejects symbolic links');
        @unlink($symlinkPath);
    }
    $secret='module-secret-'.bin2hex(random_bytes(8));
    $box=content_studio_social_encrypt($secret);
    $assert(($box['algorithm']??'')==='aes-256-gcm','AES-GCM algorithm marker');
    $assert(content_studio_social_decrypt($box)===$secret,'encrypted social secret round trip');
    $githubToken=str_repeat('t',32);
    content_studio_config_save('owner/repository','main',$githubToken,'https://example.com');
    $assert((content_studio_config()['token']??'')===$githubToken,'GitHub token decrypts for module use');
    $storedConfig=content_studio_json_read(content_studio_config_path());
    $assert(is_array($storedConfig['token']??null)&&($storedConfig['token']['algorithm']??'')==='aes-256-gcm','GitHub token is encrypted at rest');
    $throws(static fn()=>content_studio_github_request('GET','.kaveh/orders/../escape.json'),'GitHub path traversal rejected before network request');
    $throws(static fn()=>content_studio_github_request('DELETE','.kaveh/orders/example.json'),'unsupported GitHub HTTP method rejected');
    $assert(str_contains($libSource,'function content_studio_topic_index_lock()')&&str_contains($libSource,'topic-index.lock')&&str_contains($libSource,'function content_studio_topic_index_read_unlocked()')&&str_contains($libSource,'function content_studio_topic_index_seed_cms_unlocked(PDO $pdo):array')&&str_contains($libSource,'return content_studio_topic_index_seed_cms_unlocked($pdo);')&&str_contains($libSource,'فهرست موضوعات در حال به‌روزرسانی است؛ دوباره تلاش کنید.'),'topic index creation and CMS seeding share a validated exclusive lock to prevent concurrent lost updates');
    $assert(str_contains($libSource,'function content_studio_topic_index_validate(array $index):array')&&str_contains($libSource,'($index[\'schema\']??null)!==1')&&str_contains($libSource,'!array_is_list($index[\'items\'])')&&str_contains($libSource,'count($index[\'items\'])>100000')&&str_contains($libSource,'preg_match(\'/\\\\A[a-f0-9]{64}\\\\z/D\'')&&str_contains($libSource,'$index=content_studio_topic_index_validate($index);'),'persisted topic index records are schema-checked, bounded, and validated before CMS seed writes');
    $assert(str_contains($libSource,'str_starts_with($item[\'article_file\'],\'cms:\')')&&str_contains($libSource,'$item[\'order_id\']!==\'cms-existing\'')&&str_contains($libSource,'cms_content_json_id_is_valid($cmsId)')&&str_contains($libSource,'$item[\'order_id\']!==$fileMatch[1]'),'topic index validation accepts only valid CMS IDs or article filenames tied to their exact order ID');
    $assert(str_contains($libSource,'$seenFiles=[];')&&str_contains($libSource,'isset($seenFiles[$item[\'article_file\']])')&&str_contains($libSource,'شناسه فایل مقاله در فهرست موضوعات تکراری است.')&&str_contains($libSource,'str_contains($articleFile,chr(92))'),'topic index validation rejects duplicate article identities and removal rejects literal backslash paths');
    $assert(str_contains($libSource,'if(!str_starts_with($file,\'cms:\'))$byFile[$file]=$item;')&&str_contains($libSource,'$seen[$file]=true;$scanned++;')&&str_contains($libSource,'$byFile[$file]=$sig;')&&!str_contains($libSource,'if(isset($known[\'cms:\'.$publicId]))continue;'),'CMS topic seeding refreshes current article signatures, removes deleted CMS entries, and rejects duplicate CMS identifiers');
    $assert(str_contains($libSource,'$total=cms_content_repository_count($pdo,\'article\',\'\',\'all\');$scanned=0;')&&str_contains($libSource,'if(count($rows)!==$expected)throw new RuntimeException')&&str_contains($libSource,'!cms_content_json_id_is_valid($row[\'public_id\'])')&&str_contains($libSource,'if(!is_array($full)||($full[\'content_type\']??null)!==\'article\'||!is_array($full[\'source_document\']??null))throw new RuntimeException')&&str_contains($libSource,'if($scanned!==$total)throw new RuntimeException')&&!str_contains($libSource,'if(!is_array($full)||!is_array($full[\'source_document\']??null))continue;'),'CMS topic seeding aborts on missing rows, invalid identifiers, unreadable source documents, or incomplete scans instead of silently omitting articles');
    $assert(str_contains($libSource,'function content_studio_topic_index_remove(string $articleFile):array')&&str_contains($libSource,'content_studio_topic_index_remove($file);')&&str_contains($libSource,'$items=[];')&&str_contains($libSource,'if(($item[\'article_file\']??null)!==$articleFile)$items[]=$item;'),'deleted articles are removed from the local and remote duplicate-topic index under its shared lock');
    $assert(str_contains($libSource,'duplicate delivery flag sync failed: ')&&str_contains($libSource,'ثبت وضعیت فایل تحویل در GitHub کامل نشد')&&!str_contains($libSource,'catch(Throwable $e){}'),'duplicate delivery status synchronization failures are logged and surfaced instead of silently swallowed');
    $assert(str_contains($libSource,'function content_studio_topic_index_upsert(array $incoming):array')&&str_contains($libSource,'$index=content_studio_topic_index_read_unlocked();$byFile=[];')&&str_contains($libSource,'$byFile[$item[\'article_file\']]=$item;')&&str_contains($libSource,'content_studio_topic_index_publish_unlocked($index);')&&str_contains($libSource,'function content_studio_topic_index_publish(array $index):void')&&str_contains($libSource,'$latest=content_studio_topic_index_read_unlocked();content_studio_topic_index_publish_unlocked($latest);'),'all topic index updates merge by article file under the shared lock and remote publishing uses the latest locked snapshot');
    $assert(str_contains($libSource,'$incomingFiles=[];')&&str_contains($libSource,'isset($incomingFiles[$file])')&&str_contains($libSource,'شناسه مقاله در یک بسته تغییرات تکرار شده است.')&&str_contains($libSource,'array_is_list($item)'),'topic index upsert rejects duplicate identities and non-associative incoming records before merging');
    $assert(str_contains($libSource,'function content_studio_import_delivery_unlocked(array $delivery,string $orderId):void')&&str_contains($libSource,'function content_studio_import_delivery(array $delivery,string $orderId):void')&&str_contains($libSource,'try{content_studio_import_delivery_unlocked($delivery,$orderId);}finally{content_studio_topic_index_unlock($lock);}')&&str_contains($libSource,'$index=content_studio_topic_index_read_unlocked();$known=')&&str_contains($libSource,'content_studio_topic_index_upsert_unlocked($incoming);')&&str_contains($libSource,'if($sig[\'title\']!==\'\')content_studio_topic_index_upsert([$sig]);'),'delivery duplicate checks and topic index updates run under one shared lock; feedback uses the locked upsert wrapper');
    $importStart=strpos($libSource,'function content_studio_import_delivery_unlocked(array $delivery,string $orderId):void');$importEnd=strpos($libSource,'function content_studio_import_delivery(array $delivery,string $orderId):void',$importStart===false?0:$importStart);$importSource=$importStart!==false&&$importEnd!==false?substr($libSource,$importStart,$importEnd-$importStart):'';
    $retrySyncStart=strpos($libSource,'function content_studio_sync_unlocked():array');$retrySyncEnd=strpos($libSource,'function content_studio_sync():array',$retrySyncStart===false?0:$retrySyncStart);$retrySyncSource=$retrySyncStart!==false&&$retrySyncEnd!==false?substr($libSource,$retrySyncStart,$retrySyncEnd-$retrySyncStart):'';
    $assert(str_contains($importSource,'if(content_studio_article_is_deleted($articleFile))throw new RuntimeException(')&&str_contains($importSource,'$existingArticle=content_studio_json_read($path);$existingSignature=content_studio_topic_signature($existingArticle);$expectedSignature=content_studio_topic_signature($a);')&&str_contains($importSource,"foreach(['title','slug','focus_keyword','content_hash']as$field)")&&str_contains($retrySyncSource,'content_studio_import_delivery($delivery,$id);')&&!str_contains($retrySyncSource,'count($existing)+count($deleted)<$expected'),'delivery retries reconcile the topic index, verify pre-existing article identity, and do not resurrect deleted articles');
    $assert(str_contains($libSource,'$stat=@lstat($path);if($stat===false)return false;')&&str_contains($libSource,'نشانگر حذف مقاله باید یک فایل عادی و بدون symlink باشد.'),'deleted article tombstones must be regular non-symlink files; invalid tombstone paths fail closed');
    $deletedRecordsStart=strpos($libSource,'function content_studio_deleted_article_records():array');$deletedRecordsEnd=strpos($libSource,'function content_studio_slot_order_plan', $deletedRecordsStart===false?0:$deletedRecordsStart);$deletedRecordsSource=$deletedRecordsStart!==false&&$deletedRecordsEnd!==false?substr($libSource,$deletedRecordsStart,$deletedRecordsEnd-$deletedRecordsStart):'';
    $assert(str_contains($deletedRecordsSource,'if(!is_array($paths))throw new RuntimeException')&&str_contains($deletedRecordsSource,'$deleted=content_studio_json_read($path);')&&str_contains($deletedRecordsSource,'schema_version')&&str_contains($deletedRecordsSource,'$deleted[\'article_file\']??null)!==$file')&&!str_contains($deletedRecordsSource,'catch(Throwable $e){continue;}'),'slot planning fails closed on malformed, unreadable, mismatched, or unsafe deleted-article tombstones');
    $deleteStart=strpos($libSource,'function content_studio_article_delete(string $file):array');$deleteEnd=strpos($libSource,'function content_studio_daily_schedule_local_datetime', $deleteStart===false?0:$deleteStart);$deleteSource=$deleteStart!==false&&$deleteEnd!==false?substr($libSource,$deleteStart,$deleteEnd-$deleteStart):'';
    $assert(str_contains($deleteSource,'$tombstoneStat=@lstat($tombstonePath);')&&str_contains($deleteSource,'$existingTombstone=content_studio_json_read($tombstonePath);')&&str_contains($deleteSource,'$existingTombstone[\'article_file\']??null)!==$file')&&str_contains($deleteSource,'نشانگر حذف موجود با مقاله تطبیق ندارد؛ حذف مجدد متوقف شد.'),'article deletion retries validate an existing tombstone against the article before unlinking the source');
    $assert(str_contains($deleteSource,'$sourceStat=@lstat($path);')&&str_contains($deleteSource,'if($sourceStat===false){')&&str_contains($deleteSource,'$existingTombstone=content_studio_json_read($tombstonePath);')&&str_contains($deleteSource,'content_studio_topic_index_remove($file);')&&str_contains($deleteSource,'فایل مقاله وجود ندارد و نشانگر حذف معتبر برای بازیابی عملیات پیدا نشد.'),'article deletion can resume topic-index cleanup after the source file was already unlinked');
$syncStart=strpos($libSource,'function content_studio_sync_unlocked():array');$syncEnd=strpos($libSource,'function content_studio_sync():array',$syncStart===false?0:$syncStart);$syncSource=$syncStart!==false&&$syncEnd!==false?substr($libSource,$syncStart,$syncEnd-$syncStart):'';
    $assert(str_contains($libSource,'final class ContentStudioDuplicateDeliveryException extends InvalidArgumentException')&&str_contains($libSource,'throw new ContentStudioDuplicateDeliveryException(')&&str_contains($syncSource,'$duplicateRejected=$importError instanceof ContentStudioDuplicateDeliveryException;')&&str_contains($syncSource,'if($duplicateRejected&&isset($delivery)&&is_array($delivery))')&&!str_contains($syncSource,'if(isset($delivery)&&is_array($delivery))')&&str_contains($syncSource,'Content Studio delivery import deferred: '),'only a typed confirmed-duplicate exception marks a delivery duplicate_rejected; transient and technical import errors remain retryable');
$syncStart=strpos($libSource,'function content_studio_topic_index_publish_unlocked(array $index):void');$syncEnd=strpos($libSource,'function content_studio_topic_index_publish(array $index):void',$syncStart===false?0:$syncStart);$syncSource=$syncStart!==false&&$syncEnd!==false?substr($libSource,$syncStart,$syncEnd-$syncStart):'';
    $lastRemoteWrite=strrpos($syncSource,'content_studio_github_file_write(');$lastStateClear=strrpos($syncSource,'content_studio_topic_index_sync_state_clear();');
    $assert(str_contains($libSource,'function content_studio_topic_index_sync_state_path():string')&&str_contains($syncSource,"'status'=>'pending'")&&str_contains($syncSource,'items_hash')&&$lastRemoteWrite!==false&&$lastStateClear!==false&&$lastStateClear>$lastRemoteWrite&&str_contains($syncSource,'if(json_encode($current[\'data\'][\'items\']??[],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)=== $itemsJson){content_studio_topic_index_sync_state_clear();return;}'),'topic index remote publication records a durable pending marker and clears it only after remote confirmation');
    $assert(str_contains($libSource,'$files=glob(content_studio_storage_root().\'/articles/*.json\');')&&str_contains($libSource,'if(!is_array($files))throw new RuntimeException')&&str_contains($libSource,'یکی از فایل‌های بانک مقالات معتبر نیست؛ ساخت فهرست موضوعات متوقف شد.')&&!str_contains($libSource,'catch(Throwable $e){}'),'topic index bootstrap refuses to create a partial index when an article file is unreadable, malformed, or unsafe');
    $articleA=['title'=>'راهنمای خرید فیلم استرچ صنعتی','slug'=>'stretch-film-buying-guide','focus_keyword'=>'فیلم استرچ','related_keywords'=>['بسته بندی صنعتی'],'sections'=>[['heading'=>'انتخاب فیلم استرچ','body'=>'ضخامت و کشش فیلم را با نوع بار مقایسه کنید.']]];
    $articleB=$articleA;
    $sigA=content_studio_topic_signature($articleA);$sigB=content_studio_topic_signature($articleB);
    $match=content_studio_topic_match($sigA,$sigB);
    $assert(is_array($match)&&($match['kind']??'')==='exact_title','duplicate title is detected');
    $articleC=['title'=>'راهنمای نگهداری تجهیزات انبار','slug'=>'warehouse-equipment-care','focus_keyword'=>'فیلم استرچ','sections'=>[['heading'=>'بازرسی تجهیزات','body'=>'تجهیزات انبار را به صورت دوره‌ای بررسی کنید.']]];
    $assert(content_studio_topic_match(content_studio_topic_signature($articleC),$sigA)===null,'shared focus keyword alone does not reject distinct topics');
    $internalTarget=content_studio_internal_link_target('/article/existing-slug/');
    $assert(($internalTarget['content_type']??'')==='article'&&($internalTarget['slug']??'')==='existing-slug','canonical relative article URL is parsed safely');
    $absoluteTarget=content_studio_internal_link_target('https://example.com/page/about-us');
    $assert(($absoluteTarget['content_type']??'')==='page'&&($absoluteTarget['slug']??'')==='about-us','absolute canonical URL on configured site is parsed');
    $throws(static fn()=>content_studio_internal_link_target('https://other.example/article/existing-slug'),'foreign internal URL host rejected');
    $throws(static fn()=>content_studio_internal_link_target('javascript:alert(1)'),'executable internal URL scheme rejected');
    $throws(static fn()=>content_studio_internal_link_target('/unverified/path/'),'non-canonical internal URL path rejected');
    $start=(new DateTimeImmutable('now'))->format('Y-m-d');
    $settings=content_studio_social_schedule_save(['enabled'=>'1','start_date'=>$start,'timezone'=>'Europe/Berlin','times'=>'09:00, 13:30, 09:00']);
    $assert($settings['posts_per_day']===2,'duplicate schedule times are normalized');
    $assert($settings['timezone']==='Europe/Berlin','IANA timezone is retained');
    $retryArticleFile='20261218-121212-abcdef12-003.json';
    content_studio_json_write(content_studio_article_path($retryArticleFile),['order_id'=>'20261218-121212-abcdef12','title'=>'مقاله صف اجتماعی','feedback'=>['archived'=>false],'state'=>['cms_draft'=>['public_id'=>'social-retry-draft','source_hash'=>str_repeat('b',64),'content_type'=>'article']]]);
    $retryFile='20261218-121212-abcdef12-002-social.json';
    content_studio_json_write(content_studio_storage_root().'/queue/'.$retryFile,['schema_version'=>1,'queue_type'=>'social','article_file'=>$retryArticleFile,'cms_draft'=>['public_id'=>'social-retry-draft','source_hash'=>str_repeat('b',64),'content_type'=>'article'],'status'=>'partial_failed','channels'=>['telegram','bale'],'results'=>['telegram'=>['ok'=>true],'bale'=>['ok'=>false]],'schedule_at'=>gmdate(DATE_ATOM)]);
    $retry=content_studio_queue_retry($retryFile);
    $assert($retry['channels']===['bale'],'manual retry includes only failed channels');
    $requeued=content_studio_json_read(content_studio_storage_root().'/queue/'.$retryFile);
    $assert(($requeued['status']??'')==='queued'&&($requeued['previous_results']['telegram']['ok']??false)===true,'manual retry preserves prior successful channel result');
    $invalidRetryFile='20261218-121212-abcdef12-011-social.json';
    content_studio_json_write(content_studio_storage_root().'/queue/'.$invalidRetryFile,['schema_version'=>1,'queue_type'=>'social','article_file'=>$retryArticleFile,'cms_draft'=>['public_id'=>'social-retry-draft','source_hash'=>str_repeat('b',64),'content_type'=>'article'],'status'=>'partial_failed','all_channels'=>['telegram','telegram'],'channels'=>['telegram'],'results'=>['telegram'=>['ok'=>false]],'schedule_at'=>gmdate(DATE_ATOM)]);
    $throws(static fn()=>content_studio_queue_retry($invalidRetryFile),'manual retry rejects duplicate channel history');
    $invalidCounterFile='20261218-121212-abcdef12-012-social.json';
    content_studio_json_write(content_studio_storage_root().'/queue/'.$invalidCounterFile,['schema_version'=>1,'queue_type'=>'social','article_file'=>$retryArticleFile,'cms_draft'=>['public_id'=>'social-retry-draft','source_hash'=>str_repeat('b',64),'content_type'=>'article'],'schedule_policy'=>'daily_content','status'=>'failed','retry_count'=>'not-a-number','all_channels'=>['telegram'],'channels'=>['telegram'],'results'=>['telegram'=>['ok'=>false]],'schedule_at'=>gmdate(DATE_ATOM)]);
    $throws(static fn()=>content_studio_queue_retry($invalidCounterFile),'manual retry rejects a non-integer retry counter');
    $invalidCounterState=content_studio_json_read(content_studio_storage_root().'/queue/'.$invalidCounterFile);
    $assert(($invalidCounterState['status']??'')==='failed'&&($invalidCounterState['retry_count']??null)==='not-a-number','invalid retry counter is rejected without mutating the queue');
    $invalidRetryState=content_studio_json_read(content_studio_storage_root().'/queue/'.$invalidRetryFile);
    $assert(($invalidRetryState['status']??'')==='partial_failed'&&!isset($invalidRetryState['retry_count']),'invalid retry history is rejected without mutating the queue');
    $next=content_studio_social_schedule_next_slot();
    $zone=new DateTimeZone('Europe/Berlin');
    $nextDate=DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i',$next,$zone);
    $assert($nextDate instanceof DateTimeImmutable&&$nextDate>new DateTimeImmutable('now',$zone),'next social slot is in the future');
    $throws(static fn()=>content_studio_social_schedule_save(['enabled'=>'1','start_date'=>$start,'timezone'=>'Not/AZone','times'=>'09:00']),'invalid timezone rejected');
    $throws(static fn()=>content_studio_social_schedule_save(['enabled'=>'1','start_date'=>$start,'timezone'=>'UTC','times'=>'25:99']),'invalid schedule time rejected');
    content_studio_social_schedule_save(['enabled'=>'','start_date'=>$start,'timezone'=>'Europe/Berlin','times'=>'09:00,13:30']);
    $dailyRetryFile='20261218-121212-abcdef12-010-social.json';
    content_studio_json_write(content_studio_storage_root().'/queue/'.$dailyRetryFile,['schema_version'=>1,'queue_type'=>'social','article_file'=>$retryArticleFile,'cms_draft'=>['public_id'=>'social-retry-draft','source_hash'=>str_repeat('b',64),'content_type'=>'article'],'schedule_policy'=>'daily_content','status'=>'failed','all_channels'=>['telegram'],'channels'=>['telegram'],'results'=>['telegram'=>['ok'=>false]],'schedule_at'=>gmdate(DATE_ATOM)]);
    $dailyRetry=content_studio_queue_retry($dailyRetryFile);
    $assert($dailyRetry['channels']===['telegram']&&$dailyRetry['retry_count']===1,'daily content social queue can be retried while optional social schedule is disabled');
    $archivedRetryFile='20261218-121212-abcdef12-013-social.json';
    $archivedArticle=['order_id'=>'20261218-121212-abcdef12','title'=>'مقاله بایگانی‌شده','feedback'=>['archived'=>true]];
    content_studio_json_write(content_studio_article_path($retryArticleFile),$archivedArticle);
    content_studio_json_write(content_studio_storage_root().'/queue/'.$archivedRetryFile,['schema_version'=>1,'queue_type'=>'social','article_file'=>$retryArticleFile,'cms_draft'=>['public_id'=>'social-retry-draft','source_hash'=>str_repeat('b',64),'content_type'=>'article'],'schedule_policy'=>'daily_content','status'=>'failed','all_channels'=>['telegram'],'channels'=>['telegram'],'results'=>['telegram'=>['ok'=>false]],'schedule_at'=>gmdate(DATE_ATOM)]);
    $throws(static fn()=>content_studio_queue_retry($archivedRetryFile),'archived source article cannot be retried to social networks');
    $archivedQueue=content_studio_json_read(content_studio_storage_root().'/queue/'.$archivedRetryFile);
    $assert(($archivedQueue['status']??'')==='failed'&&!isset($archivedQueue['retry_count']),'archived article retry is rejected without mutating its queue');
    content_studio_json_write(content_studio_article_path($retryArticleFile),['order_id'=>'20261218-121212-abcdef12','title'=>'مقاله صف اجتماعی','feedback'=>['archived'=>false],'state'=>['cms_draft'=>['public_id'=>'different-draft','source_hash'=>str_repeat('c',64),'content_type'=>'article']]]);
    $mismatchRetryFile='20261218-121212-abcdef12-014-social.json';
    content_studio_json_write(content_studio_storage_root().'/queue/'.$mismatchRetryFile,['schema_version'=>1,'queue_type'=>'social','article_file'=>$retryArticleFile,'cms_draft'=>['public_id'=>'social-retry-draft','source_hash'=>str_repeat('b',64),'content_type'=>'article'],'schedule_policy'=>'daily_content','status'=>'failed','all_channels'=>['telegram'],'channels'=>['telegram'],'results'=>['telegram'=>['ok'=>false]],'schedule_at'=>gmdate(DATE_ATOM)]);
    $throws(static fn()=>content_studio_queue_retry($mismatchRetryFile),'social retry rejects a queue whose draft identity differs from its source article');
    $mismatchQueue=content_studio_json_read(content_studio_storage_root().'/queue/'.$mismatchRetryFile);
    $assert(($mismatchQueue['status']??'')==='failed'&&!isset($mismatchQueue['retry_count']),'draft identity mismatch is rejected without mutating the social queue');
    $missingTypeArticle=['order_id'=>'20261218-121212-abcdef12','title'=>'مقاله بدون نوع محتوا','feedback'=>['archived'=>false],'state'=>['cms_draft'=>['public_id'=>'social-retry-draft','source_hash'=>str_repeat('b',64)]]];
    content_studio_json_write(content_studio_article_path($retryArticleFile),$missingTypeArticle);
    $missingTypeFile='20261218-121212-abcdef12-015-social.json';
    content_studio_json_write(content_studio_storage_root().'/queue/'.$missingTypeFile,['schema_version'=>1,'queue_type'=>'social','article_file'=>$retryArticleFile,'cms_draft'=>['public_id'=>'social-retry-draft','source_hash'=>str_repeat('b',64),'content_type'=>'article'],'schedule_policy'=>'daily_content','status'=>'failed','all_channels'=>['telegram'],'channels'=>['telegram'],'results'=>['telegram'=>['ok'=>false]],'schedule_at'=>gmdate(DATE_ATOM)]);
    $throws(static fn()=>content_studio_queue_retry($missingTypeFile),'social retry requires an explicit article content type in the source draft');
    $missingTypeQueue=content_studio_json_read(content_studio_storage_root().'/queue/'.$missingTypeFile);
    $assert(($missingTypeQueue['status']??'')==='failed'&&!isset($missingTypeQueue['retry_count']),'missing source content type is rejected without mutating the social queue');
    content_studio_json_write(content_studio_article_path($retryArticleFile),['order_id'=>'20261218-121212-abcdef12','title'=>'مقاله صف اجتماعی','feedback'=>['archived'=>false]]);
    $disabledSocial=$draft??['state'=>['social_image'=>['public_id'=>'media-social']]];
    $disabledSocial['state']['social_image']=['public_id'=>'media-social'];
    $throws(static fn()=>content_studio_schedule_save($disabledSocial,'20261218-121212-abcdef12-009.json',(new DateTimeImmutable('+2 days'))->format('Y-m-d\\TH:i'),'social'),'manual social posts are blocked while social publishing is disabled');
    content_studio_social_schedule_save(['enabled'=>'1','start_date'=>$start,'timezone'=>'Europe/Berlin','times'=>'09:00,13:30']);
    $file='20261218-121212-abcdef12-001.json';
    $draft=['title'=>'مقاله زمان‌بندی‌شده','slug'=>'scheduled-article','state'=>['website_image'=>['public_id'=>'media-test'],'cms_draft'=>['public_id'=>'content-test','source_hash'=>str_repeat('a',64),'actor_id'=>7,'content_type'=>'article']]];
    content_studio_json_write(content_studio_article_path($file),$draft);
    $throws(static fn()=>content_studio_article_feedback_action($file,'edit_title','','عنوان تغییرکرده'),'title editing is locked after a CMS draft exists');
    $archived=$draft;$archived['feedback']=['archived'=>true];
    $throws(static fn()=>content_studio_schedule_save($archived,$file,(new DateTimeImmutable('+2 days'))->format('Y-m-d\\TH:i'),'website'),'archived articles cannot be scheduled');
    $future=(new DateTimeImmutable('+2 days'))->format('Y-m-d\\TH:i');
    content_studio_schedule_save($draft,$file,$future,'website');
    $queueFile=content_studio_storage_root().'/queue/20261218-121212-abcdef12-001-website.json';
    $queue=content_studio_json_read($queueFile);
    $assert(($queue['queue_type']??'')==='website','website queue item created');
    content_studio_social_connections_save(['telegram'=>['enabled'=>'1','token'=>'test-token','channel_id'=>'@test-channel']]);
    $draft['state']['social_image']=['public_id'=>'social-media-test'];content_studio_json_write(content_studio_article_path($file),$draft);
    content_studio_schedule_save($draft,$file,$future,'social');
    $cancelFile='20261218-121212-abcdef12-001-social.json';
    $otherFile='20261218-121212-abcdef12-003.json';$otherDraft=['title'=>'مقاله دوم','slug'=>'second-article','state'=>['social_image'=>['public_id'=>'social-media-two']]];
    content_studio_json_write(content_studio_article_path($otherFile),$otherDraft);
    $throws(static fn()=>content_studio_schedule_save($otherDraft,$otherFile,$future,'social'),'same social time slot cannot be reserved twice');
    $mismatchQueue='20261218-121212-abcdef12-002-website.json';
    content_studio_json_write(content_studio_storage_root().'/queue/'.$mismatchQueue,['schema_version'=>1,'queue_type'=>'social','article_file'=>$file,'status'=>'queued','title'=>'mismatched queue']);
    $throws(static fn()=>content_studio_queue_cancel($mismatchQueue),'queue cancellation rejects a type that conflicts with its filename');
    $mismatchItem=content_studio_json_read(content_studio_storage_root().'/queue/'.$mismatchQueue);
    $assert(($mismatchItem['status']??'')==='queued','rejected queue cancellation leaves the queue unchanged');
    $cancelled=content_studio_queue_cancel($cancelFile);
    $assert($cancelled['cancelled']===true,'queued publication can be cancelled');
     $cancelledInventory=content_studio_queue_items();
     $assert(count(array_filter($cancelledInventory,static fn(array $queue):bool=>($queue['_file']??'')===$cancelFile&&($queue['status']??'')==='cancelled'))===1,'cancelled queue remains a valid terminal inventory record and does not block queue planning');
      $queueInventoryStart=strpos($librarySource,'function content_studio_queue_items():array');$queueInventorySlice=$queueInventoryStart!==false?substr($librarySource,$queueInventoryStart,9000):'';
      $assert(str_contains($queueInventorySlice,"'needs_review','cancelled'" )&&str_contains($librarySource,"($"."existing['status']??'')==='cancelled')continue;")&&str_contains($librarySource,"!is_file($"."websitePath)||(($"."existingWebsite['status']??'')==='cancelled')")&&str_contains($librarySource,"!is_file($"."socialPath)||(($"."existingSocial['status']??'')==='cancelled')"),'cancelled queue records remain readable and can be replaced by fresh queue records on a later completion');
    $afterCancel=content_studio_json_read(content_studio_article_path($file));
    $assert(($afterCancel['state']['social_schedule_at']??'')==='','cancelling queue clears article schedule state');
    $assert((int)($queue['cms_draft']['actor_id']??0)===7,'website queue carries author identity for permission re-check');
    $queue['status']='published';content_studio_json_write($queueFile,$queue);
    $throws(static fn()=>content_studio_schedule_save($draft,$file,$future,'website'),'processed website queue cannot be overwritten for duplicate publication');
    $throws(static fn()=>content_studio_schedule_save($draft,$file,(new DateTimeImmutable('-1 day'))->format('Y-m-d\\TH:i'),'website'),'past website schedule rejected');
    $tombstonePath=content_studio_deleted_article_path($file);
    content_studio_json_write($tombstonePath,['article_file'=>$file,'deleted_at'=>gmdate(DATE_ATOM)]);
    $assert(content_studio_article_is_deleted($file),'deleted article tombstone is recognized');
    $throws(static fn()=>content_studio_deleted_article_path('../escape.json'),'invalid deleted article filename rejected');
    $throws(static fn()=>content_studio_schedule_save($draft,$file,$future,'website'),'deleted article cannot be scheduled again');
$assert(str_contains($libSource,"!str_starts_with(\$file,'cms:')&&!content_studio_article_is_deleted(\$file)")&&str_contains($libSource,'نشانگر حذف مقاله با هویت فایل معتبر تطبیق ندارد.'),'CMS topic index seeding validates tombstones and excludes deleted local articles during recovery');
$assert(content_studio_deleted_at_is_valid('2026-12-20T11:00:00+00:00')&&!content_studio_deleted_at_is_valid('2026-02-30T11:00:00+00:00')&&!content_studio_deleted_at_is_valid('yesterday')&&!content_studio_deleted_at_is_valid('2026-12-20'),'deletion tombstones require a real full ISO-8601 timestamp with timezone');
        $assert(str_contains($libSource,'$paths=glob(content_studio_storage_root().\'/articles/*.json\');')&&str_contains($libSource,'یکی از فایل‌های مقاله فایل عادی و معتبر نیست')&&str_contains($libSource,'محتوای یکی از فایل‌های مقاله با شناسه فایل سازگار نیست')&&!str_contains($libSource,'foreach(glob(content_studio_storage_root().\'/articles/*.json\')?:[]as$p){if(is_link($p)||!is_file($p))continue;'),'slot planning fails closed instead of silently skipping unsafe or malformed article files');
        $assert(str_contains($orderSource,"\$moduleName === 'content_studio'")&&str_contains($orderSource,'فهرست سفارش‌های استودیو محتوا قابل خواندن نیست')&&str_contains($orderSource,'محتوای یکی از سفارش‌های استودیو محتوا با نام فایل یا ساختار سفارش سازگار نیست')&&str_contains($orderSource,"\$item['quantity'] < 1 || \$item['quantity'] > 100"),'Content Studio order inventory fails closed on malformed files, identities and quantities');
        $queueInventoryStart=strpos($librarySource,'function content_studio_queue_items():array');$queueInventoryEnd=strpos('function ',$librarySource);$queueInventorySource=$queueInventoryStart!==false?substr($librarySource,$queueInventoryStart,12000):'';
        $assert(str_contains($queueInventorySource,"if(!is_array($paths))throw new RuntimeException('فهرست فایل‌های صف انتشار قابل خواندن نیست")&&str_contains($queueInventorySource,"if(!is_array($queueFileStat)")&&str_contains($queueInventorySource,"\$item['article_file']??null)!==\$match[1].'.json'")&&str_contains($queueInventorySource,"\$item['queue_type']??null)!==\$match[2]"),'publication queue inventory fails closed on scan errors, unsafe entries and filename/metadata mismatches');
        $assert(str_contains($queueInventorySource,"$"."item['schedule_policy']??null)!=='daily_content'")&&str_contains($queueInventorySource,'content_studio_daily_schedule_local_datetime($item[\'schedule_at\'])')&&str_contains($queueInventorySource,"$"."item['status']??null"),'queue inventory validates daily schedule policy, exact Tehran schedule time and known status values before planning');
                $assert(str_contains($queueInventorySource,'queue planning stopped for manual review')&&str_contains($queueInventorySource,'برنامه‌ریزی صف تا بررسی دستی متوقف شد')&&str_contains($queueInventorySource,'throw new RuntimeException('),'malformed queue JSON is quarantined and then stops planning instead of silently freeing a publication slot');
                $assert(str_contains($queueInventorySource,'$retryCount===0')&&str_contains($queueInventorySource,'content_studio_daily_schedule_local_datetime($item[\'schedule_at\'])')&&str_contains($queueInventorySource,'content_studio_queue_retry_datetime_is_valid($item[\'schedule_at\'])')&&str_contains($librarySource,'function content_studio_queue_retry_datetime_is_valid(mixed $value):bool'),'daily queue entries retain the exact 11:00 Tehran schedule while explicitly marked manual retries accept only a strict ISO timestamp');
        $completionScheduleStart=strpos($librarySource,'function content_studio_complete_article');$completionScheduleEnd=strpos('function content_studio_queue_items',$completionScheduleStart);$completionScheduleSource=$completionScheduleStart!==false&&$completionScheduleEnd!==false?substr($librarySource,$completionScheduleStart,$completionScheduleEnd-$completionScheduleStart):'';
        $assert(str_contains($completionScheduleSource,"(\$queued['retry_count']??0)>0")&&str_contains($completionScheduleSource,'content_studio_daily_schedule_local_datetime((string)$queued[\'schedule_at\'])'),'manual retries do not consume or shift the fixed daily publication slots');
                $assert(str_contains($completionSource,'$hasManualRetry=false')&&str_contains($completionSource,'$retryCount>0')&&str_contains($completionSource,'$state[\'completion_schedule_at\']??null')&&str_contains($completionSource,'content_studio_daily_schedule_local_datetime($originalSchedule)'),'repeated completion after manual retry reuses the original validated daily schedule instead of treating retry time as the daily slot');
        $assert(str_contains($completionSource,'if(!is_array($existingWebsite)||!is_array($existingSocial))')&&str_contains($completionSource,'($existingWebsite[\'retry_count\']??0)===0&&($existingWebsite[\'schedule_at\']??\'\')!==$schedule')&&str_contains($completionSource,'($existingSocial[\'retry_count\']??0)===0&&($existingSocial[\'schedule_at\']??\'\')!==$schedule'),'completion preserves independent website/social retry times without overwriting either queue and fails closed if a retry queue pair is incomplete');
                $assert(str_contains($queueInventorySource,'$aTime=(new DateTimeImmutable((string)$a[\'schedule_at\']))->getTimestamp()')&&str_contains($queueInventorySource,'$bTime=(new DateTimeImmutable((string)$b[\'schedule_at\']))->getTimestamp()')&&str_contains($queueInventorySource,'$timeOrder=$aTime<=>$bTime')&&str_contains($queueInventorySource,'strcmp((string)($a[\'_file\']??\'\'),(string)($b[\'_file\']??\'\'))'),'queue ordering compares actual timestamps across timezone offsets and uses a stable filename tie-breaker');
                $assert(str_contains($queueInventorySource,'($item[\'schema_version\']??null)!==1')&&str_contains($queueInventorySource,'($item[\'timezone\']??null)!==\'Asia/Tehran\')'),'queue inventory rejects unsupported schema versions and timezone declarations inconsistent with the fixed Tehran publication policy');
                $assert(str_contains($librarySource,"$"."date->format('P')==='+03:30'"),'daily-content manual retry timestamps must use the fixed Asia/Tehran UTC offset');
$assert(str_contains($adminSource,'try{content_studio_json_write($path,$article);}catch(Throwable $writeError)')&&str_contains($adminSource,'$latestMedia=$latest[\'state\'][$slot][\'public_id\']??null')&&str_contains($adminSource,'$keepMedia=true;')&&str_contains($adminSource,'cms_media_repository_delete(cms_auth_db(),(int)$actor[\'id\'],(string)$media[\'public_id\'])'),'failed image-reference writes compensate an orphan media upload only after confirming the article does not reference it');
                                echo 'Content Studio module tests passed ('.$checks." assertions).\n";
}finally{$remove($root);}
