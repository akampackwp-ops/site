<?php
declare(strict_types=1);

$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'google-reports-module-'.bin2hex(random_bytes(8));
if(!mkdir($root,0700))throw new RuntimeException('Cannot create Google Reports test root.');
define('CMS_PRIVATE_PATH',$root);
require_once dirname(__DIR__).'/lib.php';
require_once dirname(__DIR__).'/google.php';
require_once dirname(__DIR__,3).'/app/github.php';
$checks=0;
$assert=static function(bool $ok,string $label)use(&$checks):void{$checks++;if(!$ok)throw new RuntimeException('Google Reports test failed: '.$label);};
$throws=static function(callable $fn,string $label)use($assert):void{try{$fn();}catch(Throwable){$assert(true,$label);return;}$assert(false,$label);};
$remove=static function(string $path)use(&$remove):void{if(!file_exists($path)&&!is_link($path))return;if(is_dir($path)&&!is_link($path)){foreach(scandir($path)?:[] as $name)if($name!=='.'&&$name!=='..')$remove($path.DIRECTORY_SEPARATOR.$name);@rmdir($path);}else @unlink($path);};

try {
    $libSource=file_get_contents(dirname(__DIR__).'/lib.php');
    $orderSource=file_get_contents(dirname(__DIR__,3).'/app/order_chatgpt.php');
    $submitStart=is_string($orderSource)?strpos($orderSource,'function cms_order_chatgpt_submit('):false;
    $submitEnd=is_string($orderSource)?strpos($orderSource,'function cms_order_chatgpt_queue_local',max(0,(int)$submitStart)):false;
    $submitSource=is_int($submitStart)&&is_int($submitEnd)?substr($orderSource,$submitStart,$submitEnd-$submitStart):'';
    $assert(str_contains($submitSource,'$existingStatus')&&str_contains($submitSource,"!in_array($existingStatus, ['sending', 'send_failed'], true)")&&str_contains($submitSource,'return $existingLocal;'),'central submit does not reset an already accepted local order to pending');
    $assert(str_contains($submitSource,'cms_order_chatgpt_github_read_if_exists($remotePath)')&&str_contains($submitSource,"(\$existingRemote['order_system'] ?? '') !== 'kaveh-order-chatgpt'")&&str_contains($submitSource,'without rewriting the remote queue'),'central submit recognizes an already accepted remote order and preserves it on retry');
    $assert(str_contains($submitSource,"\$existingRemote['queue_status'] ?? 'pending'")&&str_contains($submitSource,"['pending', 'processing', 'completed']")&&str_contains($submitSource,"\$existingLocal['status'] = \$remoteQueueStatus"),'central submit reconciles local state from the accepted remote queue status');
    $assert(str_contains($orderSource,"function cms_order_chatgpt_open_submit_lock(")&&str_contains($orderSource,"'/locks/' . $module . '-' . $orderId . '.lock'")&&str_contains($orderSource,'LOCK_EX | LOCK_NB'),'central order submission uses a private exclusive per-order lock');
    $assert(str_contains($orderSource,"'/locks']")&&str_contains($orderSource,'function cms_order_chatgpt_submit_unlocked(')&&str_contains($submitSource,'cms_order_chatgpt_submit_unlocked($module, $orderId, $package, $task)'),'central order lock directory is bootstrapped and held across the complete submit operation');
    $assert(str_contains($orderSource,"(($verified['mode'] & 0777) !== 0600)")&&str_contains($orderSource,'$opened[\'ino\']')&&str_contains($orderSource,'$after[\'ino\']'),'central order lock validates file identity and private permissions');
    $queueLocalStart=strpos($orderSource,'function cms_order_chatgpt_queue_local(');
    $queueLocalEnd=strpos($orderSource,'function cms_order_chatgpt_queue_local_unlocked(',max(0,(int)$queueLocalStart));
    $queueLocalSource=is_int($queueLocalStart)&&is_int($queueLocalEnd)?substr($orderSource,$queueLocalStart,$queueLocalEnd-$queueLocalStart):'';
    $assert(str_contains($queueLocalSource,"'/locks/' . $module . '-' . $orderId . '.lock'")&&str_contains($queueLocalSource,'LOCK_EX | LOCK_NB')&&str_contains($queueLocalSource,'cms_order_chatgpt_queue_local_unlocked('),'local outbox creation shares the per-order lock with direct submission');
    $queueUnlockedStart=strpos($orderSource,'function cms_order_chatgpt_queue_local_unlocked(');
    $queueUnlockedEnd=strpos($orderSource,'function cms_order_chatgpt_publish_queued(',max(0,(int)$queueUnlockedStart));
    $queueUnlockedSource=is_int($queueUnlockedStart)&&is_int($queueUnlockedEnd)?substr($orderSource,$queueUnlockedStart,$queueUnlockedEnd-$queueUnlockedStart):'';
    $assert(str_contains($queueUnlockedSource,'$outboxIdentity')&&str_contains($queueUnlockedSource,"$"."currentOutbox['ino']")&&str_contains($queueUnlockedSource,'Orphaned ChatGPT order outbox could not be removed'),'local order creation compensates an orphaned outbox only when its file identity still matches');
    $unlinkStart=strpos($orderSource,'function cms_order_chatgpt_unlink_if_identity(');
    $unlinkEnd=strpos($orderSource,'function cms_order_chatgpt_publish_queued(',max(0,(int)$unlinkStart));
    $unlinkSource=is_int($unlinkStart)&&is_int($unlinkEnd)?substr($orderSource,$unlinkStart,$unlinkEnd-$unlinkStart):'';
    $assert(str_contains($unlinkSource,'lstat($path)')&&str_contains($unlinkSource,"$"."current['ino']")&&str_contains($unlinkSource,'@unlink($path)'),'outbox cleanup verifies the exact regular-file identity before unlinking');
    $assert(str_contains($publishSource,'$outboxIdentity =')&&substr_count($publishSource,'cms_order_chatgpt_unlink_if_identity($outboxPath, $outboxIdentity)')===2,'publisher cleanup checks the captured outbox identity after remote operations');
    $publishStart=strpos($orderSource,'function cms_order_chatgpt_publish_queued(');
    $publishEnd=strpos($orderSource,'function cms_order_chatgpt_retry_failed_sends(',max(0,(int)$publishStart));
    $publishSource=is_int($publishStart)&&is_int($publishEnd)?substr($orderSource,$publishStart,$publishEnd-$publishStart):'';
    $assert(str_contains($publishSource,'$publishLock = null;')&&str_contains($publishSource,"'/locks/' . $module . '-' . $orderId . '.lock'")&&str_contains($publishSource,'finally {')&&str_contains($publishSource,'LOCK_UN'),'outbox publishing holds the same per-order lock through GitHub and local reconciliation');
    $updateStart=strpos($orderSource,'function cms_order_chatgpt_update_local_order(');
    $updateEnd=strpos($orderSource,'function cms_order_chatgpt_update_local_order_unlocked(',max(0,(int)$updateStart));
    $updateSource=is_int($updateStart)&&is_int($updateEnd)?substr($orderSource,$updateStart,$updateEnd-$updateStart):'';
    $assert(str_contains($updateSource,"'/locks/' . $module . '-' . $orderId . '.lock'")&&str_contains($updateSource,'LOCK_EX | LOCK_NB')&&str_contains($updateSource,'cms_order_chatgpt_update_local_order_unlocked('),'local order status mutations use the same per-order lock as submission and publishing');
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
    $githubWriteEnd=strpos($orderSource,'function cms_order_chatgpt_github_read_if_exists(',max(0,(int)$githubWriteStart));
    $githubWriteSource=is_int($githubWriteStart)&&is_int($githubWriteEnd)?substr($orderSource,$githubWriteStart,$githubWriteEnd-$githubWriteStart):'';
    $assert(strpos($githubWriteSource,'json_encode(')<strpos($githubWriteSource,"cms_github_workspace_request('GET'")&&strpos($githubWriteSource,'strlen($json) > CMS_ORDER_CHATGPT_MAX_BYTES')<strpos($githubWriteSource,"cms_github_workspace_request('GET'"),'central GitHub writes validate and size-limit serialized data before making network requests');
    $assert(str_contains($githubWriteSource,"$"."written['content']['path']")&&str_contains($githubWriteSource,"$"."written['content']['sha']")&&str_contains($githubWriteSource,"$"."written['commit']['sha']")&&str_contains($githubWriteSource,'پاسخ ثبت فایل از GitHub معتبر نیست؛ وضعیت ثبت باید در همگام‌سازی بعدی بررسی شود.'),'central GitHub writes verify returned path, blob SHA and commit SHA before reporting success');
    $githubWriteStart=strpos($orderSource,'function cms_order_chatgpt_github_write(');
    $githubReadStart=strpos($orderSource,'function cms_order_chatgpt_github_read_if_exists(',max(0,(int)$githubWriteStart));
    $githubWriteSource=is_int($githubWriteStart)&&is_int($githubReadStart)?substr($orderSource,$githubWriteStart,$githubReadStart-$githubWriteStart):'';
    $assert(str_contains($githubWriteSource,"$"."existing !== []")&&str_contains($githubWriteSource,"preg_match('/\\\\A[a-f0-9]{40}\\\\z/iD', $"."existingSha)")&&str_contains($githubWriteSource,'از بازنویسی بدون کنترل نسخه جلوگیری شد.'),'central GitHub writes require a valid existing blob SHA before updating a file');
    $githubReadStart=strpos($orderSource,'function cms_order_chatgpt_github_read_if_exists(');
    $githubReadEnd=strpos($orderSource,'function cms_order_chatgpt_github_read(',max(0,(int)$githubReadStart));
    $githubReadSource=is_int($githubReadStart)&&is_int($githubReadEnd)?substr($orderSource,$githubReadStart,$githubReadEnd-$githubReadStart):'';
    $assert(str_contains($githubReadSource,"$"."response['path']")&&str_contains($githubReadSource,"$"."response['type']")&&str_contains($githubReadSource,"$"."response['sha']")&&str_contains($githubReadSource,"$"."response['encoding']")&&str_contains($githubReadSource,"$"."response['content']")&&str_contains($githubReadSource,'base64_decode($encoded, true)'),'central GitHub reads validate exact path, regular-file type, blob SHA, encoding and strict base64 before decoding');
    $blobReadStart=strpos($githubSource,'function cms_github_git_blob_read(');
    $blobReadEnd=strpos($githubSource,'function cms_github_workspace_request(',max(0,(int)$blobReadStart));
    $blobReadSource=is_int($blobReadStart)&&is_int($blobReadEnd)?substr($githubSource,$blobReadStart,$blobReadEnd-$blobReadStart):'';
    $assert(str_contains($blobReadSource,'/git/blobs/')&&str_contains($blobReadSource,'20 * 1024 * 1024')&&str_contains($blobReadSource,'preg_match'),'GitHub large-file blob fallback validates SHA and bounds the API response');
    $assert(str_contains($blobReadSource,"$"."settings['repository'] !== 'akampackwp-ops/site'")&&str_contains($blobReadSource,"$"."settings['branch'] !== 'main'")&&str_contains($blobReadSource,'$token ===')&&str_contains($blobReadSource,"'https://api.github.com/repos/akampackwp-ops/site/git/blobs/'"),'GitHub blob reads are restricted to the verified central repository and fixed API host');
    $assert(str_contains($githubReadSource,"$"."encoding === 'none'")&&str_contains($githubReadSource,'cms_github_git_blob_read($responseSha)')&&str_contains($githubReadSource,"$"."blob['size'] > CMS_ORDER_CHATGPT_MAX_BYTES"),'GitHub order reads retrieve large-file content through the verified Git blob API');
    $assert(str_contains($githubReadSource,"cms_order_chatgpt_git_blob_sha($raw)")&&str_contains($githubReadSource,'hash_equals(strtolower($responseSha), $computedBlobSha)')&&str_contains($githubReadSource,'$blob[\'size\'] !== strlen($raw)'),'GitHub order reads verify the Git object SHA-1 and exact large-blob byte length after decoding');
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
    $assert(str_contains($publishSource,'$currentAttempts = $current[\'send_attempts\'] ?? 0;')&&str_contains($publishSource,'$currentAttemptAt = strtotime')&&str_contains($publishSource,'$currentDelay = min(1800'),'publisher rechecks retry backoff using fresh order state while holding the per-order lock');
    $inventoryStart=strpos($orderSource,'function cms_order_chatgpt_local_orders(');
    $inventoryEnd=strpos($orderSource,'function cms_order_chatgpt_github_read_if_exists(',max(0,(int)$inventoryStart));
    $inventorySource=is_int($inventoryStart)&&is_int($inventoryEnd)?substr($orderSource,$inventoryStart,$inventoryEnd-$inventoryStart):'';
    $assert(str_contains($inventorySource,'$moduleEntries = @scandir($base)')&&str_contains($inventorySource,'if (!is_array($moduleEntries))')&&str_contains($inventorySource,'$entryStat = @lstat($entryPath)'),'central order inventory uses checked directory enumeration and rejects unsafe module directories');
    $assert(str_contains($inventorySource,"preg_match('/\\\\A([a-zA-Z0-9][a-zA-Z0-9-]{5,95})\\\\.json\\\\z/D'")&&str_contains($inventorySource,"\$item['order_id'] ?? null")&&str_contains($inventorySource,'filename and order metadata mismatch')&&str_contains($inventorySource,'path is not a regular file'),'non-content order inventory validates filenames, file types and matching module/order metadata before inclusion');
    $assert(str_contains($inventorySource,'$paths = glob($directory . \'/*.json\')')&&str_contains($inventorySource,'if (!is_array($paths))')&&str_contains($inventorySource,'فهرست سفارش‌های ماژول قابل خواندن نیست'),'central order inventory fails closed when an order directory cannot be enumerated');
    $artifactStart=strpos($orderSource,'function cms_order_chatgpt_save_artifacts(');
    $artifactEnd=strpos($orderSource,'function cms_order_chatgpt_artifact_path(',max(0,(int)$artifactStart));
    $artifactSource=is_int($artifactStart)&&is_int($artifactEnd)?substr($orderSource,$artifactStart,$artifactEnd-$artifactStart):'';
    $assert(str_contains($artifactSource,'$temporaryIdentity')&&str_contains($artifactSource,'$afterWrite')&&str_contains($artifactSource,'$beforeRename')&&str_contains($artifactSource,"$"."final['ino']")&&str_contains($artifactSource,'fileperms($path)')&&str_contains($artifactSource,'فایل پیوست پس از ثبت نهایی قابل تأیید نیست'),'central order artifact writes verify private permissions, temporary inode, byte count and final file identity');
    $artifactSaveStart=strpos($orderSource,'function cms_order_chatgpt_save_artifacts(');
    $artifactSaveEnd=strpos($orderSource,'function cms_order_chatgpt_save_artifacts_unlocked(',max(0,(int)$artifactSaveStart));
    $artifactSaveWrapper=is_int($artifactSaveStart)&&is_int($artifactSaveEnd)?substr($orderSource,$artifactSaveStart,$artifactSaveEnd-$artifactSaveStart):'';
    $assert(str_contains($artifactSaveWrapper,"'/locks/' . $module . '-' . $orderId . '.lock'")&&str_contains($artifactSaveWrapper,'LOCK_EX | LOCK_NB')&&str_contains($artifactSaveWrapper,'cms_order_chatgpt_save_artifacts_unlocked($module, $orderId, $delivery)'),'central order artifact writes are serialized with the same per-order lock used by order mutations');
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
    $assert(str_contains($syncSource,'!is_string($name)')&&str_contains($syncSource,"!is_string($"."entry['path'] ?? null)")&&str_contains($syncSource,"!is_string($"."remoteModule)")&&str_contains($syncSource,"!is_string($"."remoteId)")&&str_contains($syncSource,"!is_string($"."status)")&&str_contains($syncSource,'strtotime($remoteCreatedAt) !== false'),'central order sync strictly validates remote identity, status and delivery timestamp types');
    $assert(str_contains($syncSource,"($currentOrder['status'] ?? '') !== 'completed'")&&str_contains($syncSource,'$remoteUpdatedAt')&&str_contains($syncSource,'strtotime($remoteUpdatedAt) !== false'),'central order sync preserves completed status on duplicate rejection and validates remote status timestamps');
    $assert(str_contains($syncSource,"!is_array($"."entries) || !array_is_list($"."entries) || count($"."entries) > 1000")&&str_contains($syncSource,'فهرست فایل‌های وضعیت یا تحویل از GitHub ساختار معتبری ندارد یا بیش از حد بزرگ است.')&&str_contains($syncSource,"!is_string($"."type) || !in_array($"."type, ['file', 'dir'], true)")&&str_contains($syncSource,"$"."type === 'dir'")&&str_contains($syncSource,"'[invalid-entry]'"),'central order sync bounds remote inventory size and validates every GitHub directory entry');
    $assert(str_contains($syncSource,'$existingDeliveryStat')&&str_contains($syncSource,'$existingDelivery !== $remote')&&str_contains($syncSource,'تحویل محلی قبلی با نسخه جدید GitHub متفاوت است و قابل بازنویسی نیست.'),'central order sync preserves immutable local delivery snapshots on repeated synchronization');
    $snapshotCheckPos=strpos($syncSource,'$existingDeliveryStat');
    $artifactSavePos=strpos($syncSource,'cms_order_chatgpt_save_artifacts($module, $id, $remote)');
    $assert(is_int($snapshotCheckPos)&&is_int($artifactSavePos)&&$snapshotCheckPos<$artifactSavePos,'central order sync validates delivery snapshot before writing artifact files');
    $deliveryBranchStart=strpos($syncSource,"$"."syncLockPath = cms_order_chatgpt_storage_root()");
    $deliveryBranchEnd=strpos($syncSource,"$"."result['deliveries'][] = $"."id;",max(0,(int)$deliveryBranchStart));
    $deliveryBranchSource=is_int($deliveryBranchStart)&&is_int($deliveryBranchEnd)?substr($syncSource,$deliveryBranchStart,$deliveryBranchEnd-$deliveryBranchStart):'';
    $assert(str_contains($deliveryBranchSource,'LOCK_EX | LOCK_NB')&&str_contains($deliveryBranchSource,'cms_order_chatgpt_save_artifacts_unlocked')&&str_contains($deliveryBranchSource,'cms_order_chatgpt_update_local_order_unlocked')&&str_contains($deliveryBranchSource,'finally')&&str_contains($deliveryBranchSource,'LOCK_UN'),'central delivery sync holds the per-order lock across snapshot, artifact and order updates');
    $statusBranchStart=strpos($syncSource,"if ($"."kind === 'status')");
    $statusBranchEnd=strpos($syncSource,"} else {",$statusBranchStart);
    $statusBranchSource=is_int($statusBranchStart)&&is_int($statusBranchEnd)?substr($syncSource,$statusBranchStart,$statusBranchEnd-$statusBranchStart):'';
    $assert(str_contains($statusBranchSource,'cms_order_chatgpt_open_submit_lock')&&str_contains($statusBranchSource,'cms_order_chatgpt_update_local_order_unlocked')&&str_contains($statusBranchSource,'strtotime($statusUpdatedAt) <= strtotime($localUpdatedAt)')&&str_contains($statusBranchSource,'finally'),'central remote status sync is serialized and rejects stale status timestamps');
    $duplicateBranchStart=strpos($syncSource,"if ($"."kind === 'deliveries' && ($"."remote['status'] ?? '') === 'duplicate_rejected')");
    $duplicateBranchEnd=strpos($syncSource,"if ($"."kind === 'status')",$duplicateBranchStart);
    $duplicateBranchSource=is_int($duplicateBranchStart)&&is_int($duplicateBranchEnd)?substr($syncSource,$duplicateBranchStart,$duplicateBranchEnd-$duplicateBranchStart):'';
    $assert(str_contains($duplicateBranchSource,'cms_order_chatgpt_open_submit_lock')&&str_contains($duplicateBranchSource,'cms_order_chatgpt_update_local_order_unlocked')&&str_contains($duplicateBranchSource,"['completed', 'superseded']")&&str_contains($duplicateBranchSource,'strtotime($remoteUpdatedAt) <= strtotime($localUpdatedAt)')&&str_contains($duplicateBranchSource,'finally'),'duplicate-rejected delivery status is locked, terminal-safe and timestamp-monotonic');
    $assert(str_contains($duplicateBranchSource,"!is_string($"."remoteUpdatedAt) || !cms_order_chatgpt_timestamp_valid($"."remoteUpdatedAt)")&&str_contains($statusBranchSource,"!is_string($"."remoteUpdatedAt) || !cms_order_chatgpt_timestamp_valid($"."remoteUpdatedAt)")&&!str_contains($statusBranchSource,'gmdate(DATE_ATOM)'),'remote status and duplicate-rejection updates reject missing or malformed timestamps instead of inventing a newer local time');
    $assert(str_contains($orderSource,'function cms_order_chatgpt_timestamp_valid(string $value): bool')&&str_contains($orderSource,"$"."date->format('Y-m-d\\\\TH:i:sP') === $"."normalized")&&str_contains($orderSource,'cms_order_chatgpt_timestamp_valid($remoteUpdatedAt)')&&str_contains($orderSource,'cms_order_chatgpt_timestamp_valid($remoteCreatedAt)'),'central order sync requires strict offset-aware calendar timestamps');
    $artifactSaveStart=strpos($orderSource,'function cms_order_chatgpt_save_artifacts_unlocked(');
    $artifactSaveEnd=strpos($orderSource,'function cms_order_chatgpt_artifact_path(',max(0,(int)$artifactSaveStart));
    $artifactSaveSource=is_int($artifactSaveStart)&&is_int($artifactSaveEnd)?substr($orderSource,$artifactSaveStart,$artifactSaveEnd-$artifactSaveStart):'';
    $assert(str_contains($artifactSaveSource,"hash_equals(hash('sha256', $"."artifact['bytes']), hash('sha256', $"."existingBytes))")&&str_contains($artifactSaveSource,'فایل پیوست موجود با محتوای تحویل جدید متفاوت است.')&&str_contains($artifactSaveSource,'$existingPathAfter')&&str_contains("$"."artifactSaveSource","$"."existingAfter['mtime']")&&str_contains("$"."artifactSaveSource","$"."existingAfter['ctime']")&&str_contains($artifactSaveSource,"chmod($"."path, 0600)"),'central delivery artifacts are immutable on repeat sync and existing file identity, timestamps and private mode are verified');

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

        $githubSource=file_get_contents(dirname(__DIR__,3).'/app/github.php');
    $backoffStart=strpos($githubSource,'function cms_github_api_backoff_update(');
    $backoffEnd=strpos($githubSource,'function cms_github_http_request(',max(0,(int)$backoffStart));
    $backoffSource=is_int($backoffStart)&&is_int($backoffEnd)?substr($githubSource,$backoffStart,$backoffEnd-$backoffStart):'';
    $assert(str_contains($backoffSource,'github-api-backoff.lock')&&str_contains($backoffSource,'LOCK_EX')&&str_contains($backoffSource,'github-api-backoff.json'),'GitHub API backoff state is stored separately behind a dedicated exclusive lock');
    $assert(str_contains($backoffSource,'fopen($temporary, \'x+b\')')&&str_contains($backoffSource,'fsync($handle)')&&str_contains($backoffSource,'rename($temporary, $statePath)'),'GitHub API backoff state uses exclusive temporary creation, durable flush and atomic replacement');
    $assert(str_contains($backoffSource,'$temporaryIdentity')&&str_contains($backoffSource,'$afterWrite[\'ino\']')&&str_contains($backoffSource,'$finalState[\'ino\']')&&str_contains($backoffSource,'fileperms($temporary)'),'GitHub API backoff writes verify temporary and final inode identity, byte length and private mode');
    
    $retryHelperStart=strpos($githubSource,'function cms_github_retry_after_timestamp(');
    $retryHelperEnd=strpos($githubSource,'function cms_github_api_backoff_failure(',max(0,(int)$retryHelperStart));
    $retryHelper=is_int($retryHelperStart)&&is_int($retryHelperEnd)?substr($githubSource,$retryHelperStart,$retryHelperEnd-$retryHelperStart):'';
    $assert(str_contains($retryHelper,"$"."headers['retry-after']")&&str_contains($retryHelper,"$"."headers['x-ratelimit-reset']")&&str_contains($retryHelper,'86400'),'GitHub Retry-After and rate-limit reset headers are parsed and bounded to 24 hours');
    $assert(str_contains($backoffSource,'?int $retryAt = null')&&str_contains($backoffSource,'$retryAt !== null')&&str_contains($backoffSource,'min($retryAt, $now + 86400)'),'GitHub API backoff honors valid server retry timestamps without exceeding its safety cap');
    $assert(str_contains($backoffSource,'use ($reason, $status, $retryAt)')&&str_contains($backoffSource,'$retryAt !== null'),'GitHub API backoff mutation closure captures the server retry timestamp');
    $assert(str_contains($githubSource,'CURLOPT_HEADERFUNCTION')&&str_contains($githubSource,'$responseHeaders[$name] = $value')&&str_contains($githubSource,'cms_github_retry_after_timestamp($responseHeaders)'),'GitHub API HTTP handling captures retry headers for rate-limit and authorization failures');
    $assert(str_contains($githubSource,'$maxBytes < 1 || $maxBytes > 20971520')&&str_contains($githubSource,'if (!curl_setopt_array($handle, $options))')&&str_contains($githubSource,'curl_close($handle);'),'GitHub HTTP requests enforce a bounded response size and fail cleanly if cURL options cannot be applied');
    $assert(str_contains($githubSource,"if (str_starts_with($line, 'HTTP/'))")&&str_contains($githubSource,'$responseHeaders = [];'),'GitHub API retry headers are reset for each HTTP response block so proxy or interim headers cannot affect the final response');
    $assert(str_contains($githubSource,'$invalidResponseHeaders = []')&&str_contains($githubSource,'isset($invalidResponseHeaders[$name])')&&str_contains($githubSource,'Conflicting duplicate retry headers'),'GitHub API ignores duplicate Retry-After or rate-limit reset headers instead of trusting an ambiguous last value');
    $assert(str_contains($backoffSource,'cms_github_api_backoff_update(static function')&&str_contains($backoffSource,'failure_count'),'GitHub API failure counters are incremented under the dedicated lock without rewriting OAuth configuration');
    $assert(str_contains($backoffSource,'if (!$write)')&&str_contains($backoffSource,'cms_github_api_backoff_update(static fn(array $current): array => $current, false)'),'GitHub API backoff checks read state under lock without rewriting the state file on every request');
    
    $assert(str_contains($backoffSource,'$lockMode = $write ? LOCK_EX : LOCK_SH')&&str_contains($backoffSource,'flock($lock, $lockMode)'),'GitHub API backoff reads use a shared lock while state mutations use an exclusive lock');
    
    $assert(str_contains($backoffSource,"fopen(\$statePath, 'rb')")&&str_contains($backoffSource,'fstat($handle)')&&str_contains($backoffSource,'$openedAfter[\'ctime\']'),'GitHub API backoff state reads verify opened-file identity and metadata stability');
    $assert(str_contains($backoffSource,'array_diff(array_keys($decoded)')&&str_contains($backoffSource,'is_int($candidate[\'failure_count\'])')&&str_contains($backoffSource,'preg_match('),'GitHub API backoff state rejects unknown fields and malformed values');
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
    $assert(str_contains($remoteReadBlock,'if ($response === []) return null;')&&str_contains($submitSource,'cms_order_chatgpt_github_read_if_exists($remotePath)')&&!str_contains($submitSource,'منبع در GitHub پیدا نشد.'),'central order retry distinguishes a genuine missing remote order from GitHub transport or content errors');
    $googleSource=file_get_contents(dirname(__DIR__).'/google.php');
    $configSaveStart=is_string($libSource)?strpos($libSource,'function google_reports_config_save(array $input): array {'):false;
    $configSaveEnd=is_string($libSource)?strpos($libSource,'function google_reports_jalali_date_from_gregorian',max(0,(int)$configSaveStart)):false;
    $assert(is_int($configSaveStart)&&is_int($configSaveEnd)&&str_contains(substr($libSource,$configSaveStart,$configSaveEnd-$configSaveStart),'google_reports_open_private_lock(google_reports_root().\'/config.lock\')'),'Google Reports settings saves use the shared private config lock');
    $tokenSaveStart=is_string($googleSource)?strpos($googleSource,'function google_reports_store_tokens(array $tokens): void {'):false;
    $tokenSaveEnd=is_string($googleSource)?strpos($googleSource,'function google_reports_access_token',max(0,(int)$tokenSaveStart)):false;
    $assert(is_int($tokenSaveStart)&&is_int($tokenSaveEnd)&&str_contains(substr($googleSource,$tokenSaveStart,$tokenSaveEnd-$tokenSaveStart),'google_reports_open_private_lock(google_reports_root().\'/config.lock\')'),'OAuth token writes use the same private config lock as settings saves');
    $adminSource=file_get_contents(dirname(__DIR__).'/admin.php');
    $assert(is_string($adminSource)&&substr_count($adminSource,'google_reports_config_update(static function')>=4,'Google Reports admin property selection, discovery and disconnect updates use locked config mutation');
    $assert(is_string($adminSource)&&!preg_match('/google_reports_json_write\\(\$path,\$configData\\)|google_reports_json_write\\(\$p,\$stored\\)|google_reports_json_write\\(\$path,\$stored\\)|google_reports_json_write\\(\$p,\$c\\)/',$adminSource),'Google Reports admin actions do not directly overwrite config from stale read snapshots');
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
    $assert(is_string($workerSource)&&str_contains($workerSource,'google_reports_schedule_update(static function')&&substr_count($workerSource,'google_reports_json_write(google_reports_schedule_path()')===0,'Worker schedule completion and retry updates use the same locked read-modify-write path');
    $finalizeStart=is_string($workerSource)?strpos($workerSource,'function google_reports_worker_finalize_schedule('):false;
    $finalizeEnd=is_string($workerSource)?strpos($workerSource,'function google_reports_worker_process',max(0,(int)$finalizeStart)):false;
    $finalizeSource=is_int($finalizeStart)&&is_int($finalizeEnd)?substr($workerSource,$finalizeStart,$finalizeEnd-$finalizeStart):'';
    $assert(!str_contains($finalizeSource,'$schedule')&&str_contains($finalizeSource,'google_reports_schedule_update('),'worker finalization reads the latest schedule under lock and accepts no stale schedule snapshot');
    $assert(substr_count((string)$workerSource,'$currentSchedule=google_reports_schedule();')===2,'worker rechecks the latest schedule before retrying stale pending packages');
    $assert(str_contains((string)$workerSource,'// Re-read after pending-package recovery')&&str_contains((string)$workerSource,'$schedule=google_reports_schedule();'),'worker rechecks the latest schedule immediately before collecting a new report');
    $migrationStart=is_string($libSource)?strpos($libSource,'function google_reports_config(): array {'):false;
    $migrationEnd=is_string($libSource)?strpos($libSource,'function google_reports_config_update',max(0,(int)$migrationStart)):false;
    $migrationSource=is_int($migrationStart)&&is_int($migrationEnd)?substr($libSource,$migrationStart,$migrationEnd-$migrationStart):'';
    $assert(str_contains($migrationSource,'google_reports_open_private_lock(google_reports_root().\'/config.lock\')')&&str_contains($migrationSource,'Re-read after acquiring the lock')&&str_contains($migrationSource,'google_reports_config_migrate_legacy_unlocked($config)'),'legacy config migration re-reads and writes under the shared config lock');
    $assert(str_contains($libSource,'function google_reports_config_migrate_legacy_unlocked(array $config): array {')&&str_contains($libSource,'google_reports_config_migrate_legacy_unlocked($legacyConfig)'),'settings save migrates legacy config without recursively acquiring its lock');
    $_SESSION=[];
    google_reports_storage_bootstrap();
    $firstRoot=google_reports_root();
    if(PHP_OS_FAMILY!=='Windows'){
        foreach([$firstRoot,$firstRoot.'/snapshots',$firstRoot.'/requests',$firstRoot.'/history',$firstRoot.'/queue',$firstRoot.'/oauth',CMS_PRIVATE_PATH.'/modules'] as $privateDirectory){
            $assert(is_dir($privateDirectory)&&(fileperms($privateDirectory)&0777)===0700,'Google Reports private storage directories enforce 0700 permissions');
        }
    }
    $assert($firstRoot===google_reports_base_root(),'all site data uses one shared private module root');
    $assert(google_reports_remote_order_directory()==='akampack/order-chatgpt/google_reports/orders','orders use the shared ChatGPT workspace');
    $assert(google_reports_remote_delivery_directory()==='akampack/order-chatgpt/google_reports/deliveries','deliveries use the shared ChatGPT workspace');
    $assert(cms_order_chatgpt_remote_directory('google_reports','shared')==='akampack/order-chatgpt/google_reports/shared','module shared reference files use the central workspace');
    $assert(!is_dir($firstRoot.'/users'),'module does not create per-user storage directories');
    cms_order_chatgpt_storage_bootstrap();
    $assert(is_dir(cms_order_chatgpt_private_root().'/orders')&&is_dir(cms_order_chatgpt_private_root().'/deliveries')&&is_dir(cms_order_chatgpt_private_root().'/artifacts'),'central orders, deliveries and artifacts use private local storage');
    $centralDeliveryDirectory=cms_order_chatgpt_private_root().'/deliveries/google_reports';
    if(!is_dir($centralDeliveryDirectory)&&!@mkdir($centralDeliveryDirectory,0700,true))throw new RuntimeException('test delivery directory could not be created');
    $centralDeliveryFile=$centralDeliveryDirectory.'/inventory-test.json';
    file_put_contents($centralDeliveryFile,"{}\\n");
    $assert(in_array($centralDeliveryFile,google_reports_json_files($centralDeliveryDirectory),true),'central delivery inventory returns regular JSON files');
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
    $assert(in_array($inventoryFile,google_reports_json_files($firstRoot.'/requests'),true),'private JSON inventory returns regular JSON files');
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
    $throws(static fn()=>google_reports_snapshot_archive(5),'snapshot archive fails closed when a retained snapshot has invalid ownership metadata');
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
    google_reports_json_write(google_reports_schedule_path(),['enabled'=>false,'report_days'=>45]);
    $futureJalali='1406/01/01';
    $schedule=google_reports_schedule_save(['enabled'=>'1','interval_days'=>'14','start_date'=>$futureJalali]);
    $assert($schedule['interval_days']===14,'automatic collection interval saved');
    $assert($schedule['report_days']===60,'report period is independent and defaults to 60 days');
    $requestSchema=json_decode((string)file_get_contents(dirname(__DIR__).'/analysis-request.schema.json'),true,64,JSON_THROW_ON_ERROR);
    $daysSchema=$requestSchema['properties']['period']['properties']['days']??[];
    $assert(($daysSchema['minimum']??null)===1&&($daysSchema['maximum']??null)===90,'analysis request schema accepts configured 1–90 day periods');
    foreach(['ga4','gsc'] as $sourceName)$assert(in_array('skipped',$requestSchema['properties']['data']['properties'][$sourceName]['properties']['status']['enum']??[],true),'analysis request schema supports skipped '.$sourceName.' source');
    $contractPackage=google_reports_analysis_package_build(['site'=>[],'period'=>['days'=>14],'data'=>['ga4'=>['status'=>'ok'],'gsc'=>['status'=>'skipped']]],'gr-20261218-121212-abcdef12','manual');
    $assert(($contractPackage['period']['days']??0)===14&&($contractPackage['data']['gsc']['status']??'')==='skipped','analysis package preserves custom report period and skipped source status');
    $assert(!array_key_exists('timezone',$schedule),'schedule timezone is fixed by module policy');
    $assert(google_reports_next_due($schedule)===false,'scheduled report waits until start date');
    $throws(static fn()=>google_reports_schedule_save(['enabled'=>'1','interval_days'=>'0','start_date'=>$futureJalali]),'zero-day interval rejected');
    $throws(static fn()=>google_reports_schedule_save(['enabled'=>'1','interval_days'=>'7','report_days'=>'0','start_date'=>$futureJalali]),'zero-day report period rejected');
    $throws(static fn()=>google_reports_schedule_save(['enabled'=>'1','interval_days'=>'7','start_date'=>'1406/99/99']),'invalid Jalali date rejected');

    $githubConfig=cms_github_config_read();$githubConfig['repository']='owner/repository';$githubConfig['branch']='main';cms_github_config_write($githubConfig);
    $assert((cms_github_repository_settings()['repository']??'')==='owner/repository','central repository setting is shared by modules');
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
    $storedConfig['ga4_properties']=[['id'=>'123456789','display_name'=>'Test property']];
    $storedConfig['selected_ga4_property']='123456789';
    google_reports_json_write(google_reports_config_path(),$storedConfig);
    google_reports_config_save(['repository'=>'owner/repository']);
    $preservedConfig=google_reports_json_read(google_reports_config_path());
    $assert(!empty($preservedConfig['ga4_properties'])&&($preservedConfig['selected_ga4_property']??'')==='123456789','saving unrelated settings preserves discovered GA4 properties');
    

    $throws(static fn()=>google_reports_github_request('GET','akampack/order-chatgpt/google_reports/orders/../escape.json'),'ChatGPT workspace path traversal rejected before network request');
    $throws(static fn()=>cms_order_chatgpt_remote_directory('../bad','orders'),'invalid module names are rejected by the shared order service');
    $throws(static fn()=>cms_order_chatgpt_artifact_path('google_reports','gr-20261218-121212-abcdef12','../escape.png'),'artifact path traversal is rejected');
    $throws(static fn()=>google_reports_github_request('DELETE','.kaveh/orders/google_reports/example.json'),'unsupported GitHub HTTP method rejected');
    $createStart=is_string($libSource)?strpos($libSource,"function google_reports_create_analysis_package(array $snapshot,string $trigger='manual'):array {"):false;
    $createEnd=is_string($libSource)?strpos($libSource,'function google_reports_retry_analysis_package',max(0,(int)$createStart)):false;
    $createSource=is_int($createStart)&&is_int($createEnd)?substr($libSource,$createStart,$createEnd-$createStart):'';
    $assert(str_contains($createSource,'google_reports_open_private_lock($root.')&&str_contains($createSource,'/snapshot-')&&str_contains($createSource,'LOCK_EX|LOCK_NB'),'analysis order creation serializes requests by snapshot ID');
    $assert(str_contains($createSource,'foreach(google_reports_requests() as $existing)')&&str_contains($createSource,'$existing[\'snapshot_id\']')&&str_contains($createSource,'$snapshotId'),'analysis order creation rechecks existing snapshot requests while holding its lock');
    $assert(str_contains((string)$workerSource,'$pending[\'retry_started_at\']??$pending[\'created_at\']??\'\''),'worker stale-send recovery measures from the most recent retry start');
    $throws(static fn()=>google_reports_retry_analysis_package('../bad'),'invalid retry request identifier rejected');
    $retryStart=is_string($libSource)?strpos($libSource,'function google_reports_retry_analysis_package(string $id):array {'):false;
    $retryEnd=is_string($libSource)?strpos($libSource,'function google_reports_json_files',max(0,(int)$retryStart)):false;
    $retrySource=is_int($retryStart)&&is_int($retryEnd)?substr($libSource,$retryStart,$retryEnd-$retryStart):'';
    $assert(str_contains($retrySource,"google_reports_open_private_lock(\$root.'/request-'")&&str_contains($retrySource,'LOCK_EX|LOCK_NB'),'Google Reports retry is protected by a per-request exclusive lock');
    $assert(str_contains($retrySource,"\$request['status']='sending'")&&str_contains($retrySource,"\$request['retry_started_at']")&&str_contains($retrySource,'$retryCount>=3'),'retry claim is persisted before remote submission and enforces a three-attempt cap');
    $assert(str_contains($retrySource,"\$request['status']='send_failed'")&&str_contains($retrySource,"\$request['status']='sent'"),'retry success and failure states are durably recorded');
    $createSubmitEnd=strpos($createSource,'// Keep the durable sending claim');
    $createSent=strpos($createSource,'$request[\'status\']=\'sent\'');
    $assert(is_int($createSubmitEnd)&&is_int($createSent)&&$createSubmitEnd<$createSent,'initial submission marks sent only after remote submit returns, leaving sending recoverable on local status-write failure');
    $retrySubmitEnd=strpos($retrySource,'// A local status-write failure');
    $retrySent=strpos($retrySource,'$request[\'status\']=\'sent\'');
    $assert(is_int($retrySubmitEnd)&&is_int($retrySent)&&$retrySubmitEnd<$retrySent,'retry marks sent only after remote submit returns, preserving sending state if local status persistence fails');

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

    $delivery=['schema_version'=>1,'module'=>'google_reports','package_type'=>'analysis_delivery','request_id'=>'gr-20261218-121212-abcdef12','site'=>[],'period'=>[],'analysis'=>['overview'=>'خلاصه معتبر','findings'=>[['title'=>'یافته','interpretation'=>'توضیح مبتنی بر داده']],'actions'=>[['title'=>'اقدام','priority'=>'high','reason'=>'شاهد داده‌ای']]],'actions'=>[['title'=>'اقدام','priority'=>'high','reason'=>'شاهد داده‌ای']]];
    $assert(google_reports_delivery_is_valid($delivery,'gr-20261218-121212-abcdef12.json'),'valid analysis delivery accepted');
    $assert(!google_reports_delivery_is_valid($delivery,'different-file.json'),'delivery filename must match request ID');
    $badDelivery=$delivery;$badDelivery['analysis']['actions'][0]['priority']='urgent';
    $assert(!google_reports_delivery_is_valid($badDelivery,'gr-20261218-121212-abcdef12.json'),'invalid action priority rejected');
    $extraDelivery=$delivery;$extraDelivery['unexpected']='field';
    $assert(!google_reports_delivery_is_valid($extraDelivery,'gr-20261218-121212-abcdef12.json'),'unknown top-level delivery fields are rejected');
    $badDateDelivery=$delivery;$badDateDelivery['created_at']='yesterday';
    $assert(!google_reports_delivery_is_valid($badDateDelivery,'gr-20261218-121212-abcdef12.json'),'invalid delivery timestamp is rejected');
    $badEvidenceDelivery=$delivery;$badEvidenceDelivery['evidence']='not-an-array';
    $assert(!google_reports_delivery_is_valid($badEvidenceDelivery,'gr-20261218-121212-abcdef12.json'),'invalid evidence collection is rejected');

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
    echo 'Google Reports module tests passed ('.$checks." assertions).\n";
} finally {
    $remove($root);
}
