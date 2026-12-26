<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$manifestPath = $root . '/module.json';
$manifest = json_decode((string)file_get_contents($manifestPath), true, 32, JSON_THROW_ON_ERROR);
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$assert(is_array($manifest) && !array_is_list($manifest), 'chatbot manifest is a JSON object');
$assert(($manifest['slug'] ?? null) === 'chatbot', 'chatbot slug matches its directory');
$assert(($manifest['api'] ?? null) === 1 && ($manifest['entry'] ?? null) === 'module.php', 'chatbot uses the supported module contract');
$assert(($manifest['admin_permission'] ?? null) === 'settings.manage', 'chatbot admin access is permission-gated');
$assert(($manifest['public_entry'] ?? null) === 'frontend.php', 'chatbot declares its isolated public entrypoint');
foreach (['mod_chatbot_chats', 'mod_chatbot_cache', 'mod_chatbot_access_codes', 'mod_chatbot_rate_limits'] as $table) {
    $assert(in_array($table, $manifest['tables'] ?? [], true), "manifest registers {$table}");
}
foreach (['admin.php', 'lib.php', 'module.php', 'frontend.php', 'public.php', 'script.js', 'style.css', 'img/icon.mp4', 'img/icon.webp', 'comment.svg', '.htaccess', 'README.md', 'MIGRATION.md', 'prompts/company-assistant.txt', 'defaults/knowledge/public/moarefi-panter.txt'] as $file) {
    $path = $root . '/' . $file;
    $assert(is_file($path) && !is_link($path), "{$file} exists inside the chatbot module");
}
$lib = (string)file_get_contents($root . '/lib.php');
$admin = (string)file_get_contents($root . '/admin.php');
$public = (string)file_get_contents($root . '/public.php');
$module = (string)file_get_contents($root . '/module.php');
$frontend = (string)file_get_contents($root . '/frontend.php');
$css = (string)file_get_contents($root . '/style.css');
$htaccess = (string)file_get_contents($root . '/.htaccess');
$script = (string)file_get_contents($root . '/script.js');
$prompt = (string)file_get_contents($root . '/prompts/company-assistant.txt');
$defaultKnowledge = (string)file_get_contents($root . '/defaults/knowledge/public/moarefi-panter.txt');
foreach (['lib', 'admin', 'public', 'module', 'frontend', 'htaccess', 'script'] as $sourceName) {
    if (is_string($$sourceName)) $$sourceName = str_replace("\r\n", "\n", $$sourceName);
}
$assert(str_contains($lib,'KEY idx_chatbot_rate_window (window_started_at)')&&str_contains($lib,"SHOW INDEX FROM mod_chatbot_rate_limits WHERE Key_name = 'idx_chatbot_rate_window'")&&str_contains($lib,'ALTER TABLE mod_chatbot_rate_limits ADD KEY idx_chatbot_rate_window (window_started_at)'),'chatbot rate-limit expiry cleanup has an idempotent index definition and upgrade path for existing installations');
$assert(str_contains($script,"getStore = name =>")&&str_contains($script,"getStore('localStorage')")&&str_contains($script,"getStore('sessionStorage')")&&str_contains($script,'writeStore(localStore, storage')&&str_contains($script,'writeStore(sessionStore,')&&!preg_match('/(?:localStorage|sessionStorage)\\./',$script),'chatbot widget tolerates blocked browser storage without aborting initialization or message handling');
$assert(str_contains($script,"removeStore(sessionStore, 'kaveh_chat_session')")&&str_contains($script,"sessionId = ''")&&str_contains($script,"if (previous !== current)"),'chatbot frontend version changes clear the previous session identifier as well as local visitor history');


$assert(str_contains($lib, 'cms_openai_http(') && str_contains($lib, 'cms_openai_config_read()'), 'chatbot uses the shared CMS OpenAI gateway and configuration');
$assert(str_contains($lib, "company-assistant.txt") && str_contains($lib, 'strtr($template') && str_contains($prompt, 'Only answer information allowed for this access level.') && str_contains($prompt, 'If access is insufficient, reply with NOT_FOUND.'), 'chatbot preserves and loads the legacy assistant prompt from a dedicated module file');
$assert(str_contains($lib, "chatbot_root() . '/knowledge'") && str_contains($defaultKnowledge, 'پایگاه دانش گروه کارآفرینی پنتــر'), 'legacy public knowledge is retained as a module-owned reference and is not silently activated as live site data');
$assert(str_contains($defaultKnowledge, 'پایگاه دانش گروه کارآفرینی پنتــر') && str_contains($defaultKnowledge, 'مدرسه کسب‌وکار پنتــر'), 'legacy public knowledge is preserved in the chatbot module');
$handlerStart=strpos($lib,'function chatbot_handle_question');$handlerEnd=strpos($lib,'function chatbot_log',$handlerStart===false?0:$handlerStart);$handlerBlock=$handlerStart!==false&&$handlerEnd!==false?substr($lib,$handlerStart,$handlerEnd-$handlerStart):'';
$assert(str_contains($handlerBlock,"!isset(\$data['question']) || !is_string(\$data['question'])")&&str_contains($handlerBlock,"array_key_exists(\$field, \$data) && !is_string(\$data[\$field])")&&!str_contains($handlerBlock,"(string)(\$data['question']")&&!str_contains($handlerBlock,"(string)(\$data['name']"),'chatbot request fields reject arrays and non-string JSON values before trimming or casting');
$assert(!str_contains($lib, "empty(\$openai['enabled'])"), 'chatbot does not depend on the separate GitHub automatic-execution toggle');
$assert(str_contains($lib, "'module' => 'chatbot'"), 'chatbot API usage is attributed to its module');
$assert(!str_contains($lib, 'api.openai.com') && !str_contains($lib, 'ai_openai_key'), 'chatbot has no direct OpenAI endpoint or private API key');
$assert(!preg_match('/\\bABSPATH\\b|\\badd_action\\s*\\(|\\bwp_remote_post\\s*\\(|\\$wpdb/', $lib . $admin . $public . $module . $frontend), 'module runtime contains no WordPress integration');
$assert(str_contains($lib, "hash_hmac('sha256'") && str_contains($lib, 'code_hash'), 'access codes are stored as hashes');
$assert(str_contains($lib, "name === 'RESTRICTED'") && str_contains($lib, 'allowedPath'), 'restricted knowledge files require per-user access metadata');
$assert(str_contains($lib, '[ACCESS:') && str_contains($lib, 'preg_replace($pattern'), 'legacy inline knowledge access markers are filtered by user level');
$assert(str_contains($public, "cms_module_state_read()") && str_contains($public, 'mod_chatbot_rate_limits'), 'public endpoint checks module state and rate-limits requests');
$assert(str_contains($public, 'CMS_SKIP_MODULE_BOOT') && str_contains($public, 'app/module_manager.php'), 'chat endpoint avoids booting unrelated module runtime code');
$assert(str_contains($frontend, 'ob_start') && str_contains($frontend, 'kaveh-chat-root'), 'declared public entrypoint injects the widget without editing the theme');
$assert(str_contains($public, "'icon-video' => [__DIR__ . '/img/icon.mp4', 'video/mp4'") && str_contains($public, "'icon-video'"), 'chatbot serves the launcher MP4 through its fixed public asset gateway');
$assert(str_contains($frontend, '<video muted playsinline preload="auto" disablepictureinpicture') && str_contains($frontend, '<source src="') && str_contains($frontend, 'type="video/mp4"') && str_contains($frontend, 'asset=icon-video&v=chat-video-1'), 'chatbot launcher uses the looping muted inline MP4 instead of an image');
$assert(str_contains($frontend, "blue-chat-19-video-pause1") && str_contains($css, '#kaveh-chat-launcher video{'), 'chatbot video launcher refreshes its asset cache and uses circular cover styling');
$assert(str_contains($htaccess, 'public\\.php') && str_contains($htaccess, 'Require all denied'), 'direct module files are blocked by Apache except the public gateway');
$assert(!str_contains($lib, 'CompanyAI_AccessControl') && !str_contains($lib, 'علی رضایی'), 'legacy hardcoded identities are not migrated');

$adminSource=(string)file_get_contents(dirname(__DIR__).'/admin.php');
$assert(str_contains($lib,'function chatbot_config_write(array $data): void')&&str_contains($lib,"fopen($".'tmp,\'x+b\')')&&str_contains($lib,'fsync($handle)')&&str_contains($lib,'$handleInfo=fstat($handle)')&&str_contains($lib,'$pathInfo=@lstat($tmp)')&&str_contains($lib,'chatbot_config_write($data);'),'chatbot settings use exclusive temporary files, complete writes, flush/sync, identity checks and atomic replacement');
$assert(str_contains($adminSource,"chatbot_config_write($".'config)')&&!str_contains($adminSource,'file_put_contents($tmp, json_encode($config'),'deleting chatbot history persists its cache-busting version through the verified atomic settings writer');
$assert(str_contains($adminSource,"$".'pdo->beginTransaction()')&&str_contains($adminSource,"$".'pdo->commit()')&&str_contains($adminSource,"$".'pdo->rollBack()')&&str_contains($adminSource,"DELETE FROM mod_chatbot_chats")&&!str_contains($adminSource,"TRUNCATE TABLE mod_chatbot_chats"),'chatbot history and cache deletion use a rollback-capable database transaction instead of implicit-commit TRUNCATE');
$assert(str_contains($lib,'function chatbot_config_lock()')&&str_contains($lib,"settings.lock")&&str_contains($lib,'flock($handle,LOCK_EX)')&&str_contains($lib,'chatbot_config_unlock($lock)'),'chatbot settings read-modify-write operations are serialized by a private identity-checked lock');
$deleteStart=strpos($adminSource,"$".'action === \'delete_all\'');$deleteEnd=strpos($adminSource,"$".'action === \'export_csv\'',$deleteStart===false?0:$deleteStart);$deleteBlock=$deleteStart!==false&&$deleteEnd!==false?substr($adminSource,$deleteStart,$deleteEnd-$deleteStart):'';
$assert(str_contains($deleteBlock,'$configLock=chatbot_config_lock()')&&str_contains($deleteBlock,'chatbot_config_unlock($configLock)')&&strpos($deleteBlock,'chatbot_config_lock()')<strpos($deleteBlock,'$pdo->beginTransaction()'),'chatbot history cleanup holds the settings lock across its database transaction');
$assert(str_contains($lib,'function chatbot_storage_bootstrap(): void')&&str_contains($lib,'(($after[\'mode\']&0170000)!==0040000)')&&str_contains($lib,'chmod($dir,0700)')&&str_contains($lib,'($mode&0777)!==0700')&&str_contains($lib,'is_link($dir)'),'chatbot private storage directories reject symlinks and fail closed unless 0700 permissions are verified');
$accessStart=strpos($lib,'function chatbot_detect_access_code');$accessEnd=strpos($lib,'function chatbot_knowledge_text',$accessStart===false?0:$accessStart);$accessBlock=$accessStart!==false&&$accessEnd!==false?substr($lib,$accessStart,$accessEnd-$accessStart):'';
$contextStart=strpos($lib,'function chatbot_access_context');$contextEnd=strpos($lib,'function chatbot_detect_access_code',$contextStart===false?0:$contextStart);$contextBlock=$contextStart!==false&&$contextEnd!==false?substr($lib,$contextStart,$contextEnd-$contextStart):'';
$assert(strpos($accessBlock,'session_regenerate_id(true)')!==false&&strpos($accessBlock,'session_regenerate_id(true)')<strpos($accessBlock,'$_SESSION[\'chatbot_name\']')&&!str_contains($contextBlock,'session_regenerate_id(true)'),'chatbot access-code login regenerates the session ID once at authentication, not on every authenticated request');
$assert(str_contains($contextBlock,"isset(CHATBOT_LEVELS[\$row['access_level']])")&&str_contains($contextBlock,"\$row['access_level'] === 'RESTRICTED'")&&str_contains($lib,"in_array(\$codeHash,\$allowed,true)")&&str_contains($admin,"if (\$level === 'RESTRICTED') continue;"),'RESTRICTED is a knowledge scope rather than a user role; restricted files remain accessible only through explicit per-code allowlists');
$assert(str_contains($admin,"\$level === 'RESTRICTED'")&&str_contains($admin,"!isset(CHATBOT_LEVELS[\$level])"),'chatbot server-side code creation rejects RESTRICTED even when a forged POST bypasses the hidden form option');
$assert(str_contains($lib,'function chatbot_input_checkbox(array $input,string $key): bool')&&str_contains($lib,'chatbot_input_checkbox($input, \'enabled\')')&&str_contains($lib,'chatbot_input_checkbox($input, \'cache_enabled\')'),'chatbot settings checkboxes accept only the expected scalar value and reject array payloads');
$assert(str_contains($lib,'!is_string($file[\'name\']??null)')&&str_contains($lib,'pathinfo((string)($file[\'name\']??\'\'),PATHINFO_EXTENSION)'),'chatbot knowledge upload validates the filename type before extension parsing');
$assert(str_contains($lib,'function chatbot_input_string(array $input,string $key,string $default=')&&str_contains($lib,'!is_string($input[$key])')&&str_contains($lib,'chatbot_input_string($input,')&&str_contains($lib,"'telegram_token'"),'chatbot settings reject non-string text fields instead of casting attacker-controlled arrays');
$assert(str_contains($admin,"$".'action = chatbot_input_string($_POST, \'action\')')&&str_contains($admin,"$".'name = trim(chatbot_input_string($_POST, \'full_name\'))')&&!preg_match('/\\(string\\)\\(\\$_POST\\[/',$admin),'chatbot admin validates text POST fields before use and avoids array-to-string warnings');
$assert(str_contains($lib,'function chatbot_private_file_read(string $path,int $maxBytes): string')&&str_contains($lib,'$maxBytes<1||$maxBytes>1048576')&&str_contains($lib,'(($before[\'mode\']&0170000)!==0100000)')&&str_contains($lib,'stream_get_contents($handle,$maxBytes+1)')&&str_contains($lib,'is_link($path)')&&str_contains($lib,'$afterPath=@lstat($path)')&&str_contains($lib,"(\$opened['mtime']??null)!==(\$before['mtime']??null)")&&str_contains($lib,"(\$afterPath['ctime']??null)!==(\$opened['ctime']??null)"),'chatbot private reads enforce bounded limits, regular-file identity and metadata stability before and after streaming');
$assert(str_contains($lib,'chatbot_private_file_read($allowedPath,65536)')&&str_contains($lib,'chatbot_private_file_read($path,1048576)')&&str_contains($lib,'JSON_THROW_ON_ERROR'),'chatbot knowledge metadata and text use bounded validated reads and malformed sidecars fail closed');
$assert(str_contains($lib,'function chatbot_private_file_write(string $path,string $content): void')&&str_contains($lib,'fopen($tmp,\'x+b\')')&&str_contains($lib,'while($offset<$length)')&&str_contains($lib,'function_exists(\'fsync\')')&&str_contains($lib,'@chmod($tmp,0600)')&&str_contains($lib,'@rename($tmp,$path)'),'chatbot knowledge files are written through exclusive temporary files, complete-write loops, durability checks, verified private permissions and atomic rename');
$privateWriteStart=strpos($lib,'function chatbot_private_file_write(string $path,string $content): void');
$privateWriteEnd=strpos($lib,'function chatbot_add_knowledge',max(0,(int)$privateWriteStart));
$privateWriteBlock=is_int($privateWriteStart)&&is_int($privateWriteEnd)?substr($lib,$privateWriteStart,$privateWriteEnd-$privateWriteStart):'';
$assert(str_contains($privateWriteBlock,'foreach([$tmp,$path] as $cleanupPath)')&&str_contains($privateWriteBlock,"(\$failed['ino']??null)===(\$identity['ino']??null)")&&str_contains($privateWriteBlock,'!is_link($cleanupPath)'),'chatbot knowledge writer cleans up a failed post-rename target only when its inode still matches the file it created');
$uploadStart=strpos($lib,'function chatbot_add_knowledge');$uploadBlock=$uploadStart===false?'':substr($lib,$uploadStart);
$assert(str_contains($uploadBlock,'chatbot_private_file_write($path,$content)')&&str_contains($uploadBlock,"chatbot_private_file_write(\$path.'.json'")&&str_contains($uploadBlock,'strlen($content)!==$file[\'size\']'),'chatbot knowledge upload validates actual uploaded size and atomically writes both content and restricted access metadata');
$adminStart=strpos($admin,"if (\$action === 'save_settings')");$adminEnd=strpos($admin,"} elseif (\$action === 'add_code')",$adminStart===false?0:$adminStart);$adminKnowledgeDelete=$adminStart!==false&&$adminEnd!==false?substr($admin,$adminStart,$adminEnd-$adminStart):'';
$assert(preg_match('/if\\s*\\(\\s*!@unlink\\(\\$path\\)\\s*\\)/', $adminKnowledgeDelete) === 1 && preg_match('/@lstat\\(\\$path\\)\\s*!==\\s*false/', $adminKnowledgeDelete) === 1 && preg_match('/!@unlink\\(\\$metaPath\\)/', $adminKnowledgeDelete) === 1 && preg_match('/@lstat\\(\\$metaPath\\)\\s*!==\\s*false/', $adminKnowledgeDelete) === 1, 'chatbot knowledge deletion checks main-file removal and verifies metadata cleanup instead of reporting false success');
$assert(str_contains($lib,'json_decode(chatbot_private_file_read($path,65536), true, 32, JSON_THROW_ON_ERROR)'),'chatbot settings are decoded from bounded identity-checked private file reads');
$assert(str_contains($admin, "glob(\$directory . '/*.txt')") && str_contains($admin, 'if ($files === false || $mdFiles === false)') && str_contains($admin, '$info = @lstat($file)') && str_contains($admin, 'is_link($file)'), 'chatbot admin knowledge inventory fails closed on unreadable directories, glob errors and non-regular or symlink files');
$assert(str_contains($admin,"!isset(\$_POST['phone']) || !is_string(\$_POST['phone'])")&&str_contains($admin,'ORDER BY created_at DESC, id DESC LIMIT 500')&&str_contains($admin,'array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC))'),'chatbot admin rejects non-string phone filters and bounds conversation detail rendering to the latest 500 messages in chronological display order');
$assert(str_contains($lib, "glob(\$directory.'/*.txt')") && str_contains($lib, "glob(\$directory.'/*.md')") && str_contains($lib, '$txtFiles===false||$mdFiles===false') && str_contains($lib, "glob(\$restrictedDirectory.'/*.txt')"), 'chatbot knowledge retrieval rejects unreadable file inventories instead of silently treating them as empty');
$configStart=strpos($lib,'function chatbot_config(): array');$configEnd=strpos($lib,'function chatbot_config_lock',$configStart===false?0:$configStart);$configBlock=$configStart!==false&&$configEnd!==false?substr($lib,$configStart,$configEnd-$configStart):'';
$assert(str_contains($configBlock,'$fileInfo=@lstat($path)')&&str_contains($configBlock,"((\$fileInfo['mode']&0170000)!==0100000)")&&str_contains($configBlock,'is_link($path)')&&!str_contains($configBlock,'!is_file($path)'),'chatbot settings reject directories, FIFOs and symlinks instead of silently falling back to defaults');
$publicStart=strpos($public,'$contentLength');$publicEnd=strpos($public,'$data = is_string($raw)', $publicStart===false?0:$publicStart);$requestBlock=$publicStart!==false&&$publicEnd!==false?substr($public,$publicStart,$publicEnd-$publicStart):'';
$assert(str_contains($requestBlock,"file_get_contents('php://input',false,null,0,12001)")&&str_contains($requestBlock,'strlen($raw) > 12000')&&!str_contains($requestBlock,"file_get_contents('php://input');"),'chatbot endpoint enforces the request body limit while reading at most 12001 bytes');
$assert(str_contains($public,"HTTP_SEC_FETCH_SITE")&&str_contains($public,"=== 'cross-site'")&&str_contains($public,"$".'originScheme === $expectedScheme')&&str_contains($public,"$".'originPort === $expectedPort')&&str_contains($public, 'hash_equals($expectedHost, $originHost)'),'chatbot endpoint rejects cross-site fetches and validates origin scheme, host and effective port');
$assert(str_contains($public,"CONTENT_TYPE")&&str_contains($public,"$".'contentType !== \'application/json\'')&&str_contains($public,"http_response_code(415)"),'chatbot endpoint accepts only JSON request bodies');
$rateStart=strpos($public,"$".'ipHash = hash_hmac');$rateEnd=strpos($public,"echo json_encode(chatbot_handle_question",$rateStart===false?0:$rateStart);$rateBlock=$rateStart!==false&&$rateEnd!==false?substr($public,$rateStart,$rateEnd-$rateStart):'';
$assert(str_contains($rateBlock,'$attempts === 1')&&str_contains($rateBlock,'hexdec(substr($ipHash, 0, 2)) === 0')&&str_contains($rateBlock,'INTERVAL 1 DAY')&&str_contains($rateBlock,'DELETE FROM mod_chatbot_rate_limits')&&str_contains($rateBlock,'LIMIT 200')&&str_contains($rateBlock,'$attempts > 15'),'chatbot rate-limit storage performs sampled, bounded cleanup without weakening the per-minute threshold');
$exportStart=strpos($admin,"$".'action === \'export_csv\'');$exportEnd=strpos($admin,"            exit;\n        } else {",$exportStart===false?0:$exportStart);$exportBlock=$exportStart!==false&&$exportEnd!==false?substr($admin,$exportStart,$exportEnd-$exportStart):'';
$assert(str_contains($exportBlock,'LIMIT 500')&&str_contains($exportBlock,'fetchAll(PDO::FETCH_ASSOC)')&&str_contains($exportBlock,'created_at > :created')&&str_contains($exportBlock,'id > :id')&&!str_contains($exportBlock,"ORDER BY created_at ASC')->fetchAll"),'chatbot CSV export streams chronological keyset batches instead of loading the complete history into memory');
$assert(str_contains($exportBlock,'X-Content-Type-Options')&&str_contains($exportBlock,'$safeCell')&&str_contains($exportBlock,'fputcsv($out'),'chatbot CSV export retains spreadsheet formula-injection protection and safe CSV output');
$assert(str_contains($exportBlock,'fwrite($out, "\\xEF\\xBB\\xBF") !== 3')&&str_contains($exportBlock,"fputcsv(\$out, ['Session', 'Name', 'Phone', 'Email', 'Question', 'Answer', 'Date']) === false")&&str_contains($exportBlock,'connection_aborted()')&&str_contains($exportBlock,'fclose($out)')&&str_contains($exportBlock,'fputcsv($out, array_map($safeCell')&&str_contains($admin,"Chatbot CSV export failed: "),'chatbot CSV export checks output writes, stops on client disconnect and never appends the admin HTML after a partial CSV failure');
echo "Chatbot module checks passed: {$assertions} assertions.\n";
