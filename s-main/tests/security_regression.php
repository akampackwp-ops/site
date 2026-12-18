<?php
declare(strict_types=1);

/**
 * Static regression guards for security-sensitive outbound requests and endpoints.
 * These checks complement (but do not replace) runtime integration tests.
 */
$root = dirname(__DIR__);
$failures = [];

$read = static function (string $relative) use ($root): string {
    $path = $root . '/' . $relative;
    if (!is_file($path)) {
        throw new RuntimeException('Required security file is missing: ' . $relative);
    }
    $content = file_get_contents($path);
    if (!is_string($content)) {
        throw new RuntimeException('Unable to read security file: ' . $relative);
    }
    return $content;
};

$check = static function (string $label, bool $condition) use (&$failures): void {
    if (!$condition) $failures[] = $label;
};



$imageStyleLibraryIndex = $read('modules/image-style-library/index.php');
$check('Image style library admin storage must fail closed when private directory protection is unavailable', str_contains($imageStyleLibraryIndex, 'function image_style_library_private_ready') && str_contains($imageStyleLibraryIndex, 'is_link($directory)') && str_contains($imageStyleLibraryIndex, "fopen(\$deny, 'x')") && str_contains($imageStyleLibraryIndex, 'Require all denied') && str_contains($imageStyleLibraryIndex, 'if (($_SERVER[\'REQUEST_METHOD\'] ?? \'\') === \'POST\' && !$storageReady)'));

$check('Image style library metadata writes must use exclusive verified temporary files and atomic replacement', str_contains($imageStyleLibraryIndex, "fopen(\$temporary, 'x+b')") && str_contains($imageStyleLibraryIndex, 'random_bytes(16)') && str_contains($imageStyleLibraryIndex, 'hash_equals(hash(\'sha256\', $json), $tempHash)') && str_contains($imageStyleLibraryIndex, 'rename($temporary, $path)') && !str_contains($imageStyleLibraryIndex, 'ftruncate($handle, 0)'));
$check('Image style deletion must save metadata before unlinking the image file', strpos($imageStyleLibraryIndex, '$saveStyles($styles)') < strpos($imageStyleLibraryIndex, '@unlink($deleteReal)') && str_contains($imageStyleLibraryIndex, 'realpath($deletePath)'));
$check('Image style library JSON reads and writes must reject symlinks and cap metadata at 5 MB', str_contains($imageStyleLibraryIndex, 'function image_style_library_read_json') && str_contains($imageStyleLibraryIndex, 'function image_style_library_write_json') && str_contains($imageStyleLibraryIndex, '$maxBytes = 5 * 1024 * 1024') && str_contains($imageStyleLibraryIndex, 'lstat($path)') && str_contains($imageStyleLibraryIndex, 'fstat($handle)') && str_contains($imageStyleLibraryIndex, 'stream_get_contents($handle, $maxBytes + 1)') && !str_contains($imageStyleLibraryIndex, '@file_get_contents($metadataFile)') && !str_contains($imageStyleLibraryIndex, 'file_put_contents($metadataFile'));


$preparedMessagesIndex = $read('modules/prepared-messages/index.php');
$preparedMessagesImage = $read('modules/prepared-messages/image.php');
$check('Prepared message image storage must reject symlinked roots and fail closed without Apache deny rules', str_contains($preparedMessagesIndex, "is_link(APP_ROOT . '/storage')") && str_contains($preparedMessagesIndex, "fopen(\$denyFile, 'x')") && str_contains($preparedMessagesIndex, 'Require all denied') && str_contains($preparedMessagesIndex, 'Deny from all') && str_contains($preparedMessagesIndex, 'محافظت از تصاویر خصوصی تأیید نشد.'));
$check('Prepared message image serving must reject symlinked paths and cap files at 10 MB', str_contains($preparedMessagesImage, 'is_link($storageRoot)') && str_contains($preparedMessagesImage, 'is_link($filePath)') && str_contains($preparedMessagesImage, 'lstat($filePath)') && str_contains($preparedMessagesImage, 'fstat($handle)') && str_contains($preparedMessagesImage, '$handleStat[\'size\'] > 10 * 1024 * 1024') && str_contains($preparedMessagesImage, 'header(\'Content-Length: \' . strlen($imageBytes))'));

$imageStyleLibraryImageEndpoint = $read('modules/image-style-library/image.php');
$check('Image style library metadata reads must reject symlinks and cap JSON at 5 MB', str_contains($imageStyleLibraryImageEndpoint, 'function image_style_library_read_json') && str_contains($imageStyleLibraryImageEndpoint, 'is_link($path)') && str_contains($imageStyleLibraryImageEndpoint, '$maxBytes = 5 * 1024 * 1024') && str_contains($imageStyleLibraryImageEndpoint, 'lstat($path)') && str_contains($imageStyleLibraryImageEndpoint, 'fstat($handle)') && str_contains($imageStyleLibraryImageEndpoint, 'stream_get_contents($handle, $maxBytes + 1)') && !str_contains($imageStyleLibraryImageEndpoint, '@file_get_contents($metadataFile)'));
$check('Image style image serving must reject symlinked storage ancestors and unavailable database', str_contains($imageStyleLibraryImageEndpoint, "is_link(APP_ROOT . '/storage')") && str_contains($imageStyleLibraryImageEndpoint, "is_link(APP_ROOT . '/storage/private')") && str_contains($imageStyleLibraryImageEndpoint, 'if (!$pdo instanceof PDO)') && str_contains($imageStyleLibraryImageEndpoint, 'Cache-Control: private, no-store'));
$check('Image style library must reject a symlinked private directory', str_contains($imageStyleLibraryImageEndpoint, 'is_link($privateDir)'));
$check('Image style uploads must validate MIME consistency and cap image dimensions', str_contains($imageStyleLibraryIndex, 'getimagesize($tmp)') && str_contains($imageStyleLibraryIndex, '$imageInfo[0] > 6000') && str_contains($imageStyleLibraryIndex, '$imageInfo[1] > 6000') && str_contains($imageStyleLibraryIndex, '25000000') && str_contains($imageStyleLibraryIndex, "'mime'") && str_contains($imageStyleLibraryIndex, '!== $mime'));
$check('Image style analysis reads must use a verified handle and a 25 MB streaming cap', str_contains($imageStyleLibraryIndex, 'fopen($destination') && str_contains($imageStyleLibraryIndex, 'fstat($imageHandle)') && str_contains($imageStyleLibraryIndex, 'stream_get_contents($imageHandle, 25 * 1024 * 1024 + 1)') && str_contains($imageStyleLibraryIndex, 'strlen($imageBytes) > 25 * 1024 * 1024'));
$check('Image style serving must verify opened file identity, cap bytes and validate image dimensions before output', str_contains($imageStyleLibraryImageEndpoint, 'fopen($realFile') && str_contains($imageStyleLibraryImageEndpoint, 'lstat($realFile)') && str_contains($imageStyleLibraryImageEndpoint, 'fstat($imageHandle)') && str_contains($imageStyleLibraryImageEndpoint, 'stream_get_contents($imageHandle, 25 * 1024 * 1024 + 1)') && str_contains($imageStyleLibraryImageEndpoint, 'getimagesizefromstring($imageBytes)') && str_contains($imageStyleLibraryImageEndpoint, 'echo $imageBytes'));




$taxonomyPreviewStore = $read('modules/wordpress_publishing/services/TaxonomyPreviewStore.php');
$check('Taxonomy preview JSON must be capped at 64 KB on save, read and consume', str_contains($taxonomyPreviewStore, 'strlen($previewJson) > 65536') && str_contains($taxonomyPreviewStore, 'strlen($rawPreview) > 65536') && str_contains($taxonomyPreviewStore, 'strlen($rawPreview) <= 65536'));


$wordpressPublishEndpoint = $read('modules/wordpress_publishing/publish.php');
$check('Unexpected WordPress publishing errors must be logged with an ID and not exposed in JSON', str_contains($wordpressPublishEndpoint, "error_log('[WordPress publishing][' . \$errorId . ']") && str_contains($wordpressPublishEndpoint, "'error_id' => \$errorId") && !str_contains($wordpressPublishEndpoint, "'انتشار انجام نشد: ' . \$e->getMessage()"));

$topicPlanner = $read('modules/wordpress_publishing/services/TopicPlanner.php');
$check('Topic planner reservation claims must revalidate user, site and profile ownership atomically', str_contains($topicPlanner, "WHERE id = :id AND user_id = :user_id AND site_key = :site AND profile_hash = :profile AND status = 'pending'") && str_contains($topicPlanner, "'user_id' => \$this->userId, 'site' => \$this->siteKey, 'profile' => \$this->profileHash"));

$operationsApi = $read('modules/user-management/operations_api.php');


$check('Operations API JSON manifests must reject symlinks and cap reads at 5 MB', str_contains($operationsApi, '$maxBytes=5*1024*1024') && str_contains($operationsApi, 'is_link($path)') && str_contains($operationsApi, 'if(!file_exists($path))return [];') && str_contains($operationsApi, 'if(!is_file($path))throw new RuntimeException') && str_contains($operationsApi, 'lstat($path)') && str_contains($operationsApi, 'fstat($handle)') && str_contains($operationsApi, 'stream_get_contents($handle,$maxBytes+1)') && str_contains($operationsApi, 'ops_read_json_array($rulesFile') && !str_contains($operationsApi, 'file_get_contents($rulesFile)'));
$check('Operations API manifest mutation locks must reject symlinks and validate inode identity', str_contains($operationsApi, 'function ops_open_lock(') && str_contains($operationsApi, 'is_link(dirname($path))') && str_contains($operationsApi, 'ops_open_lock($lockPath,LOCK_EX'));
$check('Operations API file reads must enforce the current tenant root and reject directory symlinks', str_contains($operationsApi, 'function ops_safe_image_path(string $directory, string $filename, ?string $expectedRoot = null)') && str_contains($operationsApi, 'is_link($directory)') && str_contains($operationsApi, 'is_link($expectedRoot)') && str_contains($operationsApi, 'strpos($root,$rootLimit.DIRECTORY_SEPARATOR)') && str_contains($operationsApi, 'ops_safe_image_path($dir,$filename,'));
$check('Operations API private image responses must use bounded verified handles and validate image dimensions', str_contains($operationsApi, 'function ops_send_private_image(') && str_contains($operationsApi, 'stream_get_contents($handle,$maxBytes+1)') && str_contains($operationsApi, 'getimagesizefromstring($bytes)') && str_contains($operationsApi, '$maxBytes=25*1024*1024') && str_contains($operationsApi, 'echo $bytes;exit;') && !str_contains($operationsApi, 'readfile($real)') && !str_contains($operationsApi, 'readfile($full)'));
$check('Admin logo and operation image routes must reject symlinked tenant directory ancestry', str_contains($operationsApi, "if(is_link(\$uploadRoot)||is_link(\$userRoot)||is_link(\$dir))") && str_contains($operationsApi, "ops_operation_image_directory(\$base,(int)\$uid,\$operationId,false)") && str_contains($operationsApi, "is_link(\$full)"));

$check('Operations API style preview manifest must use the bounded JSON reader', str_contains($operationsApi, "ops_read_json_array(\$manifest,'فهرست سبک‌های تصویری')"));


$check('Operation image directories must be confined to the tenant root and reject symlinks', str_contains($operationsApi, 'function ops_operation_image_directory') && str_contains($operationsApi, 'foreach([$uploadRoot,$userRoot,$operationsRoot,$directory] as $candidate)if(is_link($candidate))') && str_contains($operationsApi, '$realDirectory!==$realOperationsRoot.DIRECTORY_SEPARATOR.$operationId'));
$check('Operation image directories must install and verify private Apache deny rules before uploads', str_contains($operationsApi, 'function ops_protect_private_image_directory') && str_contains($operationsApi, "fopen(\$accessFile,'x')") && str_contains($operationsApi, 'Require all denied') && str_contains($operationsApi, 'Deny from all') && str_contains($operationsApi, 'ops_protect_private_image_directory($dir)') && str_contains($operationsApi, 'move_uploaded_file($file'));
$check('Operations API private access rules must be read through a verified handle with a 4 KB cap', str_contains($operationsApi, "fopen(\$accessFile,'rb')") && str_contains($operationsApi, 'fstat($accessHandle)') && str_contains($operationsApi, 'stream_get_contents($accessHandle,4097)') && str_contains($operationsApi, '$handleStat[\'size\']>4096'));
$check('Operations API image style settings must use bounded symlink-safe JSON reads', str_contains($operationsApi, "ops_read_json_array(\$path,'تنظیمات کتابخانه سبک')") && str_contains($operationsApi, "catch(Throwable \$e){error_log('[Image style library settings]"));


$check('Operations API WordPress activation checks must reject private targets and pin public DNS', str_contains($operationsApi, 'function ops_wordpress_target') && str_contains($operationsApi, 'FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE') && str_contains($operationsApi, 'DNS_AAAA') && str_contains($operationsApi, 'CURLOPT_RESOLVE') && str_contains($operationsApi, 'ops_wordpress_target($siteUrl)'));
$check('Operations API WordPress targets must reject trailing-dot hosts and IPv4-mapped IPv6', str_contains($operationsApi, '$rawHost!==rtrim') && str_contains($operationsApi, 'substr($packed,0,12)') && str_contains($operationsApi, 'ops_public_ip_is_safe($ip)'));
$check('Operations API direct OpenAI multi-requests must validate and pin public DNS results', str_contains($operationsApi, 'function ops_openai_public_resolve') && str_contains($operationsApi, 'DNS_A|DNS_AAAA') && str_contains($operationsApi, 'CURLOPT_RESOLVE=>ops_openai_public_resolve()'));
$check('Operations API WordPress activation requests must disable redirects and stream-cap responses', str_contains($operationsApi, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($operationsApi, 'CURLOPT_WRITEFUNCTION') && str_contains($operationsApi, '$maxWpCheckBytes=1048576'));
$check('Operations API direct OpenAI requests must restrict the official origin and use bounded secure multi requests', str_contains($operationsApi, 'function ops_openai_base_url') && str_contains($operationsApi, 'api.openai.com') && str_contains($operationsApi, 'function ops_openai_add_multi_request') && str_contains($operationsApi, 'CURLOPT_RETURNTRANSFER=>false') && str_contains($operationsApi, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($operationsApi, 'CURLOPT_SSL_VERIFYPEER=>true') && str_contains($operationsApi, 'CURLOPT_SSL_VERIFYHOST=>2') && str_contains($operationsApi, 'CURLPROTO_HTTPS') && str_contains($operationsApi, '$maxResponseBytes=2*1024*1024') && str_contains($operationsApi, '20*1024*1024'));
$check('Operations API image selector memory and request payloads must have aggregate byte limits', str_contains($operationsApi, '$selectorCatalogBytes+strlen($bytes)>16*1024*1024') && str_contains($operationsApi, '$selectorImageBytes+$entryBytes>8*1024*1024') && str_contains($operationsApi, '$replacementImageBytes+strlen($bytes)>8*1024*1024'));
$check('Operations API AI image inputs must use bounded inode-verified reads and validate actual image dimensions', str_contains($operationsApi, 'function ops_read_image_bytes(string $path, int $maxBytes): ?array') && str_contains($operationsApi, 'stream_get_contents($handle,$maxBytes+1)') && str_contains($operationsApi, 'getimagesizefromstring($bytes)') && str_contains($operationsApi, '$maxBytes') && str_contains($operationsApi, 'ops_read_image_bytes($entry[\'path\']') && str_contains($operationsApi, 'ops_read_image_bytes($companyPath') && str_contains($operationsApi, 'ops_read_image_bytes($path,$maxVisionBytes-$visionBytes)') && str_contains($operationsApi, 'ops_read_image_bytes($full,2*1024*1024)'));
$check('Operations API tenant image owner markers must be read with a verified handle and a tiny byte cap', str_contains($operationsApi, 'function ops_read_site_owner_key(string $path): string') && str_contains($operationsApi, 'stream_get_contents($handle,81)') && str_contains($operationsApi, 'ops_read_site_owner_key($ownerFile)') && str_contains($operationsApi, 'ops_read_site_owner_key($userRootForRoots'));


$operationsErrorHandler = substr($operationsApi, (int)strrpos($operationsApi, '} catch(Throwable $e){'));
$operationsErrorResponse = substr($operationsErrorHandler, (int)strrpos($operationsErrorHandler, 'ops_json(500,'));
$check('Operations API errors must log details but not expose them in JSON responses', str_contains($operationsErrorHandler, '$e->getFile()') && str_contains($operationsErrorHandler, '$e->getTraceAsString()') && str_contains($operationsErrorResponse, '\'error_id\'=>$errorId') && !str_contains($operationsErrorResponse, '$e->getFile()') && !str_contains($operationsErrorResponse, '$e->getTraceAsString()') && !str_contains($operationsErrorResponse, '$e->getMessage()'));

$titleFeedback = $read('modules/user-management/title_feedback_api.php');
$check('Title feedback API must require POST and CSRF', str_contains($titleFeedback, "header('Allow: POST')") && str_contains($titleFeedback, "title_feedback_json(405") && str_contains($titleFeedback, "csrf_is_valid"));
$check('Negative title feedback must verify the topic belongs to the active operation', str_contains($titleFeedback, 'if(!$topic||!in_array($slot') && str_contains($titleFeedback, "WHERE id=:oid AND user_id=:uid AND status='active'"));
$check('Negative title feedback must match the model recorded for the selected title slot', str_contains($titleFeedback, '$slotModel!==$postedModel'));


$check('Title feedback edit and negative inputs must reject invalid UTF-8 and cap stored text length', str_contains($titleFeedback, "mb_strlen(\$old,'UTF-8')>5000") && str_contains($titleFeedback, "mb_strlen(\$edited,'UTF-8')>5000") && str_contains($titleFeedback, "preg_match('//u',\$old)") && str_contains($titleFeedback, "preg_match('//u',\$edited)") && str_contains($titleFeedback, '!in_array($model,$allowed,true)'));





$keywordBankGenerate = $read('modules/user-management/keyword-bank_generate.php');
$check('Keyword bank image and document paths must remain inside the current user uploads tree', str_contains($keywordBankGenerate, 'function keyword_ai_safe_file(string $dir,string $name,string $expectedRoot)') && str_contains($keywordBankGenerate, 'is_link($expectedRoot)') && str_contains($keywordBankGenerate, 'strpos($root,$rootLimit.DIRECTORY_SEPARATOR)===0') && str_contains($keywordBankGenerate, 'keyword_ai_safe_file($dir,$stored,$userRoot)'));
$check('Keyword bank image processing must validate source size and dimensions before reading/decoding', str_contains($keywordBankGenerate, '$before[\'size\']>5*1024*1024') && str_contains($keywordBankGenerate, 'getimagesizefromstring($bytes)') && str_contains($keywordBankGenerate, '$info[0]*$info[1]>24000000') && str_contains($keywordBankGenerate, 'fstat($handle)'));
$check('Keyword bank multimodal inputs must bound aggregate image and document source bytes', str_contains($keywordBankGenerate, '$totalSourceImageBytes+$sourceImageSize>50*1024*1024') && str_contains($keywordBankGenerate, '$totalImageBytes>15000000') && str_contains($keywordBankGenerate, '$totalDocumentSourceBytes+$docSize>50*1024*1024') && str_contains($keywordBankGenerate, '$docSize>10*1024*1024'));
$check('Keyword bank manifest reads and unexpected errors must be bounded and sanitized', str_contains($keywordBankGenerate, 'is_link($path)') && str_contains($keywordBankGenerate, '$before[\'size\']>5*1024*1024') && str_contains($keywordBankGenerate, 'شناسه پیگیری:') && !str_contains($keywordBankGenerate, "keyword_ai_json(500,['success'=>false,'message'=>\$e->getMessage()])"));
$keywordBank = $read('modules/user-management/keyword-bank_api.php');
$check('Keyword bank API must reject malformed keyword input and cap each batch at 100 entries', str_contains($keywordBank, '$rawKeywords=$_POST[\'keywords\']??\'\';if(!is_string($rawKeywords))') && str_contains($keywordBank, 'if(count($parts)>100)') && str_contains($keywordBank, 'mb_strlen($word,\'UTF-8\')>500'));
$check('Keyword bank API must reject non-POST requests', str_contains($keywordBank, "REQUEST_METHOD") && str_contains($keywordBank, "header('Allow: POST')") && str_contains($keywordBank, "keyword_bank_json(405"));
$check('Keyword bank API must authenticate admin and validate CSRF', str_contains($keywordBank, "auth_current_user") && str_contains($keywordBank, "role") && str_contains($keywordBank, "csrf_is_valid"));

$secretStore = $read('app/secret_store.php');
$secretKeyFunction = substr($secretStore, (int)strpos($secretStore, 'function app_secret_key'));
$secretKeyFunction = substr($secretKeyFunction, 0, (int)strpos($secretKeyFunction, 'function app_secrets_read'));
$check('System encryption key storage must reject symlinks and serialize key creation', str_contains($secretStore, 'is_link($storage)') && str_contains($secretKeyFunction, 'is_link($file)') && str_contains($secretKeyFunction, 'is_link($lockPath)') && str_contains($secretKeyFunction, 'flock($lock, LOCK_EX)') && str_contains($secretKeyFunction, 'fopen'));

$check('System secret directory deny files must be created exclusively and verified', str_contains($secretStore, "fopen(\$deny, 'x')") && str_contains($secretStore, 'Require all denied') && str_contains($secretStore, 'Deny from all') && str_contains($secretStore, 'is_link($deny)'));
$check('System encryption key lock identity and key reads must be verified and bounded', str_contains($secretKeyFunction, 'lstat($lockPath)') && str_contains($secretKeyFunction, 'fstat($lock)') && str_contains($secretKeyFunction, 'stream_get_contents($keyHandle, 45)') && str_contains($secretKeyFunction, 'strlen($encodedKey) !== 44'));

$check('Encrypted system secrets writes must use exclusive private temporary files and verify before rename', str_contains($secretStore, "fopen(\$tmp, 'x+b')") && str_contains($secretStore, 'random_bytes(16)') && str_contains($secretStore, 'hash_equals(hash(\'sha256\', $payload), $tempHash)') && str_contains($secretStore, 'rename($tmp, $target)') && !str_contains($secretStore, 'file_put_contents($tmp'));
$check('Encrypted system secrets envelope reads must reject symlinks and cap file size', str_contains($secretStore, 'function app_secret_read_envelope') && str_contains($secretStore, '$maxBytes = 1024 * 1024') && str_contains($secretStore, 'stream_get_contents($handle, $maxBytes + 1)') && str_contains($secretStore, 'fstat($handle)'));
$check('System encryption key and lock files must use restrictive permissions', str_contains($secretStore, 'chmod($dir, 0700)') && str_contains($secretKeyFunction, 'chmod($lockPath, 0600)') && str_contains($secretKeyFunction, 'chmod($file, 0600)'));

$userDataManager = $read('app/UserDataManager.php');
$check('Customer file cleanup must reject symlinked path ancestors before recursive deletion', str_contains($userDataManager, 'function hasSymlinkAncestor') && str_contains($userDataManager, 'self::hasSymlinkAncestor($path)') && str_contains($userDataManager, 'self::hasSymlinkAncestor($allowedParent)') && str_contains($userDataManager, 'realpath(dirname($path)) !== realpath($allowedParent)'));

$tenantSettings = $read('app/tenant_settings.php');
$tenantKeyFunction = substr($tenantSettings, (int)strpos($tenantSettings, 'function tenant_settings_key'));
$tenantKeyFunction = substr($tenantKeyFunction, 0, (int)strpos($tenantKeyFunction, 'function tenant_settings_read'));
$check('Tenant encryption keys must reject symlinked storage directories and key files', str_contains($tenantKeyFunction, 'is_link($storageRoot)') && str_contains($tenantKeyFunction, 'is_link($privateRoot)') && str_contains($tenantKeyFunction, 'is_link($dir)') && str_contains($tenantKeyFunction, 'is_link($keyFile)'));
$check('Tenant encryption key storage must enforce restrictive permissions on every private directory and key file', str_contains($tenantKeyFunction, 'chmod($privateDirectory, 0700)') && str_contains($tenantKeyFunction, '[$storageRoot, $privateRoot, $dir]') && str_contains($tenantKeyFunction, 'chmod($keyFile, 0600)'));


$tenantSettingsReadFunction = substr($tenantSettings, (int)strpos($tenantSettings, 'function tenant_settings_read_envelope'));
$tenantSettingsWriteFunction = substr($tenantSettings, (int)strpos($tenantSettings, 'function tenant_settings_write'));
$check('Tenant settings envelope reads must reject symlinks and cap reads at one megabyte', str_contains($tenantSettingsReadFunction, '$maxBytes = 1024 * 1024') && str_contains($tenantSettingsReadFunction, 'is_link($path)') && str_contains($tenantSettingsReadFunction, 'lstat($path)') && str_contains($tenantSettingsReadFunction, 'fstat($handle)') && str_contains($tenantSettingsReadFunction, 'stream_get_contents($handle, $maxBytes + 1)'));
$check('Tenant settings metadata and legacy messenger files must use bounded inode-verified reads', str_contains($tenantSettings, 'function tenant_settings_read_small_file(string $path, int $maxBytes): ?string') && str_contains($tenantSettings, 'tenant_settings_read_small_file($deny, 4096)') && str_contains($tenantSettings, 'tenant_settings_read_small_file($centralFile, 1024 * 1024)') && str_contains($tenantSettings, 'stream_get_contents($handle, $maxBytes + 1)'));
$check('Tenant settings protection and messenger migration marker permissions must fail closed', str_contains($tenantKeyFunction, 'chmod($deny, 0600))') && str_contains($tenantSettings, 'fopen($marker, \'xb\')') && str_contains($tenantSettings, 'chmod($marker, 0600)'));

$check('Tenant encryption key reads must verify regular-file identity and exact encoded length', str_contains($tenantKeyFunction, 'lstat($keyFile)') && str_contains($tenantKeyFunction, 'fstat($keyHandle)') && str_contains($tenantKeyFunction, 'stream_get_contents($keyHandle, 45)') && str_contains($tenantKeyFunction, 'strlen($encodedKey) !== 44'));
$check('Tenant settings writes must use exclusive private temporary files and verify before atomic rename', str_contains($tenantSettingsWriteFunction, "fopen(\$tmp, 'xb')") && str_contains($tenantSettingsWriteFunction, 'random_bytes(16)') && str_contains($tenantSettingsWriteFunction, 'hash_equals(hash(\'sha256\', $payload), $tempHash)') && str_contains($tenantSettingsWriteFunction, 'rename($tmp, $target)'));
$check('Tenant settings protection file must be created exclusively, validated and chmodded', str_contains($tenantKeyFunction, "fopen(\$deny, 'x')") && str_contains($tenantKeyFunction, 'Require all denied') && str_contains($tenantKeyFunction, 'Deny from all') && str_contains($tenantKeyFunction, '$denyRules') && str_contains($tenantKeyFunction, 'chmod($deny, 0600)'));


$register = $read('register.php');
$registerInsertStart = strpos($register, '$pdo->beginTransaction();');
$registerInsertEnd = strpos($register, "header('Location: login.php?registered=1')", $registerInsertStart);
$registerInsertBlock = $registerInsertStart !== false && $registerInsertEnd !== false ? substr($register, $registerInsertStart, $registerInsertEnd - $registerInsertStart) : '';
$check('Registration must validate scalar inputs and atomically create the user and business profile', str_contains($register, 'is_string($companyInput)') && str_contains($register, 'strlen($password) > 1024') && str_contains($registerInsertBlock, '$pdo->beginTransaction()') && str_contains($registerInsertBlock, '$pdo->commit()') && str_contains($register, '$pdo->rollBack()'));

$profileUpdate = $read('profile_update.php');
$profileTransactionStart = strpos($profileUpdate, '$pdo->beginTransaction();');
$profileTransactionEnd = strpos($profileUpdate, "profile_json(200", $profileTransactionStart);
$profileTransactionBlock = $profileTransactionStart !== false && $profileTransactionEnd !== false ? substr($profileUpdate, $profileTransactionStart, $profileTransactionEnd - $profileTransactionStart) : '';
$check('Profile and business profile updates must commit atomically and roll back on failure', str_contains($profileTransactionBlock, '$business->execute(') && str_contains($profileTransactionBlock, '$pdo->commit()') && str_contains($profileUpdate, 'if($pdo->inTransaction())$pdo->rollBack()'));


$wordpressCredentialsImage = $read('modules/wordpress_credentials/generate_image.php');
$check('WordPress credentials image generation must resolve and pin every public provider IP and reject unsafe DNS answers', str_contains($wordpressCredentialsImage, 'function ig_image_public_resolution') && str_contains($wordpressCredentialsImage, 'DNS_A | DNS_AAAA') && str_contains($wordpressCredentialsImage, 'FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE') && str_contains($wordpressCredentialsImage, 'CURLOPT_RESOLVE=>$resolve') && str_contains($wordpressCredentialsImage, '$host !== rtrim($host, \'.\')'));

$instagramConnect = $read('modules/instagram_connect/index.php');
$instagramPostGuard = strpos($instagramConnect, 'if (($_SERVER[\'REQUEST_METHOD\'] ?? \'GET\') === \'POST\')');
$instagramPostGuardEnd = strpos($instagramConnect, '$telegramGatewayKey =', $instagramPostGuard);
$instagramPostGuardBlock = $instagramPostGuard !== false && $instagramPostGuardEnd !== false ? substr($instagramConnect, $instagramPostGuard, $instagramPostGuardEnd - $instagramPostGuard) : '';
$check('Messenger settings must reject array and nested form values before processing credentials or external requests', str_contains($instagramPostGuardBlock, 'foreach ($_POST as $postKey => $postValue)') && str_contains($instagramPostGuardBlock, '!is_string($postValue)') && str_contains($instagramPostGuardBlock, 'http_response_code(400)') && str_contains($instagramPostGuardBlock, 'return;'));


$backup = $read('backup.php');
$check('Full backup temporary files must use high-entropy names and exclusive creation', str_contains($backup, 'random_bytes(16)') && str_contains($backup, "'x+b'") && str_contains($backup, 'ZipArchive::EXCL'));
$check('Full backup ZIP must use exclusive creation and never overwrite an existing archive', str_contains($backup, 'ZipArchive::CREATE | ZipArchive::EXCL') && !str_contains($backup, 'ZipArchive::OVERWRITE'));
$check('Full backup must require an authenticated administrator and a valid CSRF token', str_contains($backup, 'auth_current_user($pdo)') && str_contains($backup, "!== 'admin'") && str_contains($backup, 'csrf_is_valid($token)'));
$check('Full backup plaintext archive and SQL dump must be created with restrictive permissions and removed after delivery', str_contains($backup, 'umask(0077)') && str_contains($backup, 'chmod($zipPath, 0600)') && str_contains($backup, 'chmod($sqlPath, 0600)') && str_contains($backup, '@unlink($zipPath)') && str_contains($backup, '@unlink($sqlPath)'));

$check('Temporary backup artifacts must be created with restrictive permissions', str_contains($backup, '$previousUmask = umask(0077)') && str_contains($backup, 'chmod($sqlPath, 0600)') && str_contains($backup, 'chmod($zipPath, 0600)') && str_contains($backup, 'umask($previousUmask)'));

$registration = $read('register.php');
$profileUpdate = $read('profile_update.php');
$check('Registration and password changes must enforce the same minimum password length', str_contains($registration, 'strlen($password) < 10') && str_contains($profileUpdate, 'strlen($new)<10'));
$check('Profile updates must reject non-string input and cap password verification and hashing inputs', str_contains($profileUpdate, '!is_string($companyInput)') && str_contains($profileUpdate, '!is_string($emailInput)') && str_contains($profileUpdate, '!is_string($currentInput)') && str_contains($profileUpdate, '!is_string($newInput)') && str_contains($profileUpdate, '!is_string($confirmInput)') && str_contains($profileUpdate, 'strlen($new)>1024') && str_contains($profileUpdate, 'strlen($current)>1024') && str_contains($profileUpdate, 'strlen($confirm)>1024'));

$check('Changing a password must rotate the authenticated session identifier', str_contains($profileUpdate, 'password_hash($new,PASSWORD_DEFAULT)') && str_contains($profileUpdate, 'session_regenerate_id(true)'));

$authSource = $read('app/auth.php');
$authLogoutStart = strpos($authSource, 'function auth_logout(): void');
$authLogoutEnd = strpos($authSource, 'function auth_redirect_for_user', $authLogoutStart);
$authLogoutBlock = $authLogoutStart !== false && $authLogoutEnd !== false ? substr($authSource, $authLogoutStart, $authLogoutEnd - $authLogoutStart) : '';
$check('Logout must clear session data, expire the browser cookie, and destroy the server session', str_contains($authLogoutBlock, '$_SESSION = [];') && str_contains($authLogoutBlock, 'session_get_cookie_params()') && str_contains($authLogoutBlock, 'setcookie(session_name()') && str_contains($authLogoutBlock, 'session_unset()') && str_contains($authLogoutBlock, 'session_destroy()'));

$logout = $read('logout.php');
$headerView = $read('app/views/header.php');
$check('Logout must require POST and validate CSRF before ending the session', str_contains($logout, "REQUEST_METHOD") && str_contains($logout, "header('Allow: POST')") && str_contains($logout, 'csrf_is_valid') && strpos($logout, 'csrf_is_valid') < strpos($logout, 'auth_logout()'));

$loginEndpoint = $read('login.php');
$check('Login must reject non-scalar form values and bound email and password lengths before database authentication', str_contains($loginEndpoint, "\$emailInput = \$_POST['email'] ?? null") && str_contains($loginEndpoint, "\$passwordInput = \$_POST['password'] ?? null") && str_contains($loginEndpoint, '!is_string($emailInput) || !is_string($passwordInput)') && str_contains($loginEndpoint, 'strlen($email) > 190 || strlen($password) > 1024') && strpos($loginEndpoint, 'strlen($email) > 190') < strpos($loginEndpoint, 'auth_login($pdo, $email, $password)'));
$authSource = $read('app/auth.php');
$check('Login must apply a database-backed per-IP failure limit with a rolling 15-minute window and temporary block', str_contains($authSource, 'auth_login_rate_limits') && str_contains($authSource, 'FOR UPDATE') && str_contains($authSource, 'time() - 900') && str_contains($authSource, '$attempts >= 20') && str_contains($authSource, 'DATE_ADD(NOW(), INTERVAL 15 MINUTE)'));
$check('Login rate limits must use validated remote IPs, clear on success, and return HTTP 429 when blocked', str_contains($authSource, 'FILTER_VALIDATE_IP') && str_contains($loginEndpoint, 'auth_login_clear_failures($pdo)') && str_contains($loginEndpoint, 'auth_login_record_failure($pdo)') && str_contains($loginEndpoint, 'auth_login_is_rate_limited($pdo)') && str_contains($loginEndpoint, 'http_response_code(429)'));
$check('The account menu must submit logout with a CSRF token', str_contains($headerView, 'action="logout.php"') && str_contains($headerView, 'name="csrf_token"'));

$bootstrap = $read('app/bootstrap.php');
$check('Browser sessions must enable strict mode and cookie-only transport', str_contains($bootstrap, "session.use_strict_mode', '1'") && str_contains($bootstrap, "session.use_only_cookies', '1'") && str_contains($bootstrap, "session.use_trans_sid', '0'"));
$check('Browser session cookies must be HttpOnly and SameSite Lax', str_contains($bootstrap, "'httponly' => true") && str_contains($bootstrap, "'samesite' => 'Lax'"));
$check('Browser session cookies must be Secure on direct HTTPS requests', str_contains($bootstrap, '\'secure\' => $isHttps') && str_contains($bootstrap, "strtolower((string)\$_SERVER['HTTPS']) !== 'off'"));

$operationToggle = $read('modules/user-management/operation_toggle.php');
$check('Activation image manifests must reject symlinks, verify file identity, and enforce byte and entry limits', str_contains($operationToggle, 'function operation_toggle_read_manifest(') && str_contains($operationToggle, 'lstat($path)') && str_contains($operationToggle, 'fstat($handle)') && str_contains($operationToggle, '2 * 1024 * 1024 + 1') && str_contains($operationToggle, 'count($items) > 500') && !str_contains($operationToggle, 'file_get_contents($path)'));
$check('Operation toggle WordPress checks must reject trailing-dot, malformed, private and mapped IPv6 targets', str_contains($operationToggle, '$rawHost !== rtrim($rawHost, \'.\')') && str_contains($operationToggle, 'operation_toggle_public_ip_is_safe') && str_contains($operationToggle, 'substr($packed, 0, 12)') && str_contains($operationToggle, 'isset($parts[\'query\'])'));
$check('Operation toggle WordPress checks must pin all validated public DNS addresses without redirects', str_contains($operationToggle, 'DNS_A | DNS_AAAA') && str_contains($operationToggle, 'CURLOPT_RESOLVE') && str_contains($operationToggle, 'CURLOPT_FOLLOWLOCATION => false'));
$check('Operation toggle failures must not expose raw exception details to users', str_contains($operationToggle, 'error_log(\'[Content operation activation] \' . $e->getMessage())') && str_contains($operationToggle, 'بررسی یا تغییر وضعیت عملیات ناموفق بود.'));
$check('WordPress activation check must require HTTPS and reject local or credential-bearing URLs', str_contains($operationToggle, 'parse_url') && str_contains($operationToggle, 'https') && str_contains($operationToggle, 'isset($parts') && str_contains($operationToggle, 'localhost'));
$check('WordPress activation check must reject private/reserved DNS results and pin public addresses', str_contains($operationToggle, 'dns_get_record($rawHost, DNS_A | DNS_AAAA)') && str_contains($operationToggle, 'operation_toggle_public_ip_is_safe($ip)') && str_contains($operationToggle, 'FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE') && str_contains($operationToggle, 'CURLOPT_RESOLVE'));
$check('WordPress activation check must disable redirects, verify TLS, and cap response size', str_contains($operationToggle, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($operationToggle, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($operationToggle, 'CURLOPT_SSL_VERIFYHOST => 2') && str_contains($operationToggle, '2 * 1024 * 1024'));

$publisher = $read('modules/wordpress_publishing/services/ArticlePublisher.php');
$check('WordPress REST redirects must remain disabled', (bool)preg_match('/CURLOPT_FOLLOWLOCATION\s*=>\s*false/', $publisher));
$check('WordPress REST must pin validated DNS results', str_contains($publisher, 'CURLOPT_RESOLVE') && str_contains($publisher, 'wordpressResolveEntries'));
$check('WordPress article publishing responses must be capped while streaming', str_contains($publisher, 'CURLOPT_RETURNTRANSFER => false') && str_contains($publisher, '$maxResponseBytes = 16 * 1024 * 1024') && str_contains($publisher, 'CURLOPT_WRITEFUNCTION') && str_contains($publisher, 'strlen($response) + $length > $maxResponseBytes'));
$check('WordPress article publisher must cap image manifests and validate bounded WebP thumbnails before GD decoding', str_contains($publisher, 'stream_get_contents($handle, 2 * 1024 * 1024 + 1)') && str_contains($publisher, 'strlen($raw) > 2 * 1024 * 1024') && str_contains($publisher, 'filesize($realPath)') && str_contains($publisher, '800 * 1024 + 1') && str_contains($publisher, 'getimagesizefromstring($bytes)') && str_contains($publisher, "'image/webp'"));

$check('WordPress REST must validate the configured origin', str_contains($publisher, 'validateWordPressOrigin'));
$check('WordPress REST must reject private/reserved resolved addresses', str_contains($publisher, 'FILTER_FLAG_NO_PRIV_RANGE') && str_contains($publisher, 'FILTER_FLAG_NO_RES_RANGE'));

$seoAnalyze = $read('modules/seo-check/analyze.php');
$check('SEO analysis Google API helper must allow only the fixed HTTPS Google API origin', str_contains($seoAnalyze, 'parse_url($url)') && str_contains($seoAnalyze, 'www.googleapis.com') && str_contains($seoAnalyze, 'https'));
$check('SEO analysis Google API requests must disable redirects, verify TLS, and stream-cap responses', str_contains($seoAnalyze, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($seoAnalyze, 'CURLOPT_SSL_VERIFYPEER=>true') && str_contains($seoAnalyze, 'CURLOPT_SSL_VERIFYHOST=>2') && str_contains($seoAnalyze, '$maxResponseBytes=5*1024*1024') && str_contains($seoAnalyze, 'CURLOPT_WRITEFUNCTION'));

$seoCheckPage = $read('modules/seo-check/index.php');
$check('Google OAuth initiation must use a CSRF-protected POST form', str_contains($seoCheckPage, 'action="gsc-oauth.php"') && str_contains($seoCheckPage, 'name="csrf_token"') && str_contains($seoCheckPage, 'name="action" value="start"'));
$feedbackPoll = $read('modules/feedback/poll.php');
$check('Notification polling must not create or alter database schema', !str_contains($feedbackPoll, 'CREATE TABLE') && !str_contains($feedbackPoll, 'ALTER TABLE') && str_contains($feedbackPoll, 'information_schema.tables') && str_contains($feedbackPoll, 'admin_notifications'));
$feedbackSubmit = $read('modules/feedback/submit.php');
$check('Feedback submission must reject non-scalar CSRF and form values before persistence', str_contains($feedbackSubmit, '!is_string($csrfToken)||!csrf_is_valid($csrfToken)') && str_contains($feedbackSubmit, '!is_string($typeInput)||!is_string($messageInput)') && str_contains($feedbackSubmit, 'strlen($message)>20000') && strpos($feedbackSubmit, '!is_string($messageInput)') < strpos($feedbackSubmit, 'INSERT INTO user_feedback'));
$seoAnalyze = $read('modules/seo-check/analyze.php');
$check('SEO analysis request bodies must have a bounded input size', str_contains($seoAnalyze, "file_get_contents('php://input',false,null,0,2097153)") && str_contains($seoAnalyze, 'strlen($rawInput)>2097152'));
$check('SEO Search Console API calls must use bounded streaming responses and secure HTTPS', str_contains($seoAnalyze, '$maxResponseBytes=5*1024*1024') && str_contains($seoAnalyze, 'CURLOPT_WRITEFUNCTION') && str_contains($seoAnalyze, 'CURLOPT_RETURNTRANSFER=>false') && str_contains($seoAnalyze, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($seoAnalyze, 'CURLOPT_SSL_VERIFYPEER=>true') && str_contains($seoAnalyze, 'CURLOPT_SSL_VERIFYHOST=>2') && str_contains($seoAnalyze, 'CURLPROTO_HTTPS'));
$check('SEO OAuth token refresh must have a bounded streaming response', str_contains($seoAnalyze, '$maxTokenResponseBytes=1048576') && str_contains($seoAnalyze, 'CURLOPT_WRITEFUNCTION') && str_contains($seoAnalyze, 'strlen($raw)+$length>$maxTokenResponseBytes'));
$check('SEO analysis failures must return a generic tracking ID instead of exception details', str_contains($seoAnalyze, "error_log('[SEO AI analysis]['.\$errorId.'] '.\$e->getMessage())") && str_contains($seoAnalyze, 'شناسه پیگیری:') && !str_contains($seoAnalyze, "seo_ai_reply(502,['error'=>'تحلیل هوشمند ناموفق بود: '.mb_substr"));

$openAiProvider = $read('modules/dashboard/services/OpenAIProvider.php');
$check('OpenAI provider must restrict the base URL to the official HTTPS origin', str_contains($openAiProvider, "'api.openai.com'") && str_contains($openAiProvider, "!== 'https'") && str_contains($openAiProvider, "!== '/v1'") && str_contains($openAiProvider, "isset(\$parts['user'])") && str_contains($openAiProvider, "isset(\$parts['pass'])"));
$check('OpenAI provider requests must disable redirects, verify TLS and stream-cap responses', str_contains($openAiProvider, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($openAiProvider, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($openAiProvider, 'CURLOPT_SSL_VERIFYHOST => 2') && str_contains($openAiProvider, 'CURLOPT_PROTOCOLS => CURLPROTO_HTTPS') && str_contains($openAiProvider, '$maxResponseBytes = 5 * 1024 * 1024') && str_contains($openAiProvider, 'CURLOPT_WRITEFUNCTION') && str_contains($openAiProvider, 'CURLOPT_RETURNTRANSFER => false') && str_contains($openAiProvider, '10 * 1024 * 1024') && strpos($openAiProvider, '$ch = curl_init') > strpos($openAiProvider, 'OpenAI request payload exceeded the configured 10 MB limit.'));
$openAiConnectionTest = $read('modules/dashboard/test_connection_web.php');
$check('OpenAI connection test must disable redirects, verify TLS, and stream-cap the models response', str_contains($openAiConnectionTest, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($openAiConnectionTest, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($openAiConnectionTest, 'CURLOPT_SSL_VERIFYHOST => 2') && str_contains($openAiConnectionTest, 'CURLOPT_WRITEFUNCTION') && str_contains($openAiConnectionTest, '$maxResponseBytes'));
$check('OpenAI provider and connection test must validate public IPv4/IPv6 DNS and pin resolved IPs', str_contains($openAiProvider, 'DNS_A | DNS_AAAA') && str_contains($openAiProvider, 'FILTER_FLAG_NO_PRIV_RANGE') && str_contains($openAiProvider, 'CURLOPT_RESOLVE => $resolve') && str_contains($openAiConnectionTest, 'DNS_A | DNS_AAAA') && str_contains($openAiConnectionTest, 'FILTER_FLAG_NO_PRIV_RANGE') && str_contains($openAiConnectionTest, 'CURLOPT_RESOLVE => $resolve'));
$gscOAuth = $read('gsc-oauth.php');
$check('Google OAuth callback state must only be created after POST CSRF validation', strpos($gscOAuth, "REQUEST_METHOD") < strpos($gscOAuth, 'csrf_is_valid') && strpos($gscOAuth, 'csrf_is_valid') < strpos($gscOAuth, "gsc_oauth_state"));
$check('Google OAuth callback must reject malformed state and non-scalar or oversized authorization codes', str_contains($gscOAuth, 'is_string($stateInput)') && str_contains($gscOAuth, "preg_match('/^[a-f0-9]{64}$/D'") && str_contains($gscOAuth, 'is_string($codeInput)') && str_contains($gscOAuth, 'strlen($codeInput)>4096'));
$check('Google OAuth token responses must validate token field types and bound token lifetime', str_contains($gscOAuth, 'is_string') && str_contains($gscOAuth, 'access_token') && str_contains($gscOAuth, '16384') && str_contains($gscOAuth, '$expires=max(60,min($expires,86400))'));
$check('Google OAuth failures must not log or display raw provider response bodies', !str_contains($gscOAuth, 'substr($raw,0,1500)') && !str_contains($gscOAuth, '$googleError)gsc_done'));
$check('Google OAuth token exchange must disable redirects and verify HTTPS TLS', str_contains($gscOAuth, "oauth2.googleapis.com/token") && str_contains($gscOAuth, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($gscOAuth, 'CURLOPT_SSL_VERIFYPEER=>true') && str_contains($gscOAuth, 'CURLOPT_SSL_VERIFYHOST=>2') && str_contains($gscOAuth, 'CURLPROTO_HTTPS'));
$check('Google OAuth token and site-list responses must have streaming byte limits', str_contains($gscOAuth, '$maxTokenResponse') && str_contains($gscOAuth, '$maxSitesResponse') && substr_count($gscOAuth, 'CURLOPT_WRITEFUNCTION') >= 2);
$check('Google OAuth callback must validate and pin public IPv4/IPv6 DNS for token and site-list requests', str_contains($gscOAuth, 'gsc_oauth_public_resolve') && str_contains($gscOAuth, 'DNS_A|DNS_AAAA') && str_contains($gscOAuth, 'FILTER_FLAG_NO_PRIV_RANGE') && substr_count($gscOAuth, 'CURLOPT_RESOLVE=>') >= 2 && str_contains($gscOAuth, "['oauth2.googleapis.com','www.googleapis.com']"));

$gsc = $read('gsc-report.php');
$check('GSC report failures must log exception details but return only a generic tracking ID', str_contains($gsc, "error_log('[GSC reports]['.\$errorId.'] '.\$e->getMessage())") && str_contains($gsc, 'شناسه پیگیری:') && !str_contains($gsc, "خطای گوگل کنسول: '.mb_substr(\$e->getMessage()"));
$check('GSC sitemap/page requests must not follow redirects', (bool)preg_match('/CURLOPT_FOLLOWLOCATION\s*=>\s*false/', $gsc));
$check('GSC requests must pin validated DNS results', str_contains($gsc, 'CURLOPT_RESOLVE') && str_contains($gsc, 'gsc_safe_site_resolve'));
$check('SEO Check Google API and OAuth calls must validate and pin public IPv4/IPv6 DNS results', str_contains($seoAnalyze, 'seo_google_public_resolve') && substr_count($seoAnalyze, 'CURLOPT_RESOLVE') >= 2 && str_contains($seoAnalyze, 'DNS_A|DNS_AAAA') && str_contains($seoAnalyze, 'FILTER_FLAG_NO_PRIV_RANGE') && str_contains($seoAnalyze, "'www.googleapis.com','oauth2.googleapis.com'"));
$check('GSC DNS pinning must reject trailing-dot URL and configured hosts before normalization', str_contains($gsc, 'rtrim($rawHost') && str_contains($gsc, 'rtrim($rawExpectedHost') && str_contains($gsc, '$host=$rawHost;'));
$check('GSC sitemap response size must be bounded', str_contains($gsc, 'CURLOPT_MAXFILESIZE') && str_contains($gsc, 'gzdecode($xml, 10485760)'));

$check('GSC sitemap downloads must enforce a streaming 10 MB response cap', str_contains($gsc, '$maxSitemapBytes=10*1024*1024') && str_contains($gsc, 'strlen($xml)+$length>$maxSitemapBytes') && str_contains($gsc, 'CURLOPT_WRITEFUNCTION'));
$check('GSC page-title fetches must enforce independent streaming 1 MB response caps', str_contains($gsc, '$maxResponseBytes=1048576') && str_contains($gsc, '$buffers[$url]') && str_contains($gsc, 'strlen($buffers[$url])+$length>$maxResponseBytes') && str_contains($gsc, 'CURLOPT_WRITEFUNCTION'));


$check('GSC OAuth token refresh must enforce HTTPS, TLS, no redirects and a streaming 1 MB cap', str_contains($gsc, 'oauth2.googleapis.com/token') && str_contains($gsc, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($gsc, 'CURLOPT_SSL_VERIFYPEER=>true') && str_contains($gsc, 'CURLOPT_SSL_VERIFYHOST=>2') && str_contains($gsc, '$maxTokenResponseBytes=1048576') && str_contains($gsc, 'CURLOPT_WRITEFUNCTION'));
$check('GSC single API requests must enforce HTTPS, TLS and a streaming 5 MB cap', str_contains($gsc, 'function gsc_api(') && str_contains($gsc, '$maxResponseBytes=5*1024*1024') && str_contains($gsc, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS') && str_contains($gsc, 'CURLOPT_WRITEFUNCTION') && str_contains($gsc, 'CURLOPT_RETURNTRANSFER=>false'));
$check('GSC multi API requests must use independent bounded streaming response buffers', str_contains($gsc, 'function gsc_api_multi(') && str_contains($gsc, '$buffers[$index]=') && str_contains($gsc, 'strlen($buffers[$index])+$length>$maxResponseBytes') && str_contains($gsc, 'CURLOPT_WRITEFUNCTION'));
$check('GSC URL inspection batches must enforce HTTPS, TLS and a streaming 2 MB per-response cap', str_contains($gsc, 'function gsc_inspect_many(') && str_contains($gsc, '$maxResponseBytes=2*1024*1024') && str_contains($gsc, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS') && str_contains($gsc, 'CURLOPT_WRITEFUNCTION') && str_contains($gsc, 'strlen($buffers[$index])+$length>$maxResponseBytes'));


$ga4 = $read('ga4-report.php');
$check('GA4 page-title fetches must validate and pin same-origin public IPv4/IPv6 DNS', str_contains($ga4, 'ga_safe_page_resolve') && str_contains($ga4, 'ga_normalize_host') && str_contains($ga4, 'DNS_A|DNS_AAAA') && str_contains($ga4, '$record[\'ipv6\']') && str_contains($ga4, "'['.\$ip.']'"));
$check('GA4 page-title fetches must pin DNS and disable redirects', str_contains($ga4, 'CURLOPT_RESOLVE') && str_contains($ga4, 'CURLOPT_FOLLOWLOCATION=>false'));
$check('GA4 page-title DNS pinning must reject trailing-dot URL and configured hosts before normalization', str_contains($ga4, '$rawHost!==rtrim($rawHost,\'.\')') && str_contains($ga4, '$rawExpectedHost!==rtrim($rawExpectedHost,\'.\')') && str_contains($ga4, '$rawBaseHost!==rtrim($rawBaseHost,\'.\')'));
$check('GA4 page-title fetches must enforce streaming response cap, TLS and redirect controls', str_contains($ga4, 'CURLOPT_MAXFILESIZE=>$maxResponseBytes') && str_contains($ga4, 'CURLOPT_WRITEFUNCTION') && str_contains($ga4, '$buffers[$path]') && str_contains($ga4, 'CURLOPT_SSL_VERIFYPEER=>true') && str_contains($ga4, 'CURLOPT_SSL_VERIFYHOST=>2') && str_contains($ga4, 'CURLOPT_FOLLOWLOCATION=>false') && !str_contains($ga4, 'CURLOPT_RETURNTRANSFER=>true'));

$taxonomy = $read('modules/wordpress_publishing/services/TaxonomyAssigner.php');
$check('Taxonomy WordPress origin must be validated before requests', str_contains($taxonomy, 'validateWordPressOrigin'));
$check('WordPress origin validation must reject trailing-dot hostnames before DNS pinning', substr_count($publisher, 'نام دامنه وردپرس با نقطه پایانی مجاز نیست') >= 2 && substr_count($taxonomy, 'نام دامنه وردپرس با نقطه پایانی مجاز نیست') >= 2 && str_contains($publisher, '$rawBaseHost !== rtrim($rawBaseHost,') && str_contains($taxonomy, '$rawBaseHost !== rtrim($rawBaseHost,'));
$check('Taxonomy REST requests must pin validated DNS and disable redirects', str_contains($taxonomy, 'resolveWordPressOrigin') && str_contains($taxonomy, 'CURLOPT_RESOLVE') && str_contains($taxonomy, 'CURLOPT_FOLLOWLOCATION => false'));
$check('Taxonomy REST responses must be streaming-bounded and TLS-verified', str_contains($taxonomy, '$maxResponseBytes = 8 * 1024 * 1024') && str_contains($taxonomy, 'CURLOPT_RETURNTRANSFER => false') && str_contains($taxonomy, 'CURLOPT_WRITEFUNCTION') && str_contains($taxonomy, 'strlen($responseBody) + $length > $maxResponseBytes') && str_contains($taxonomy, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($taxonomy, 'CURLOPT_SSL_VERIFYHOST => 2'));

$messengers = $read('modules/wordpress_publishing/publish_messengers.php');
$check('Article publishing and taxonomy requests must require an explicit development opt-in for loopback WordPress URLs', substr_count($publisher, "getenv('KAVEH_ALLOW_LOCAL_WORDPRESS') !== '1'") >= 2 && substr_count($taxonomy, "getenv('KAVEH_ALLOW_LOCAL_WORDPRESS') !== '1'") >= 2);
$check('Localhost DNS must be pinned to loopback addresses for article publishing and taxonomy requests', str_contains($publisher, "'localhost:' . \$port . ':127.0.0.1'") && str_contains($publisher, "'localhost:' . \$port . ':[::1]'") && str_contains($taxonomy, "'localhost:' . \$port . ':127.0.0.1'") && str_contains($taxonomy, "'localhost:' . \$port . ':[::1]'"));
$linkedInstagramEndpoint = $read('modules/instagram_connect/publish_linked.php');
$check('Linked Instagram requests must gate local WordPress targets and pin localhost to loopback', str_contains($linkedInstagramEndpoint, "getenv('KAVEH_ALLOW_LOCAL_WORDPRESS') !== '1'") && str_contains($linkedInstagramEndpoint, "'localhost:' . \$port . ':127.0.0.1'") && str_contains($linkedInstagramEndpoint, "'localhost:' . \$port . ':[::1]'"));
$check('WordPress endpoints must reject localhost subdomains', !str_contains($publisher, "str_ends_with(\$host, '.localhost')") && !str_contains($taxonomy, "str_ends_with(\$host, '.localhost')") && str_contains($messengers, '.localhost'));
$check('Messenger bot tokens must be encoded as individual URL path segments', substr_count($messengers, 'rawurlencode($token)') >= 3);
$check('Messenger API responses must be streamed with bounded bytes, HTTPS defaults, TLS and no redirects', str_contains($messengers, 'function messenger_publish_curl') && str_contains($messengers, 'CURLOPT_RETURNTRANSFER => false') && str_contains($messengers, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($messengers, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($messengers, 'CURLOPT_SSL_VERIFYHOST => 2') && str_contains($messengers, 'CURLOPT_WRITEFUNCTION') && str_contains($messengers, '16 * 1024 * 1024'));
$check('Messenger image and upload URLs must be DNS-validated and pinned', str_contains($messengers, 'messenger_public_url_resolve') && str_contains($messengers, 'CURLOPT_RESOLVE'));
$check('Messenger DNS validation must reject IPv4-mapped IPv6 before public-range checks', str_contains($messengers, 'function messenger_public_ip_is_safe') && str_contains($messengers, 'inet_pton($ip)') && str_contains($messengers, 'strlen($packed) === 16') && str_contains($messengers, 'str_repeat') && str_contains($messengers, 'messenger_public_ip_is_safe($host)') && str_contains($messengers, 'messenger_public_ip_is_safe($ip)'));
$check('Messenger outbound image and upload URL resolver must reject trailing-dot hostnames before DNS lookup and pinning', str_contains($messengers, '$host !== rtrim($host, \'.\')') && strpos($messengers, '$host !== rtrim($host,') < strpos($messengers, 'dns_get_record($host, DNS_A | DNS_AAAA)'));
$check('Messenger image download must not follow redirects', (bool)preg_match('/CURLOPT_FOLLOWLOCATION\\s*=>\\s*false/', $messengers));
$check('Messenger publishing must reject non-scalar and oversized form fields before URL handling', str_contains($messengers, '!is_string($titleInput) || !is_string($articleUrlInput) || !is_string($imageUrlInput)') && str_contains($messengers, 'strlen($articleUrl) > 2048 || strlen($imageUrl) > 2048'));
$check('Messenger image downloads must enforce pixel dimensions and private temporary-file permissions', str_contains($messengers, '$imageWidth > 6000 || $imageHeight > 6000 || $imageWidth * $imageHeight > 25000000') && str_contains($messengers, '$writtenBytes !== strlen($download[\'raw\'])') && str_contains($messengers, '!@chmod($tmp, 0600)'));
$check('Messenger image download must be size-limited and MIME-checked', str_contains($messengers, 'CURLOPT_MAXFILESIZE') && str_contains($messengers, 'getimagesizefromstring'));
$check('Rubika upload URL must be HTTPS-only', str_contains($messengers, 'CURLOPT_PROTOCOLS => CURLPROTO_HTTPS'));


$instagramConnectIndex = $read('modules/instagram_connect/index.php');
$check('Instagram settings must use centralized tenant key protection instead of best-effort .htaccess writes', str_contains($instagramConnectIndex, 'tenant_settings_key($userId)') && !str_contains($instagramConnectIndex, 'file_put_contents($denyFile'));
$check('Instagram connection tests and Chirpie calls must use a strict HTTPS host allowlist', str_contains($instagramConnectIndex, 'function ig_connect_json_request') && str_contains($instagramConnectIndex, 'tapi.bale.ai') && str_contains($instagramConnectIndex, 'botapi.rubika.ir') && str_contains($instagramConnectIndex, 'api.telegram.org') && str_contains($instagramConnectIndex, 'kavehai.lexounwp.workers.dev') && str_contains($instagramConnectIndex, 'chirpie.ai') && str_contains($instagramConnectIndex, 'CURLPROTO_HTTPS'));
$check('Instagram connection tests and Chirpie calls must disable redirects, verify TLS and stream-cap responses', str_contains($instagramConnectIndex, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($instagramConnectIndex, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($instagramConnectIndex, 'CURLOPT_SSL_VERIFYHOST => 2') && str_contains($instagramConnectIndex, 'CURLOPT_WRITEFUNCTION') && str_contains($instagramConnectIndex, 'CURLOPT_MAXFILESIZE => $maxResponseBytes'));
$check('Messaging bot tokens must have bounded lengths and Telegram tokens must be path-encoded', str_contains($instagramConnectIndex, "strlen(\$baleToken) > 4096") && str_contains($instagramConnectIndex, "strlen(\$rubikaToken) > 4096") && str_contains($instagramConnectIndex, "strlen(\$personalTelegramToken) > 4096") && str_contains($instagramConnectIndex, "rawurlencode(\$personalTelegramToken)"));
$check('Chirpie account requests must use the shared bounded outbound helper', str_contains($instagramConnectIndex, "ig_connect_json_request('https://chirpie.ai/api/v1'") && str_contains($instagramConnectIndex, '2 * 1024 * 1024'));
$linkedInstagram = $read('modules/instagram_connect/publish_linked.php');
$check('Linked Instagram WordPress requests must match the configured tenant origin', str_contains($linkedInstagram, 'مقصد درخواست با اتصال وردپرس ذخیره‌شده مطابقت ندارد') && str_contains($linkedInstagram, 'tenant_setting_get'));
$check('Linked Instagram requests must pin public DNS, disable redirects, and stream-cap responses', str_contains($linkedInstagram, 'CURLOPT_RESOLVE') && str_contains($linkedInstagram, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($linkedInstagram, 'CURLOPT_WRITEFUNCTION') && str_contains($linkedInstagram, '$maxResponseBytes') && str_contains($linkedInstagram, 'CURLOPT_MAXFILESIZE => $maxResponseBytes'));
$check('Linked Instagram external service requests must use HTTPS', str_contains($linkedInstagram, 'اتصال Chirpie فقط از HTTPS/443 مجاز است'));
$check('Linked Instagram publishing must verify the article belongs to the authenticated tenant and configured site before external publication', str_contains($linkedInstagram, 'SELECT post_id FROM content_topic_queue WHERE user_id = :user_id AND site_key = :site_key AND post_id = :post_id') && strpos($linkedInstagram, '$ownership->fetchColumn()') < strpos($linkedInstagram, "'https://chirpie.ai/api/v1/posts'"));

$externalResearch = $read('modules/wordpress_publishing/services/ExternalLinkResearch.php');
$check('External link research must disable redirects and restrict outbound protocol to HTTPS', str_contains($externalResearch, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($externalResearch, 'CURLOPT_PROTOCOLS => CURLPROTO_HTTPS'));
$check('External link research must verify TLS and enforce a streaming response cap before buffering', str_contains($externalResearch, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($externalResearch, 'CURLOPT_SSL_VERIFYHOST => 2') && str_contains($externalResearch, 'CURLOPT_MAXFILESIZE => $maxResponseBytes') && str_contains($externalResearch, 'CURLOPT_RETURNTRANSFER => false') && str_contains($externalResearch, 'CURLOPT_WRITEFUNCTION') && str_contains($externalResearch, 'strlen($body) + $length > $maxResponseBytes') && str_contains($externalResearch, '$ok !== true'));
$check('External link research must allowlist provider hosts and pin public DNS', str_contains($externalResearch, "['html.duckduckgo.com', 'fa.wikipedia.org', 'en.wikipedia.org']") && str_contains($externalResearch, 'dns_get_record') && str_contains($externalResearch, 'CURLOPT_RESOLVE') && str_contains($externalResearch, 'FILTER_FLAG_NO_PRIV_RANGE'));
$check('External link research must reject trailing-dot hostnames before DNS pinning', str_contains($externalResearch, '$rawHost !== rtrim($rawHost,') && str_contains($externalResearch, 'if ($rawHost !== rtrim($rawHost, \'.\')) return \'\';'));
$check('Linked Instagram WordPress requests must reject trailing-dot configured and target hostnames', str_contains($linkedInstagramEndpoint, '$rawHost !== rtrim($rawHost,') && str_contains($linkedInstagramEndpoint, '$configuredRawHost !== rtrim($configuredRawHost,'));
$instagramImageEndpoint = $read('modules/instagram_connect/generate_image.php');
$check('Instagram image source and connected WordPress hosts must reject trailing dots before DNS pinning', str_contains($instagramImageEndpoint, '$host !== rtrim($host,') && str_contains($instagramImageEndpoint, '$siteHost !== rtrim($siteHost,'));

$trends = $read('google-trends.php');
$check('Google Trends requests must not follow redirects', (bool)preg_match('/CURLOPT_FOLLOWLOCATION\\s*=>\\s*false/', $trends));
$check('Google Trends responses must be stream-capped before buffering', str_contains($trends, 'CURLOPT_MAXFILESIZE=>$maxResponseBytes') && str_contains($trends, 'CURLOPT_RETURNTRANSFER=>false') && str_contains($trends, 'CURLOPT_WRITEFUNCTION') && str_contains($trends, 'strlen($body)+$length>$maxResponseBytes') && str_contains($trends, '$ok!==true'));
$check('Google Trends requests must validate the fixed HTTPS host and pin public IPv4/IPv6 DNS', str_contains($trends, 'trends.google.com') && str_contains($trends, 'dns_get_record') && str_contains($trends, 'CURLOPT_RESOLVE') && str_contains($trends, 'FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE'));
$check('Google Trends requests must be HTTPS-only with TLS verification', str_contains($trends, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS') && str_contains($trends, 'CURLOPT_SSL_VERIFYPEER=>true') && str_contains($trends, 'CURLOPT_SSL_VERIFYHOST=>2'));
$check('Google Trends cookie file permissions must be restricted', str_contains($trends, 'chmod($cookieFile,0600)'));

$instagramImageCurlEndpoint = $read('modules/instagram_connect/generate_image.php');
$legacyImageCurlEndpoint = $read('modules/wordpress_credentials/generate_image.php');
$check('Instagram image requests must enforce a streaming response size limit', str_contains($instagramImageCurlEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($instagramImageCurlEndpoint, '$maxResponseBytes') && str_contains($instagramImageCurlEndpoint, 'CURLPROTO_HTTPS'));
$check('Legacy image generation requests must enforce a streaming response size limit', str_contains($legacyImageCurlEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($legacyImageCurlEndpoint, '$maxResponseBytes') && str_contains($legacyImageCurlEndpoint, 'CURLPROTO_HTTPS'));

$instagramCaptionEndpoint = $read('modules/instagram_connect/generate_caption.php');
$legacyCaptionEndpoint = $read('modules/wordpress_credentials/generate_caption.php');
$instagramImageEndpoint = $read('modules/instagram_connect/generate_image.php');
$linkedInstagramEndpoint = $read('modules/instagram_connect/publish_linked.php');
$check('Linked Instagram publishing must enforce a streaming response byte limit', str_contains($linkedInstagramEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($linkedInstagramEndpoint, '$maxResponseBytes') && str_contains($linkedInstagramEndpoint, 'CURLPROTO_HTTP | CURLPROTO_HTTPS'));

$check('Instagram caption endpoint must use the canonical tenant site key', str_contains($instagramCaptionEndpoint, 'tenant_site_key(') && !str_contains($instagramCaptionEndpoint, 'hash('));
$check('Legacy caption endpoint must use the canonical tenant site key', str_contains($legacyCaptionEndpoint, 'tenant_site_key(') && !str_contains($legacyCaptionEndpoint, 'hash('));
$check('Instagram image endpoint must use tenant-encrypted Chirpie credentials', str_contains($instagramImageEndpoint, 'tenant_setting_get') && str_contains($instagramImageEndpoint, 'chirpie_api_key') && !str_contains($instagramImageEndpoint, 'ig_image_chirpie_key'));
$check('Instagram publishing history must use the canonical tenant site key', str_contains($linkedInstagramEndpoint, 'tenant_site_key(') && !str_contains($linkedInstagramEndpoint, 'hash('));

$legacyImageEndpoint = $read('modules/wordpress_credentials/generate_image.php');
$check('Legacy WordPress image endpoint must use the canonical tenant site identity', str_contains($legacyImageEndpoint, 'tenant_site_key(') && !str_contains($legacyImageEndpoint, 'hash('));
$check('Legacy WordPress image endpoint must read the tenant-encrypted Chirpie credential', str_contains($legacyImageEndpoint, 'tenant_setting_get') && str_contains($legacyImageEndpoint, 'chirpie_api_key') && !str_contains($legacyImageEndpoint, 'ig_image_chirpie_key'));
$check('Legacy WordPress image endpoint must validate generated image dimensions and bound binary size before GD decoding', str_contains($legacyImageEndpoint, 'strlen($binary) > 25 * 1024 * 1024') && str_contains($legacyImageEndpoint, 'getimagesizefromstring($binary)') && str_contains($legacyImageEndpoint, '$imageInfo[0] > 6000') && str_contains($legacyImageEndpoint, '$imageInfo[1] > 6000') && str_contains($legacyImageEndpoint, '25000000'));
$check('Legacy WordPress image endpoint must validate the final JPEG size without reading the whole file into memory', str_contains($legacyImageEndpoint, 'filesize($temp)') && str_contains($legacyImageEndpoint, '4 * 1024 * 1024') && !str_contains($legacyImageEndpoint, 'file_get_contents($temp)'));

$check('Legacy WordPress image endpoint must restrict outbound requests to official OpenAI and Chirpie hosts', str_contains($legacyImageEndpoint, "['api.openai.com', 'chirpie.ai']") && str_contains($legacyImageEndpoint, 'parse_url($url)') && str_contains($legacyImageEndpoint, 'isset($parts'));
$check('Legacy WordPress image endpoint outbound requests must be HTTPS-only', str_contains($legacyImageEndpoint, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS'));

$instagramImage = $read('modules/instagram_connect/generate_image.php');
$check('Instagram image source must not follow redirects', (bool)preg_match('/CURLOPT_FOLLOWLOCATION\s*=>\s*false/', $instagramImage));
$check('Instagram image source DNS pinning must support public IPv4 and IPv6 without forcing IPv4', str_contains($instagramImage, 'DNS_A | DNS_AAAA') && str_contains($instagramImage, 'ipv6') && str_contains($instagramImage, 'CURLOPT_RESOLVE') && !str_contains($instagramImage, 'CURLOPT_IPRESOLVE'));
$check('Instagram image source must use DNS validation and pinning', str_contains($instagramImage, 'CURLOPT_RESOLVE') && str_contains($instagramImage, 'dns_get_record'));
$check('Instagram image source must restrict to public addresses', str_contains($instagramImage, 'FILTER_FLAG_NO_PRIV_RANGE') && str_contains($instagramImage, 'FILTER_FLAG_NO_RES_RANGE'));

foreach ([
    'modules/instagram_connect/generate_caption.php',
    'modules/wordpress_credentials/generate_caption.php',
    'modules/wordpress_credentials/generate_image.php',
] as $endpoint) {
    $source = $read($endpoint);
    $check($endpoint . ' must authenticate the current user', str_contains($source, 'auth_current_user'));
    $check($endpoint . ' must reject admin role', str_contains($source, 'admin'));
}


$documentReader = $read('modules/knowledge_base/services/KnowledgeDocumentReader.php');

$check('Office document extraction must verify package parts against the declared extension', str_contains($documentReader, "'[Content_Types].xml'") && str_contains($documentReader, "'word/document.xml'") && str_contains($documentReader, "'xl/workbook.xml'") && str_contains($documentReader, "'ppt/presentation.xml'") && str_contains($documentReader, '$missingParts = array_values'));
$check('Office document XML must be streamed with actual decompressed byte caps', str_contains($documentReader, '$zip->getStream($name)') && str_contains($documentReader, 'stream_get_contents($xmlStream, 2 * 1024 * 1024 + 1)') && str_contains($documentReader, 'strlen($xml) > 2 * 1024 * 1024') && !str_contains($documentReader, '$zip->getFromIndex($i)'));

$check('Text and PDF source reads must use bounded regular-file handles with inode revalidation', str_contains($documentReader, 'function readSourceFile(string $path, int $maxBytes)') && str_contains($documentReader, 'lstat($path)') && str_contains($documentReader, 'fstat($handle)') && str_contains($documentReader, 'stream_get_contents($handle, $maxBytes + 1)') && str_contains($documentReader, 'self::readSourceFile($path, 10 * 1024 * 1024)') && !str_contains($documentReader, '$binary = file_get_contents($path)'));
$check('Text document extraction must reject embedded NUL bytes', str_contains($documentReader, 'strpos($text, "\\0") !== false'));
$check('Knowledge document extraction must reject oversized source files', str_contains($documentReader, 'filesize($path)') && str_contains($documentReader, '10 * 1024 * 1024'));
$check('Office document extraction must bound archive entries and expanded XML size', str_contains($documentReader, '$zip->numFiles > 250') && str_contains($documentReader, '2 * 1024 * 1024') && str_contains($documentReader, '8 * 1024 * 1024'));
$check('Office document extraction must reject duplicate or empty ZIP entry names', str_contains($documentReader, '$seenZipEntries = []') && str_contains($documentReader, '$name === \'\' || isset($seenZipEntries[$name])') && str_contains($documentReader, 'نام اجزای فایل Office خالی یا تکراری است.'));

$check('PDF stream decompression must have an explicit output limit', str_contains($documentReader, 'gzuncompress($stream, 2 * 1024 * 1024)') && str_contains($documentReader, '$streamBytes > 2 * 1024 * 1024') && str_contains($documentReader, '$totalPdfStreamBytes > 8 * 1024 * 1024'));


$check('Linked Instagram Chirpie requests must validate and pin public DNS addresses', str_contains($linkedInstagram, 'دامنه Chirpie به IP خصوصی یا رزروشده متصل است') && str_contains($linkedInstagram, 'IP عمومی دامنه Chirpie قابل تأیید نیست') && str_contains($linkedInstagram, '$resolve[] = $host'));


$ga4ReportEndpoint = $read('ga4-report.php');
$check('GA4 OAuth token refresh must enforce HTTPS, TLS, redirect and streaming response cap', str_contains($ga4ReportEndpoint, 'oauth2.googleapis.com/token') && str_contains($ga4ReportEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($ga4ReportEndpoint, '$maxResponseBytes=1048576') && str_contains($ga4ReportEndpoint, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($ga4ReportEndpoint, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS'));
$check('GA4 Google API requests must enforce HTTPS, TLS, redirect and bounded streaming responses', str_contains($ga4ReportEndpoint, 'function ga_api(') && str_contains($ga4ReportEndpoint, 'function ga_api_multi(') && str_contains($ga4ReportEndpoint, '$maxResponseBytes=5*1024*1024') && str_contains($ga4ReportEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($ga4ReportEndpoint, 'CURLOPT_SSL_VERIFYHOST=>2') && str_contains($ga4ReportEndpoint, 'CURLOPT_FOLLOWLOCATION=>false'));
$check('GA4 concurrent API calls must maintain isolated response buffers', str_contains($ga4ReportEndpoint, '$buffers[$index]') && str_contains($ga4ReportEndpoint, 'use(&$buffers,$index,$maxResponseBytes)'));


$knowledgeDocumentsEndpoint = $read('modules/knowledge_base/documents.php');

$check('Knowledge document directories must match the canonical current-user upload path and reject symlinks', str_contains($knowledgeDocumentsEndpoint, 'foreach ([$uploadsRoot, $userRoot, $knowledgeRoot, $directory] as $candidateDirectory)') && str_contains($knowledgeDocumentsEndpoint, '$realUserRoot !== $realUploadsRoot . DIRECTORY_SEPARATOR . $userKey') && str_contains($knowledgeDocumentsEndpoint, '$realDirectory !== $realKnowledgeRoot . DIRECTORY_SEPARATOR . $siteKey'));
$check('Knowledge document manifests must reject symlinks and non-regular files before reading', str_contains($knowledgeDocumentsEndpoint, 'if (is_link($path)) throw new RuntimeException') && str_contains($knowledgeDocumentsEndpoint, 'if (!file_exists($path)) return [];') && str_contains($knowledgeDocumentsEndpoint, 'if (!is_file($path)) throw new RuntimeException') && str_contains($knowledgeDocumentsEndpoint, 'lstat($path)') && str_contains($knowledgeDocumentsEndpoint, 'fstat($handle)'));
$check('Knowledge document lock inode must be revalidated after flock', strpos($knowledgeDocumentsEndpoint, '$pathStat = @lstat($path);', strpos($knowledgeDocumentsEndpoint, 'if (!flock($handle, $operation))')) > strpos($knowledgeDocumentsEndpoint, 'if (!flock($handle, $operation))') && str_contains($knowledgeDocumentsEndpoint, 'فایل قفل اسناد پس از قفل‌گذاری تغییر کرده است'));
$check('Knowledge document storage must deny direct web access before manifest operations', str_contains($knowledgeDocumentsEndpoint, "'.htaccess'") && str_contains($knowledgeDocumentsEndpoint, 'Require all denied') && str_contains($knowledgeDocumentsEndpoint, 'is_link($accessFile)') && str_contains($knowledgeDocumentsEndpoint, 'دسترسی مستقیم به پوشه اسناد مسدود نشده است') && strpos($knowledgeDocumentsEndpoint, 'دسترسی مستقیم به پوشه اسناد مسدود نشده است') < strpos($knowledgeDocumentsEndpoint, "=== 'GET'"));


$knowledgeImagesEndpoint = $read('modules/knowledge_base/images.php');

$check('Knowledge image tenant directories must reject symlinks and match the canonical user/site path', str_contains($knowledgeImagesEndpoint, 'foreach ([$uploadsRoot, $userRoot] as $candidateDirectory)') && str_contains($knowledgeImagesEndpoint, '$realUserRoot !== $realUploadsRoot . DIRECTORY_SEPARATOR . $userKey') && str_contains($knowledgeImagesEndpoint, '$realSiteRoot !== $realSitesRoot . DIRECTORY_SEPARATOR . $siteKey') && str_contains($knowledgeImagesEndpoint, '$realDirectory !== $realSiteRoot . DIRECTORY_SEPARATOR .'));
$check('Knowledge image migration locks must use the validated lock helper', str_contains($knowledgeImagesEndpoint, 'knowledge_image_open_lock($migrationLockPath, LOCK_EX)') && !str_contains($knowledgeImagesEndpoint, '$migrationLock = @fopen($migrationLockPath'));
$check('Knowledge image manifest reads and writes must reject symlinks and validate inode identity', str_contains($knowledgeImagesEndpoint, 'if (is_link($path)) throw new RuntimeException') && str_contains($knowledgeImagesEndpoint, 'if (!file_exists($path)) return [];') && str_contains($knowledgeImagesEndpoint, 'lstat($path)') && str_contains($knowledgeImagesEndpoint, 'fstat($handle)') && str_contains($knowledgeImagesEndpoint, 'فهرست تصاویر پس از قفل‌گذاری تغییر کرده است'));
$check('Knowledge image storage must fail closed if direct web access protection is missing', str_contains($knowledgeImagesEndpoint, '$imageAccessFile') && str_contains($knowledgeImagesEndpoint, 'Require all denied') && str_contains($knowledgeImagesEndpoint, 'is_link($imageAccessFile)') && str_contains($knowledgeImagesEndpoint, 'دسترسی مستقیم به پوشه تصاویر مسدود نشده است'));


$check('Knowledge image access protection must execute before GET image data is returned', strpos($knowledgeImagesEndpoint, '$imageAccessFile') !== false && strpos($knowledgeImagesEndpoint, '$imageAccessFile') < strpos($knowledgeImagesEndpoint, "if (\$method === 'GET')"));
$check('Knowledge image and document Apache rules must contain real newline escapes', str_contains($knowledgeImagesEndpoint, 'Options -Indexes\\nRequire all denied') && str_contains($knowledgeDocumentsEndpoint, 'Options -Indexes\\nRequire all denied') && !str_contains($knowledgeImagesEndpoint, 'Options -Indexes\\\\nRequire all denied') && !str_contains($knowledgeDocumentsEndpoint, 'Options -Indexes\\\\nRequire all denied'));


$check('Knowledge document endpoint must not expose internal exception details in HTTP 500 responses', str_contains($knowledgeDocumentsEndpoint, "error_log('[Knowledge base][' . \$errorId . ']") && str_contains($knowledgeDocumentsEndpoint, 'شناسه پیگیری:') && !str_contains($knowledgeDocumentsEndpoint, "knowledge_json(500, ['success' => false, 'message' => 'خطای پایگاه دانش: ' . \$e->getMessage()])"));

$check('Knowledge document manifest locks must reject symlinks and match the opened inode', str_contains($knowledgeDocumentsEndpoint, 'function knowledge_document_open_lock') && str_contains($knowledgeDocumentsEndpoint, 'lstat($path)') && str_contains($knowledgeDocumentsEndpoint, 'fstat($handle)') && str_contains($knowledgeDocumentsEndpoint, "['ino']") && str_contains($knowledgeDocumentsEndpoint, "['dev']"));
$check('Knowledge image manifest locks must reject symlinks and match the opened inode', str_contains($knowledgeImagesEndpoint, 'function knowledge_image_open_lock') && str_contains($knowledgeImagesEndpoint, 'lstat($path)') && str_contains($knowledgeImagesEndpoint, 'fstat($handle)') && str_contains($knowledgeImagesEndpoint, "['ino']") && str_contains($knowledgeImagesEndpoint, "['dev']"));
$check('Knowledge image uploads must revalidate normalized WebP files under the tenant root before processing', strpos($knowledgeImagesEndpoint, '$safeDestination = knowledge_image_safe_file($directory, $id . \'.webp\', $userRoot);') < strpos($knowledgeImagesEndpoint, 'hash_file(\'sha256\', $dest)') && str_contains($knowledgeImagesEndpoint, 'if ($safeDestination === null)'));
$check('Knowledge image uploads must bound stored count, total bytes and per-request input bytes', str_contains($knowledgeImagesEndpoint, '$maxStoredImages = 100') && str_contains($knowledgeImagesEndpoint, '$maxStoredImageBytes = 40 * 1024 * 1024') && str_contains($knowledgeImagesEndpoint, '$maxBatchInputBytes = 100 * 1024 * 1024') && str_contains($knowledgeImagesEndpoint, '$existingStoredImageBytes + $newStoredImageBytes + $storedImageSize > $maxStoredImageBytes'));
$check('Knowledge image uploads must verify MIME independently and match image metadata before GD decoding', str_contains($knowledgeImagesEndpoint, 'new finfo(FILEINFO_MIME_TYPE)') && str_contains($knowledgeImagesEndpoint, '->file($tmp)') && str_contains($knowledgeImagesEndpoint, '$detectedMime') && str_contains($knowledgeImagesEndpoint, "['mime'] ?? ''") && str_contains($knowledgeImagesEndpoint, '$detectedMime;'));
$check('Knowledge image uploads must cap decoded pixel count and dimensions before GD allocation', str_contains($knowledgeImagesEndpoint, '(int)$info[0] > 8000') && str_contains($knowledgeImagesEndpoint, '(int)$info[1] > 8000') && str_contains($knowledgeImagesEndpoint, '((int)$info[0] * (int)$info[1]) > 16000000') && strpos($knowledgeImagesEndpoint, 'getimagesize($tmp)') < strpos($knowledgeImagesEndpoint, 'imagecreatefromjpeg($tmp)'));


$check('Knowledge image GET responses must bound image count and aggregate raw bytes', str_contains($knowledgeImagesEndpoint, '$maxImageCount = 100') && str_contains($knowledgeImagesEndpoint, '$maxImageBytes = 20 * 1024 * 1024') && str_contains($knowledgeImagesEndpoint, '$totalImageBytes + $size > $maxImageBytes') && str_contains($knowledgeImagesEndpoint, 'strlen($bytes) !== $size'));
$check('Knowledge image endpoint must not expose internal exception details in HTTP 500 responses', str_contains($knowledgeImagesEndpoint, "error_log('[WordPress user image knowledge][' . \$errorId . ']") && str_contains($knowledgeImagesEndpoint, 'شناسه پیگیری:') && !str_contains($knowledgeImagesEndpoint, "knowledge_image_json(500,['success'=>false,'message'=>'خطای پایگاه دانش تصویری: '.\$e->getMessage()])"));


$knowledgeProcessingStore = $read('app/KnowledgeProcessingStore.php');
$check('Knowledge document deletion must remove cached extracted text for the exact tenant and source hash', str_contains($knowledgeProcessingStore, 'public static function deleteSource(PDO $pdo, int $userId, string $siteKey, string $processKey, string $sourceHash)') && str_contains($knowledgeProcessingStore, 'DELETE FROM knowledge_processing_history WHERE user_id=:uid AND site_key=:site AND process_key=:process AND source_hash=:hash') && str_contains($knowledgeDocumentsEndpoint, "KnowledgeProcessingStore::fingerprint(['sha256' => \$sourceHash, 'type' => \$sourceType])") && str_contains($knowledgeDocumentsEndpoint, "KnowledgeProcessingStore::deleteSource(\$pdo, \$userId, \$siteKey, 'document_text', \$processingHash)") && strpos($knowledgeDocumentsEndpoint, 'KnowledgeProcessingStore::deleteSource($pdo, $userId, $siteKey') < strpos($knowledgeDocumentsEndpoint, 'knowledge_save_manifest($manifestPath, $manifest)'));

$knowledgeReader = $read('modules/knowledge_base/services/KnowledgeDocumentReader.php');
$check('Knowledge PDF extraction must verify the PDF file signature after a bounded source read', str_contains($knowledgeReader, "substr(\$binary, 0, 5) !== '%PDF-'") && str_contains($knowledgeReader, 'self::readSourceFile($path, 10 * 1024 * 1024)'));


$check('Knowledge image GET responses must cap aggregate binary bytes and stream regular files safely', str_contains($knowledgeImagesEndpoint, '$maxImageBytes = 20 * 1024 * 1024') && str_contains($knowledgeImagesEndpoint, 'stream_get_contents($handle, $remainingBytes + 1)') && str_contains($knowledgeImagesEndpoint, 'fstat($handle)') && str_contains($knowledgeImagesEndpoint, 'lstat($safeFile)') && !str_contains($knowledgeImagesEndpoint, 'file_get_contents($safeFile)'));
$check('Knowledge image file reads and deletes must remain inside the current user root', str_contains($knowledgeImagesEndpoint, 'function knowledge_image_safe_file(string $directory, string $storedName, ?string $expectedRoot = null)') && str_contains($knowledgeImagesEndpoint, 'is_link($directory)') && str_contains($knowledgeImagesEndpoint, 'strpos($root, $rootLimit . DIRECTORY_SEPARATOR)') && str_contains($knowledgeImagesEndpoint, 'knowledge_image_safe_file($directory, $stored, $userRoot)'));
$check('Knowledge image legacy migration must accept only bounded normalized WebP IDs and never overwrite existing files', str_contains($knowledgeImagesEndpoint, 'function knowledge_image_copy_legacy_file(string $source, string $destination): bool') && str_contains($knowledgeImagesEndpoint, 'if (!preg_match(') && str_contains($knowledgeImagesEndpoint, '$legacyName)) continue;') && str_contains($knowledgeImagesEndpoint, "'xb'") && str_contains($knowledgeImagesEndpoint, '$destination') && str_contains($knowledgeImagesEndpoint, '800 * 1024') && str_contains($knowledgeImagesEndpoint, '4000000') && !str_contains($knowledgeImagesEndpoint, 'copy($legacySafeFile'));
$check('Knowledge image owner and access-control metadata reads must be bounded and inode-verified', str_contains($knowledgeImagesEndpoint, 'function knowledge_image_read_bounded_file(string $path, int $maxBytes): ?string') && str_contains($knowledgeImagesEndpoint, 'knowledge_image_read_bounded_file($ownerFile, 64)') && str_contains($knowledgeImagesEndpoint, 'knowledge_image_read_bounded_file($imageAccessFile, 4096)') && str_contains($knowledgeImagesEndpoint, 'chmod($ownerFile, 0600)'));

$check('Knowledge document file reads and deletes must remain inside the current user root', str_contains($knowledgeDocumentsEndpoint, 'function knowledge_safe_document_file(string $directory, string $storedName, ?string $expectedRoot = null)') && str_contains($knowledgeDocumentsEndpoint, 'is_link($directory)') && str_contains($knowledgeDocumentsEndpoint, 'strpos($root, $rootLimit . DIRECTORY_SEPARATOR)') && str_contains($knowledgeDocumentsEndpoint, 'knowledge_safe_document_file($directory, $storedName, $userRoot)'));
$check('Knowledge document uploads must revalidate the stored file under the tenant root before parsing', strpos($knowledgeDocumentsEndpoint, '$safeTarget = knowledge_safe_document_file($directory, $storedName, $userRoot);') < strpos($knowledgeDocumentsEndpoint, 'KnowledgeDocumentReader::extract($target, $ext)') && str_contains($knowledgeDocumentsEndpoint, 'if ($safeTarget === null)'));
$check('Knowledge document uploads must bound collection count, aggregate storage and batch bytes', str_contains($knowledgeDocumentsEndpoint, '$maxStoredDocuments = 100') && str_contains($knowledgeDocumentsEndpoint, '$maxStoredDocumentBytes = 100 * 1024 * 1024') && str_contains($knowledgeDocumentsEndpoint, '$maxBatchDocumentBytes = 50 * 1024 * 1024') && str_contains($knowledgeDocumentsEndpoint, '$existingDocumentBytes + $newDocumentBytes + $size > $maxStoredDocumentBytes'));

$check('Knowledge document processing history must persist generic failure text instead of parser internals', str_contains($knowledgeDocumentsEndpoint, "KnowledgeProcessingStore::fail(\$pdo, \$processingRunId, \$processingSourceVersion, 'استخراج متن سند ناموفق بود.')") && !str_contains($knowledgeDocumentsEndpoint, 'KnowledgeProcessingStore::fail($pdo, $processingRunId, $processingSourceVersion, $e->getMessage())'));
$check('Knowledge document per-file failures must not expose raw exception messages', str_contains($knowledgeDocumentsEndpoint, "'message' => 'پردازش فایل ناموفق بود. شناسه پیگیری: ' . \$fileErrorId") && !str_contains($knowledgeDocumentsEndpoint, "'message' => \$e->getMessage()"));


$jobQueue = $read('modules/jobs/services/JobQueue.php');
$jobListMethod = substr($jobQueue, (int)strpos($jobQueue, 'public function listJobs('));
$check('Job queue listing must distinguish global NULL ownership from a specific tenant ID', str_contains($jobListMethod, '$userId === null') && str_contains($jobListMethod, 'user_id IS NULL') && str_contains($jobListMethod, 'user_id = :user_id'));
$jobWorkerCli = $read('modules/jobs/worker.php');
$check('Test-only CLI worker must not claim generation queue jobs', str_contains($jobWorkerCli, "\$allowedQueues = array('worker_test');") && str_contains($jobWorkerCli, "registerHandler('test.echo'"));
$jobWorkerService = $read('modules/jobs/services/JobWorker.php');
$check('Worker stale-job recovery must be scoped to the queue it is processing', str_contains($jobQueue, 'public function recoverStale($timeoutMinutes = 15, ?string $queueName = null)') && str_contains($jobQueue, 'AND queue_name = :queue_name') && str_contains($jobWorkerService, 'recoverStale(15, $queueName)'));
$check('Job queue metadata and payloads must be bounded before database insertion', str_contains($jobQueue, 'strlen($queueName) > 32') && str_contains($jobQueue, 'strlen($jobType) > 100') && str_contains($jobQueue, 'strlen($idempotencyKey) > 190') && str_contains($jobQueue, '$priority < -32768') && str_contains($jobQueue, 'strlen($payloadJson) > 1024 * 1024'));
$check('Job results and stored errors must be capped by bytes without splitting UTF-8 characters', str_contains($jobQueue, 'strlen($resultJson) > 1024 * 1024') && str_contains($jobQueue, 'mb_strcut($error, 0, 60000, \'UTF-8\')'));


$check('CLI job worker must acquire the database mutex before processing and release it in finally', strpos($jobWorkerCli, 'acquireWorkerLock()') !== false && strpos($jobWorkerCli, 'acquireWorkerLock()') < strpos($jobWorkerCli, 'processOne($queueName)') && str_contains($jobWorkerCli, 'finally') && str_contains($jobWorkerCli, 'releaseWorkerLock()'));


$jsonStorage = $read('app/JsonStorage.php');
$check('Central JSON storage root and user directories must have restrictive permissions', str_contains($jsonStorage, 'chmod(self::root(), 0700)') && str_contains($jsonStorage, 'chmod($directory, 0700)'));
$check('JSON storage protection must reject .htaccess and index symlinks', str_contains($jsonStorage, 'if (is_link($deny))') && str_contains($jsonStorage, 'if (is_link($index))'));


$check('JSON legacy migration must reject symlinks in caller path components before realpath canonicalization', str_contains($jsonStorage, '$originalCursor = rtrim(APP_ROOT, \'/\\\\\')') && str_contains($jsonStorage, 'foreach (explode(\'/\', $originalRelative) as $originalPart)') && strpos($jsonStorage, 'is_link($originalCursor)') < strpos($jsonStorage, 'realpath($legacyPath)'));
$check('JSON legacy migration must cap source bytes and verify opened file identity before reading', str_contains($jsonStorage, '$maxLegacyBytes = 20 * 1024 * 1024') && str_contains($jsonStorage, "fopen(\$legacyPath, 'rb')") && str_contains($jsonStorage, 'lstat($legacyPath)') && str_contains($jsonStorage, 'fstat($sourceHandle)') && str_contains($jsonStorage, 'stream_get_contents($sourceHandle, $maxLegacyBytes + 1)'));
$check('JSON legacy migration must create temporary files exclusively and never overwrite an existing target', str_contains($jsonStorage, "fopen(\$temporary, 'x+b')") && str_contains($jsonStorage, 'link($temporary, $target)') && str_contains($jsonStorage, "bin2hex(random_bytes(16))") && !str_contains($jsonStorage, '@rename($temporary, $target)'));
$check('JSON legacy migration must retain source files because pathname unlink cannot guarantee inode identity', str_contains($jsonStorage, 'Identical legacy duplicate retained for manual cleanup') && str_contains($jsonStorage, 'Legacy source retained after concurrent migration') && str_contains($jsonStorage, 'Migrated legacy source retained') && !str_contains($jsonStorage, '@unlink($legacyPath)'));
$check('JSON migration locks must reject symlinks and verify the opened file inode', str_contains($jsonStorage, 'is_link($migrationLockPath)') && str_contains($jsonStorage, "lstat(\$migrationLockPath)") && str_contains($jsonStorage, "fstat(\$migrationLock)") && str_contains($jsonStorage, "['ino']") && str_contains($jsonStorage, "['dev']"));
$check('JSON legacy migration locks must be revalidated after exclusive flock', strpos($jsonStorage, 'if (!flock($migrationLock, LOCK_EX))') < strpos($jsonStorage, '$lockPathStat = @lstat($migrationLockPath);', strpos($jsonStorage, 'if (!flock($migrationLock, LOCK_EX))')) && str_contains($jsonStorage, 'فایل قفل انتقال JSON پس از قفل‌گذاری تغییر کرده است'));
$check('JSON storage protection must create deny rules exclusively and verify their contents', str_contains($jsonStorage, "fopen(\$deny, 'x')") && str_contains($jsonStorage, 'Require all denied') && str_contains($jsonStorage, 'Deny from all') && str_contains($jsonStorage, '$denyRules'));
$check('JSON storage deny rules must be read through a bounded inode-verified regular-file handle', str_contains($jsonStorage, 'function readSmallRegularFile(string $path, int $maxBytes): ?string') && str_contains($jsonStorage, 'self::readSmallRegularFile($deny, 4096)') && str_contains($jsonStorage, 'stream_get_contents($handle, $maxBytes + 1)') && str_contains($jsonStorage, 'lstat($path)') && str_contains($jsonStorage, 'fstat($handle)'));
$check('JSON storage must fail closed if private directory, lock, temporary, marker, or target permissions cannot be enforced', str_contains($jsonStorage, 'chmod(self::root(), 0700)') && str_contains($jsonStorage, 'chmod($directory, 0700)') && str_contains($jsonStorage, 'chmod($migrationLockPath, 0600)') && str_contains($jsonStorage, 'chmod($temporary, 0600)') && str_contains($jsonStorage, 'chmod($target, 0600)') && str_contains($jsonStorage, 'chmod($deny, 0600)') && str_contains($jsonStorage, 'chmod($index, 0600)'));




$articleHistory = $read('modules/jobs/index.php');
$check('Article history links must only use credential-free HTTP or HTTPS site origins', str_contains($articleHistory, "['http', 'https']") && str_contains($articleHistory, "isset(\$siteUrlParts['user'])") && str_contains($articleHistory, "isset(\$siteUrlParts['pass'])") && str_contains($articleHistory, '$siteUrl = \'\';'));


$seoSaveRendered = $read('modules/seo-check/save-rendered.php');
$check('SEO rendered report save must enforce a 2 MB request body limit before JSON decoding', str_contains($seoSaveRendered, "file_get_contents('php://input',false,null,0,2097153)") && str_contains($seoSaveRendered, 'strlen($rawInput)>2097152') && strpos($seoSaveRendered, 'strlen($rawInput)>2097152') < strpos($seoSaveRendered, 'json_decode($rawInput,true)'));


$knowledgeDocumentsManifest = $read('modules/knowledge_base/documents.php');
$knowledgeImagesManifest = $read('modules/knowledge_base/images.php');
$check('Knowledge document manifest reads and writes must be capped at 5 MB', str_contains($knowledgeDocumentsManifest, 'stream_get_contents($handle, 5 * 1024 * 1024 + 1)') && str_contains($knowledgeDocumentsManifest, 'strlen($raw) > 5 * 1024 * 1024') && str_contains($knowledgeDocumentsManifest, 'strlen($json) > 5 * 1024 * 1024'));
$check('Knowledge image manifest reads, rollback snapshots, and writes must be capped at 5 MB', substr_count($knowledgeImagesManifest, 'stream_get_contents($handle, 5 * 1024 * 1024 + 1)') >= 2 && str_contains($knowledgeImagesManifest, 'strlen($raw) > 5 * 1024 * 1024') && str_contains($knowledgeImagesManifest, 'strlen($oldRaw) > 5 * 1024 * 1024') && str_contains($knowledgeImagesManifest, 'strlen($json) > 5 * 1024 * 1024'));
$check('Knowledge document GET response must cap manifest entries at 100', str_contains($knowledgeDocumentsManifest, 'count($documentManifest) > 100') && str_contains($knowledgeDocumentsManifest, 'دریافت هم‌زمان'));
$knowledgeDocumentReader = $read('modules/knowledge_base/services/KnowledgeDocumentReader.php');
$check('Knowledge PDF extraction must cap individual and aggregate decompressed stream bytes', str_contains($knowledgeDocumentReader, '$totalPdfStreamBytes = 0') && str_contains($knowledgeDocumentReader, 'gzuncompress($stream, 2 * 1024 * 1024)') && str_contains($knowledgeDocumentReader, '$totalPdfStreamBytes > 8 * 1024 * 1024'));


$seoRenderedSaveEndpoint = $read('modules/seo-check/save-rendered.php');
$seoReportSanitizer = $read('app/seo_report_html.php');
$seoHistoryPage = $read('modules/user-management/seo-history.php');
$check('Shared SEO report sanitizer must use a non-network HTML parser and strict allowlists', str_contains($seoReportSanitizer, 'LIBXML_NONET') && str_contains($seoReportSanitizer, '$allowedTags =') && str_contains($seoReportSanitizer, '$allowedAttributes =') && str_contains($seoReportSanitizer, 'removeAttributeNode($attribute)') && str_contains($seoReportSanitizer, 'return strpos($safeHtml'));
$check('Archived SEO reports must be sanitized both before database storage and before legacy records are rendered', str_contains($seoRenderedSaveEndpoint, 'seo_report_sanitize_html($html)') && strpos($seoRenderedSaveEndpoint, '$html=$safeHtml') < strpos($seoRenderedSaveEndpoint, 'UPDATE user_seo_analysis_history SET report_html=:html') && str_contains($seoHistoryPage, 'seo_report_sanitize_html((string)$item[\'report_html\'])') && str_contains($seoHistoryPage, '<?= $safeArchivedHtml ?>'));

$preparedMessageImageEndpoint = $read('modules/prepared-messages/image.php');
$check('Prepared message image delivery must verify opened file identity and cap bytes before MIME detection and output', str_contains($preparedMessageImageEndpoint, 'fopen($file, \'rb\')') && str_contains($preparedMessageImageEndpoint, 'lstat($filePath)') && str_contains($preparedMessageImageEndpoint, 'fstat($handle)') && str_contains($preparedMessageImageEndpoint, 'stream_get_contents($handle, 10 * 1024 * 1024 + 1)') && str_contains($preparedMessageImageEndpoint, 'strlen($imageBytes) > 10 * 1024 * 1024') && str_contains($preparedMessageImageEndpoint, 'finfo(FILEINFO_MIME_TYPE))->buffer($imageBytes)') && str_contains($preparedMessageImageEndpoint, 'echo $imageBytes'));

$wordpressSettingsEndpoint = $read('modules/wordpress_publishing/settings.php');
$check('WordPress settings unexpected failures must log details and return only a tracking ID', str_contains($wordpressSettingsEndpoint, "error_log('[WordPress publishing settings][' . \$errorId . ']") && str_contains($wordpressSettingsEndpoint, 'شناسه پیگیری:') && !str_contains($wordpressSettingsEndpoint, "wp_settings_json(500, ['success' => false, 'message' => 'ذخیره تنظیمات انجام نشد: ' . \$e->getMessage()])"));


$check('WordPress brand logos must be served only from a protected tenant directory and reject symlinks', str_contains($wordpressSettingsEndpoint, 'function wp_settings_protect_logo_directory') && str_contains($wordpressSettingsEndpoint, 'Require all denied') && str_contains($wordpressSettingsEndpoint, 'Options -Indexes\\n<IfModule mod_authz_core.c>') && !str_contains($wordpressSettingsEndpoint, 'Options -Indexes\\\\n<IfModule mod_authz_core.c>') && str_contains($wordpressSettingsEndpoint, 'is_link($logoPath)') && str_contains($wordpressSettingsEndpoint, 'realpath($logoPath)') && strpos($wordpressSettingsEndpoint, 'wp_settings_protect_logo_directory($logoDir, false)') < strpos($wordpressSettingsEndpoint, 'foreach ($candidateNames as $candidate)') && str_contains($wordpressSettingsEndpoint, 'wp_settings_protect_logo_directory($logoDir, true)'));


$check('WordPress brand logo removal must validate the tenant directory before filesystem operations', strpos($wordpressSettingsEndpoint, 'wp_settings_protect_logo_directory($logoDir, false);') < strpos($wordpressSettingsEndpoint, "if ((\$_POST['remove_brand_logo'] ?? '') === '1')"));
$check('WordPress brand logo uploads must validate actual file size, image dimensions, and MIME consistency', str_contains($wordpressSettingsEndpoint, 'filesize($uploadTmp)') && str_contains($wordpressSettingsEndpoint, 'getimagesize($uploadTmp)') && str_contains($wordpressSettingsEndpoint, '$imageInfo[0]*$imageInfo[1]'));
$check('WordPress brand logo responses must cap bytes and verify opened file identity before base64 encoding', str_contains($wordpressSettingsEndpoint, 'fopen($logoReal, \'rb\')') && str_contains($wordpressSettingsEndpoint, 'fstat($logoHandle)') && str_contains($wordpressSettingsEndpoint, 'stream_get_contents($logoHandle, 5 * 1024 * 1024 + 1)') && str_contains($wordpressSettingsEndpoint, 'strlen($logoBytes) > 5 * 1024 * 1024') && str_contains($wordpressSettingsEndpoint, 'base64_encode($logoBytes)'));



$gscReportEndpoint = $read('gsc-report.php');
$check('GSC token refresh must enforce HTTPS, TLS, no redirects and a streaming 1 MB response cap', str_contains($gscReportEndpoint, '$maxTokenResponseBytes=1048576') && str_contains($gscReportEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($gscReportEndpoint, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($gscReportEndpoint, 'CURLOPT_SSL_VERIFYPEER=>true') && str_contains($gscReportEndpoint, 'CURLOPT_SSL_VERIFYHOST=>2') && str_contains($gscReportEndpoint, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS'));
$check('GSC single and multi API requests must enforce independent streaming 5 MB response caps', substr_count($gscReportEndpoint, '$maxResponseBytes=5*1024*1024') >= 2 && substr_count($gscReportEndpoint, 'CURLOPT_WRITEFUNCTION') >= 4 && str_contains($gscReportEndpoint, '$buffers[$index]') && str_contains($gscReportEndpoint, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($gscReportEndpoint, 'CURLOPT_SSL_VERIFYPEER=>true'));
$check('GSC URL inspection batches must cap each response at 2 MB and reject redirects', str_contains($gscReportEndpoint, '$maxResponseBytes=2*1024*1024') && str_contains($gscReportEndpoint, '$buffers[$index]') && str_contains($gscReportEndpoint, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($gscReportEndpoint, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS'));


$instagramConnectEndpoint = $read('modules/instagram_connect/index.php');
$check('Bale, Rubika and Telegram connection test exceptions must be logged and sanitized', str_contains($instagramConnectEndpoint, "error_log('[Bale connection test][' . \$errorId . '] ' . \$e->getMessage())") && str_contains($instagramConnectEndpoint, "error_log('[Rubika connection test][' . \$errorId . '] ' . \$e->getMessage())") && str_contains($instagramConnectEndpoint, "error_log('[Telegram connection test][' . \$errorId . '] ' . \$e->getMessage())") && !str_contains($instagramConnectEndpoint, "'تست بله ناموفق بود: ' . \$e->getMessage()") && !str_contains($instagramConnectEndpoint, "'تست روبیکا ناموفق بود: ' . \$e->getMessage()") && !str_contains($instagramConnectEndpoint, "'تست تلگرام ناموفق بود: ' . \$e->getMessage()"));


$operationsApi = $read('modules/user-management/operations_api.php');
$check('Knowledge document extraction failures must persist a generic message instead of parser internals', str_contains($operationsApi, "KnowledgeProcessingStore::fail(\$pdo,\$docRunId,(int)\$docProcessing['source_version'],'استخراج متن سند ناموفق بود.')") && !str_contains($operationsApi, "KnowledgeProcessingStore::fail(\$pdo,\$docRunId,(int)\$docProcessing['source_version'],\$extractError->getMessage())"));


$instagramConnectEndpoint = $read('modules/instagram_connect/index.php');

$check('Instagram account cache reads must reject symlinks and cap JSON at one megabyte', str_contains($instagramConnectEndpoint, 'function ig_connect_read_accounts_cache') && str_contains($instagramConnectEndpoint, '$maxBytes = 1024 * 1024') && str_contains($instagramConnectEndpoint, 'stream_get_contents($handle, $maxBytes + 1)') && str_contains($instagramConnectEndpoint, 'lstat($path)') && str_contains($instagramConnectEndpoint, 'fstat($handle)') && !str_contains($instagramConnectEndpoint, 'file_get_contents($accountsCacheFile)'));
$check('Instagram account cache writes must use exclusive verified temporary files and atomic replacement', str_contains($instagramConnectEndpoint, 'function ig_connect_write_accounts_cache') && str_contains($instagramConnectEndpoint, "fopen(\$temporary, 'x+b')") && str_contains($instagramConnectEndpoint, 'random_bytes(16)') && str_contains($instagramConnectEndpoint, 'hash_equals(hash(\'sha256\', $json), $tempHash)') && str_contains($instagramConnectEndpoint, 'rename($temporary, $path)') && !str_contains($instagramConnectEndpoint, 'file_put_contents($accountsCacheFile'));
$check('Instagram Connect provider requests must use fixed HTTPS hosts and bounded responses', str_contains($instagramConnectEndpoint, 'function ig_connect_json_request') && str_contains($instagramConnectEndpoint, 'api.telegram.org') && str_contains($instagramConnectEndpoint, 'chirpie.ai') && str_contains($instagramConnectEndpoint, 'CURLOPT_PROTOCOLS => CURLPROTO_HTTPS') && str_contains($instagramConnectEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($instagramConnectEndpoint, 'CURLOPT_FOLLOWLOCATION => false'));
$instagramImageEndpoint = $read('modules/instagram_connect/generate_image.php');
$check('Instagram shared image preparation must accept only JPEG PNG and WebP source images', str_contains($instagramImageEndpoint, '$allowedImageTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG]') && str_contains($instagramImageEndpoint, 'IMAGETYPE_WEBP') && str_contains($instagramImageEndpoint, "['image/jpeg', 'image/png', 'image/webp']"));

$check('Instagram JPEG upload temp files must be size-checked and read with a strict byte limit', str_contains($instagramImageEndpoint, '$maxUploadBytes = 4 * 1024 * 1024') && str_contains($instagramImageEndpoint, 'filesize($temp)') && str_contains($instagramImageEndpoint, "fopen(\$temp, 'rb')") && str_contains($instagramImageEndpoint, 'stream_get_contents($tempHandle, $maxUploadBytes + 1)') && !str_contains($instagramImageEndpoint, 'file_get_contents($temp)'));
$check('Instagram source image processing must pin Chirpie DNS and cap decoded image dimensions', str_contains($instagramImageEndpoint, "\$chirpieResolve = ig_image_public_host_resolution('chirpie.ai')") && str_contains($instagramImageEndpoint, "'POST',") && str_contains($instagramImageEndpoint, '$chirpieResolve') && str_contains($instagramImageEndpoint, 'getimagesizefromstring') && str_contains($instagramImageEndpoint, '$sourceWidth * $sourceHeight') && str_contains($instagramImageEndpoint, '@chmod($temp, 0600)'));


$linkedInstagramEndpoint = $read('modules/instagram_connect/publish_linked.php');
$linkedRequestStart = strpos($linkedInstagramEndpoint, 'function linked_request(');
$linkedRequestEnd = strpos($linkedInstagramEndpoint, 'function linked_is_instagram_url(', $linkedRequestStart);
$linkedRequestBody = $linkedRequestStart !== false && $linkedRequestEnd !== false ? substr($linkedInstagramEndpoint, $linkedRequestStart, $linkedRequestEnd - $linkedRequestStart) : '';
$check('Linked Instagram outbound requests must reuse the already authenticated tenant ID without re-reading session identity', str_contains($linkedInstagramEndpoint, 'function linked_request(int $userId,') && str_contains($linkedRequestBody, 'tenant_setting_get($pdo, $userId, \'wp_site_url\')') && !str_contains($linkedRequestBody, 'auth_current_user(') && substr_count($linkedInstagramEndpoint, 'linked_request($userId,') === 4);



$check('GSC sitemap and page-title fetches must explicitly restrict protocols and verify TLS', substr_count($gsc, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS') >= 2 && substr_count($gsc, 'CURLOPT_SSL_VERIFYPEER=>true') >= 4 && substr_count($gsc, 'CURLOPT_SSL_VERIFYHOST=>2') >= 4);
$check('GSC site fetches must validate and pin both public IPv4 and IPv6 DNS answers', str_contains($gsc, 'DNS_A|DNS_AAAA') && str_contains($gsc, '$record[\'ipv6\']') && str_contains($gsc, 'strpos($ip,\':\')!==false?\'[\'.$ip.\']\':$ip') && !str_contains($gsc, 'CURL_IPRESOLVE_V4'));


$check('GSC host normalization must handle bracketed IPv6 URL authorities', str_contains($gsc, 'substr($host, 1, -1)') && str_contains($gsc, 'gsc_normalize_host($host)'));


$tenantSettings = $read('app/tenant_settings.php');
$tenantMigrationStart = strpos($tenantSettings, 'function tenant_settings_migrate_legacy(');
$tenantMigrationEnd = strpos($tenantSettings, 'function tenant_connection_setting_key(', $tenantMigrationStart);
$tenantMigrationBody = $tenantMigrationStart !== false && $tenantMigrationEnd !== false ? substr($tenantSettings, $tenantMigrationStart, $tenantMigrationEnd - $tenantMigrationStart) : '';
$check('Legacy SEO site URL must be selected before the migration deletes its setting row', str_contains($tenantMigrationBody, "setting_key IN (\\'wp_site_url\\',\\'seo_site_url\\'") && str_contains($tenantMigrationBody, 'foreach ($allowed as $key) $delete->execute'));


$tenantConnectionKeyStart = strpos($tenantSettings, 'function tenant_connection_setting_key(');
$tenantConnectionKeyEnd = strpos($tenantSettings, 'function tenant_settings_ensure_schema(', $tenantConnectionKeyStart);
$tenantConnectionKeyBody = $tenantConnectionKeyStart !== false && $tenantConnectionKeyEnd !== false ? substr($tenantSettings, $tenantConnectionKeyStart, $tenantConnectionKeyEnd - $tenantConnectionKeyStart) : '';
$check('SEO site URL must use the encrypted per-tenant settings store', str_contains($tenantConnectionKeyBody, "'seo_site_url'"));


$imageStyleIndex = $read('modules/image-style-library/index.php');
$privateReadyStart = strpos($imageStyleIndex, 'function image_style_library_private_ready(');
$privateReadyEnd = strpos($imageStyleIndex, 'function image_style_library_read_json(', $privateReadyStart);
$privateReadyBody = $privateReadyStart !== false && $privateReadyEnd !== false ? substr($imageStyleIndex, $privateReadyStart, $privateReadyEnd - $privateReadyStart) : '';
$check('Image style library access-control metadata must use bounded inode-verified reads and restrictive permissions', str_contains($imageStyleIndex, 'function image_style_library_read_small_file(') && str_contains($privateReadyBody, 'image_style_library_read_small_file($deny, 4096)') && str_contains($privateReadyBody, '@chmod($path, 0700)') && str_contains($privateReadyBody, '@chmod($deny, 0600)') && !str_contains($privateReadyBody, 'file_get_contents($deny)'));


$modelTitleRun = $read('modules/model-title-test/run.php');
$keywordBankGenerate = $read('modules/user-management/keyword-bank_generate.php');
$keywordImageStart = strpos($keywordBankGenerate, 'function keyword_ai_image_data(string $file):array{');
$keywordImageEnd = strpos($keywordBankGenerate, '\n}', $keywordImageStart);
$keywordImageBlock = $keywordImageStart !== false ? substr($keywordBankGenerate, $keywordImageStart, $keywordImageEnd !== false ? $keywordImageEnd - $keywordImageStart : 5000) : '';
$check('Keyword bank image processing must use bounded inode-verified reads and validate pixel dimensions before GD decode', str_contains($keywordImageBlock, 'lstat($file)') && str_contains($keywordImageBlock, 'fstat($handle)') && str_contains($keywordImageBlock, 'stream_get_contents($handle,5*1024*1024+1)') && str_contains($keywordImageBlock, 'getimagesizefromstring($bytes)') && str_contains($keywordImageBlock, '24000000') && strpos($keywordImageBlock, 'imagecreatefromstring($bytes)') > strpos($keywordImageBlock, 'getimagesizefromstring($bytes)') && !str_contains($keywordImageBlock, 'file_get_contents($file)') && substr_count($keywordImageBlock, 'stream_get_contents($handle') === 1);
$knowledgeImages = $read('modules/knowledge_base/images.php');
$check('Knowledge image upload must fail closed when restrictive file permissions cannot be applied', str_contains($knowledgeImages, 'if (!@chmod($dest, 0600))') && str_contains($knowledgeImages, "تنظیم دسترسی امن فایل تصویر ناموفق بود.") && strpos($knowledgeImages, '@chmod($dest,0600)') === false);


$secretStore = $read('app/secret_store.php');
$secretDirStart = strpos($secretStore, 'function app_secret_dir(');
$secretDirEnd = strpos($secretStore, 'function app_secret_key(', $secretDirStart);
$secretDirBody = $secretDirStart !== false && $secretDirEnd !== false ? substr($secretStore, $secretDirStart, $secretDirEnd - $secretDirStart) : '';
$check('System secret directory metadata must use bounded inode-verified reads and restrictive permissions', str_contains($secretStore, 'function app_secret_read_small_file(') && str_contains($secretDirBody, 'app_secret_read_small_file($deny, 4096)') && str_contains($secretDirBody, '@chmod($dir, 0700)') && str_contains($secretDirBody, '@chmod($deny, 0644)') && str_contains($secretDirBody, '@chmod($index, 0644)') && !str_contains($secretDirBody, 'file_get_contents($deny)'));


$tenantLegacyImages = $read('app/tenant_settings.php');
$tenantLegacyMigrationStart = strpos($tenantLegacyImages, 'function tenant_site_key_migrate_legacy_paths(');
$tenantLegacyMigrationEnd = strpos($tenantLegacyImages, 'function tenant_site_key(', $tenantLegacyMigrationStart);
$tenantLegacyMigrationBody = $tenantLegacyMigrationStart !== false && $tenantLegacyMigrationEnd !== false ? substr($tenantLegacyImages, $tenantLegacyMigrationStart, $tenantLegacyMigrationEnd - $tenantLegacyMigrationStart) : '';
$check('Legacy tenant image migration must bound manifest reads, reject symlinks, and validate copied image bytes', str_contains($tenantLegacyImages, 'function tenant_settings_read_bounded_file(') && str_contains($tenantLegacyImages, 'function tenant_settings_copy_legacy_image(') && str_contains($tenantLegacyMigrationBody, 'tenant_settings_read_bounded_file($sourceManifestPath, 2 * 1024 * 1024)') && str_contains($tenantLegacyMigrationBody, 'tenant_settings_read_bounded_file($targetManifestPath, 2 * 1024 * 1024)') && str_contains($tenantLegacyMigrationBody, 'tenant_settings_read_bounded_file($ownerFile, 80)') && str_contains($tenantLegacyMigrationBody, 'tenant_settings_copy_legacy_image($sourceFile, $targetFile, min(25 * 1024 * 1024, $remainingBytes))') && str_contains($tenantLegacyMigrationBody, 'count($sourceItems) > 500') && str_contains($tenantLegacyMigrationBody, '$maxMigrationBytes = 100 * 1024 * 1024') && !str_contains($tenantLegacyMigrationBody, '@copy($sourceFile, $targetFile)'));


$backup = $read('backup.php');
$backupWriterStart = strpos($backup, '$writeSql = static function');
$backupWriterEnd = strpos($backup, "\n    };", $backupWriterStart);
$backupWriter = $backupWriterStart !== false && $backupWriterEnd !== false ? substr($backup, $backupWriterStart, $backupWriterEnd - $backupWriterStart) : '';
$check('Full database backup SQL writer must handle partial writes until every byte is stored', str_contains($backupWriter, 'while ($offset < $length)') && str_contains($backupWriter, '$written === false || $written === 0') && str_contains($backupWriter, '$offset += $written'));

$keywordBankGenerate = $read('modules/user-management/keyword-bank_generate.php');
$check('Keyword bank AI endpoint must reject non-scalar CSRF and user IDs before using their values', str_contains($keywordBankGenerate, '!is_string($csrfToken)||!csrf_is_valid($csrfToken)') && str_contains($keywordBankGenerate, 'is_string($userIdInput)||is_int($userIdInput)') && strpos($keywordBankGenerate, '!is_string($csrfToken)') < strpos($keywordBankGenerate, '$userIdInput=$_POST'));
$check('Keyword bank AI manifest reads must be bounded and verify the opened file identity and size', str_contains($keywordBankGenerate, 'function keyword_ai_manifest(string $path):array') && str_contains($keywordBankGenerate, 'stream_get_contents($handle,5*1024*1024+1)') && str_contains($keywordBankGenerate, 'lstat($path)') && str_contains($keywordBankGenerate, 'fstat($handle)') && str_contains($keywordBankGenerate, 'strlen($raw)!=='));

$check('Instagram caption endpoints must validate scalar CSRF tokens before authentication', str_contains($instagramCaptionEndpoint, '$csrfToken = $_POST[\'_csrf_token\'] ?? null;') && str_contains($instagramCaptionEndpoint, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)') && strpos($instagramCaptionEndpoint, '!is_string($csrfToken)') < strpos($instagramCaptionEndpoint, 'auth_ensure_schema($pdo)') && str_contains($legacyCaptionEndpoint, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)'));
$check('Instagram image endpoints must validate scalar CSRF tokens before authentication', str_contains($instagramImageEndpoint, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)') && strpos($instagramImageEndpoint, '!is_string($csrfToken)') < strpos($instagramImageEndpoint, 'auth_ensure_schema($pdo)') && str_contains($legacyImageEndpoint, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)'));
$check('Instagram source image URL must be a bounded scalar string', str_contains($instagramImageEndpoint, '!is_string($sourceUrlInput) || strlen($sourceUrlInput) > 2048') && str_contains($instagramImageEndpoint, '$sourceUrl = trim($sourceUrlInput)'));
$check('Legacy Instagram image temp file permissions must be enforced before encoding', str_contains($legacyImageEndpoint, '!@chmod($temp, 0600) || !imagejpeg($dest,$temp,92)') && !str_contains($legacyImageEndpoint, "@chmod(\$temp, 0600);"));

$knowledgeImagesEndpoint = $read('modules/knowledge_base/images.php');
$knowledgeDocumentsEndpoint = $read('modules/knowledge_base/documents.php');
$check('Knowledge base image endpoint must reject non-scalar CSRF tokens before mutation', str_contains($knowledgeImagesEndpoint, '$csrfToken = $_POST[\'csrf_token\'] ?? null;') && str_contains($knowledgeImagesEndpoint, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)'));
$check('Knowledge base document endpoint must reject non-scalar CSRF tokens before mutation', str_contains($knowledgeDocumentsEndpoint, '$csrfToken = $_POST[\'csrf_token\'] ?? null;') && str_contains($knowledgeDocumentsEndpoint, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)'));
$check('Knowledge base document access rules must use bounded inode-verified reads', str_contains($knowledgeDocumentsEndpoint, 'function knowledge_document_read_small_file(string $path, int $maxBytes): ?string') && str_contains($knowledgeDocumentsEndpoint, 'stream_get_contents($handle, $maxBytes + 1)') && str_contains($knowledgeDocumentsEndpoint, 'knowledge_document_read_small_file($accessFile, 4096)') && !str_contains($knowledgeDocumentsEndpoint, '$accessRules = @file_get_contents($accessFile)'));

$keywordBank = $read('modules/user-management/keyword-bank_api.php');
$check('Keyword bank API must reject non-scalar CSRF, user ID, action and tag ID values', str_contains($keywordBank, '!is_string($csrfToken)||!csrf_is_valid($csrfToken)') && str_contains($keywordBank, 'is_string($userIdInput)||is_int($userIdInput)') && str_contains($keywordBank, '!is_string($actionInput)') && str_contains($keywordBank, 'is_string($tagIdInput)||is_int($tagIdInput)'));
$check('Title feedback API must reject non-scalar CSRF, IDs and action values', str_contains($titleFeedback, '!is_string($csrfToken)||!csrf_is_valid($csrfToken)') && str_contains($titleFeedback, 'is_string($uidInput)||is_int($uidInput)') && str_contains($titleFeedback, 'is_string($topicIdInput)||is_int($topicIdInput)') && str_contains($titleFeedback, '!is_string($actionInput)'));

$operationsApi = $read('modules/user-management/operations_api.php');
$check('Content operations API must reject non-scalar action and CSRF values', str_contains($operationsApi, '$actionInput') && str_contains($operationsApi, '!is_string($actionInput)') && str_contains($operationsApi, '!is_string($csrfToken)||!csrf_is_valid($csrfToken)'));
$check('Content operations admin target user ID must be scalar before integer validation', str_contains($operationsApi, '$userIdInput=$_POST[\'user_id\']??null;') && str_contains($operationsApi, 'is_string($userIdInput)||is_int($userIdInput)'));

$feedbackDelete = $read('modules/feedback/delete.php');
$feedbackMarkRead = $read('modules/feedback/mark-read.php');
$preparedPreference = $read('modules/prepared-messages/preference.php');
$check('Feedback delete must reject non-scalar CSRF and notification IDs', str_contains($feedbackDelete, '!is_string($csrfToken)||!csrf_is_valid($csrfToken)') && str_contains($feedbackDelete, 'is_string($notificationIdInput)||is_int($notificationIdInput)'));
$check('Feedback mark-read must reject non-scalar CSRF and notification IDs', str_contains($feedbackMarkRead, '!is_string($csrfToken)||!csrf_is_valid($csrfToken)') && str_contains($feedbackMarkRead, 'is_string($notificationIdInput)||is_int($notificationIdInput)'));
$check('Prepared-message preference must reject non-scalar CSRF tokens', str_contains($preparedPreference, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)'));

$instagramConnect = $read('modules/instagram_connect/index.php');
$check('Instagram legacy secret migration must use bounded inode-verified reads', str_contains($instagramConnect, 'function ig_read_legacy_secret_file(string $path, int $maxBytes): ?string') && str_contains($instagramConnect, 'ig_read_legacy_secret_file($settingsFile, 16384)') && str_contains($instagramConnect, 'ig_read_legacy_secret_file($keyFile, 128)') && !str_contains($instagramConnect, '@file_get_contents($settingsFile)') && !str_contains($instagramConnect, '@file_get_contents($keyFile)'));

$feedbackInbox = $read('modules/feedback/index.php');
$preparedMessages = $read('modules/prepared-messages/index.php');
$check('Feedback inbox must reject non-scalar CSRF and notification IDs', str_contains($feedbackInbox, 'is_string($csrfToken)&&csrf_is_valid($csrfToken)') && str_contains($feedbackInbox, 'is_string($notificationIdInput)||is_int($notificationIdInput)'));
$check('Prepared messages must validate CSRF, action, ID, text and upload metadata types', str_contains($preparedMessages, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)') && str_contains($preparedMessages, '!is_string($actionInput)') && str_contains($preparedMessages, 'is_string($titleInput)') && str_contains($preparedMessages, 'is_string($uploadTmpName)') && str_contains($preparedMessages, 'is_int($uploadSize)'));

$preparedMessagesStorage = $read('modules/prepared-messages/index.php');
$check('Prepared-message access rules must use bounded inode-verified reads and enforce readable permissions', str_contains($preparedMessagesStorage, 'function prepared_messages_read_small_file(string $path, int $maxBytes): ?string') && str_contains($preparedMessagesStorage, 'prepared_messages_read_small_file($denyFile, 4096)') && str_contains($preparedMessagesStorage, '!@chmod($denyFile, 0644)') && !str_contains($preparedMessagesStorage, '$rules = @file_get_contents($denyFile)'));

$knowledgeImages = $read('modules/knowledge_base/images.php');
$check('Knowledge image manifest reads must verify file identity after bounded reads', str_contains($knowledgeImages, '$afterStat = @fstat($handle); $pathAfter = @lstat($path);') && str_contains($knowledgeImages, '(int)$afterStat[\'size\'] !== strlen($raw)'));
$check('Knowledge image mutations must reject non-scalar action and metadata fields', str_contains($knowledgeImages, 'if (!is_string($actionInput))') && str_contains($knowledgeImages, '!is_string($titleInput) || !is_string($descriptionInput) || !is_string($promptInput)'));
$check('Knowledge image uploads must validate parallel upload metadata arrays and scalar entries', str_contains($knowledgeImages, '!is_array($files[\'tmp_name\'])') && str_contains($knowledgeImages, 'count($files[\'size\']) !== count($files[\'name\'])') && str_contains($knowledgeImages, '!is_int($sizeInput) || !is_int($errorInput)'));
$uploadDecodeStart = strpos($knowledgeImages, '$info = @getimagesize($tmp);');
$uploadDecodeEnd = strpos($knowledgeImages, '$source = false;', $uploadDecodeStart);
$uploadValidation = $uploadDecodeStart !== false && $uploadDecodeEnd !== false ? substr($knowledgeImages, $uploadDecodeStart, $uploadDecodeEnd - $uploadDecodeStart) : '';
$check('Knowledge image uploads must cap dimensions and total pixels before invoking GD decoders', str_contains($uploadValidation, '(int)$info[0] > 8000') && str_contains($uploadValidation, '(int)$info[1] > 8000') && str_contains($uploadValidation, '((int)$info[0] * (int)$info[1]) > 16000000') && strpos($uploadValidation, '$source = false;') === false);
$mttImageStart = strpos($modelTitleRun, 'function mtt_image(string $file): array {');
$mttImageEnd = strpos($modelTitleRun, 'function ', $mttImageStart + 10);
$mttImageBlock = $mttImageStart !== false ? substr($modelTitleRun, $mttImageStart, $mttImageEnd !== false ? $mttImageEnd - $mttImageStart : 5000) : '';
$check('Model title test image processing must bound file reads and reject oversized pixel dimensions before GD decode', str_contains($mttImageBlock, '5 * 1024 * 1024') && str_contains($mttImageBlock, 'getimagesizefromstring($bytes)') && str_contains($mttImageBlock, '24000000') && strpos($mttImageBlock, 'imagecreatefromstring($bytes)') > strpos($mttImageBlock, 'getimagesizefromstring($bytes)'));

$check('Knowledge image serving must revalidate opened-file identity after reading and validate WebP bytes before base64 output', str_contains($knowledgeImagesEndpoint, '$afterStat = @fstat($handle)') && str_contains($knowledgeImagesEndpoint, '$pathAfter = @lstat($safeFile)') && str_contains($knowledgeImagesEndpoint, '(int)$pathAfter[\'ino\'] !== (int)$handleStat[\'ino\']') && str_contains($knowledgeImagesEndpoint, 'getimagesizefromstring($bytes)') && str_contains($knowledgeImagesEndpoint, 'image/webp') && str_contains($knowledgeImagesEndpoint, '$totalImageBytes + $size > $maxImageBytes'));

$check('Job completion and failure must require the exact claim ownership token', str_contains($jobQueue, 'lock_token CHAR(64) NULL') && str_contains($jobQueue, '$lockToken = bin2hex(random_bytes(32))') && str_contains($jobQueue, 'AND lock_token = :lock_token') && str_contains($jobWorkerService, 'complete($jobId, (string)($job[\'lock_token\'] ?? \'\'), $result)') && str_contains($jobWorkerService, 'fail($jobId, (string)($job[\'lock_token\'] ?? \'\'), $e->getMessage())'));

$check('Job lock-token schema migration must tolerate concurrent requests only when the column now exists', str_contains($jobQueue, 'catch (PDOException $migrationError)') && str_contains($jobQueue, 'Another request may have completed the same additive migration.') && str_contains($jobQueue, 'throw $migrationError;') && str_contains($jobQueue, 'SHOW COLUMNS FROM jobs LIKE \'lock_token\''));

$jobsIndex = $read('modules/jobs/index.php');
$check('Published Instagram links in article history must require HTTPS, an exact host allowlist, no credentials and a safe post path', str_contains($jobsIndex, "\$instagramScheme === 'https'") && str_contains($jobsIndex, "['instagram.com', 'www.instagram.com', 'm.instagram.com']") && str_contains($jobsIndex, "!isset(\$instagramParts['user'])") && str_contains($jobsIndex, "!isset(\$instagramParts['pass'])") && str_contains($jobsIndex, "preg_match('~^/(p|reel|tv)/[^/?#]+/?$~', \$instagramPath)"));

$operationsPage = $read('modules/user-management/operations.php');
$check('Operations API error responses must be parsed in an inert document, never injected into the live DOM', substr_count($operationsPage, "new DOMParser()->parseFromString") === 0 && substr_count($operationsPage, "new DOMParser().parseFromString(raw,'text/html')") === 2 && !str_contains($operationsPage, 'detail.innerHTML=raw'));

$operationsPage = $read('modules/user-management/operations.php');
$check('Brand-logo drag HTML must be built with a DOM node and only HTTP(S) URLs', str_contains($operationsPage, "['http:','https:'].includes(absoluteLogo.protocol)") && str_contains($operationsPage, "document.createElement('img')") && str_contains($operationsPage, "setData('text/html',dragImage.outerHTML)") && !str_contains($operationsPage, "setData('text/html','<img src=\"'+absoluteLogoUrl"));

$imageStylePage = $read('modules/image-style-library/index.php');
$check('Image-style uploads must fail closed when private file permissions cannot be set', str_contains($imageStylePage, '} elseif (!@chmod($destination, 0600)) {') && str_contains($imageStylePage, 'تنظیم دسترسی امن فایل تصویر ناموفق بود؛ تصویر ذخیره نشد.') && !str_contains($imageStylePage, '@chmod($destination, 0600);'));

$preparedMessagesPage = $read('modules/prepared-messages/index.php');
$check('Prepared-message image uploads must fail closed when private file permissions cannot be set', str_contains($preparedMessagesPage, 'if (!@chmod($newImagePath, 0600)) {') && str_contains($preparedMessagesPage, 'تنظیم دسترسی امن تصویر ناموفق بود؛ تصویر ذخیره نشد.') && str_contains($preparedMessagesPage, 'if (!is_link($newImagePath) && is_file($newImagePath)) @unlink($newImagePath);'));

$modelTitlePage = $read('modules/model-title-test/index.php');
$check('Model title test must persist structured result data and rebuild restored content with textContent, never saved HTML', str_contains($modelTitlePage, 'body:card.dataset.resultState ? JSON.parse(saved.body) : null') === false && str_contains($modelTitlePage, 'body:card.dataset.resultState ? JSON.parse(card.dataset.resultState) : null') && str_contains($modelTitlePage, 'function renderStoredBody(card,state)') && str_contains($modelTitlePage, 'message.textContent=state.message.slice(0,2000)') && str_contains($modelTitlePage, 'articleTitle.textContent=idea.article_title.slice(0,1000)') && str_contains($modelTitlePage, 'socialTitle.textContent=idea.social_title.slice(0,1000)') && !str_contains($modelTitlePage, 'innerHTML=saved.body') && !str_contains($modelTitlePage, "body:card.querySelector('.model-title-test-body').innerHTML"));

$dashboardPage = $read('modules/dashboard/index.php');
$check('Dashboard secret visibility icons must only inject fixed, source-controlled SVG path literals', substr_count($dashboardPage, 'innerHTML = show') === 4 && substr_count($dashboardPage, 'M3 3l18 18') >= 3 && !str_contains($dashboardPage, 'innerHTML = data') && !str_contains($dashboardPage, 'innerHTML = response'));
$wordpressPublishingPage = $read('modules/wordpress_publishing/index.php');
$iconHelperStart = strpos($wordpressPublishingPage, 'const iconButton=(label,svg)=>');
$iconHelper = $iconHelperStart !== false ? substr($wordpressPublishingPage, $iconHelperStart, 500) : '';
$check('WordPress image icon helper must be called only with fixed SVG markup, never API or user-provided strings', str_contains($iconHelper, 'b.innerHTML=svg') && substr_count($wordpressPublishingPage, "iconButton('حذف تصویر','<svg") === 1 && substr_count($wordpressPublishingPage, 'iconButton(') === 1);

$igImageDns = $read('modules/instagram_connect/generate_image.php');
$credentialImageDns = $read('modules/wordpress_credentials/generate_image.php');
$externalResearchDns = $read('modules/wordpress_publishing/services/ExternalLinkResearch.php');
$articlePublisherDns = $read('modules/wordpress_publishing/services/ArticlePublisher.php');
$taxonomyAssignerDns = $read('modules/wordpress_publishing/services/TaxonomyAssigner.php');
$check('Instagram generated-image source DNS validation rejects IPv4-mapped IPv6 for literal and resolved hosts', str_contains($igImageDns, 'function ig_image_safe_public_ip') && str_contains($igImageDns, 'ig_image_safe_public_ip($host)') && str_contains($igImageDns, 'ig_image_safe_public_ip($ip)') && str_contains($igImageDns, 'inet_pton($ip)'));
$check('WordPress credential image DNS validation rejects IPv4-mapped IPv6 for literal and resolved hosts', str_contains($credentialImageDns, 'function ig_image_public_ip_safe') && str_contains($credentialImageDns, 'ig_image_public_ip_safe($host)') && str_contains($credentialImageDns, 'ig_image_public_ip_safe($ip)') && str_contains($credentialImageDns, 'inet_pton($ip)'));
$check('External-link research DNS validation rejects IPv4-mapped IPv6 before pinning', str_contains($externalResearchDns, 'function isPublicResolvedIp') && str_contains($externalResearchDns, '$this->isPublicResolvedIp($ip)') && str_contains($externalResearchDns, 'inet_pton($ip)'));
$check('Article publishing WordPress DNS validation rejects IPv4-mapped IPv6 for literals and A/AAAA records', str_contains($articlePublisherDns, 'function isPublicWordPressIp') && str_contains($articlePublisherDns, '$this->isPublicWordPressIp($host)') && str_contains($articlePublisherDns, '$this->isPublicWordPressIp($ip)') && str_contains($articlePublisherDns, 'inet_pton($ip)'));
$check('Taxonomy WordPress DNS validation rejects IPv4-mapped IPv6 for literals and A/AAAA records', str_contains($taxonomyAssignerDns, 'function isPublicWordPressIp') && str_contains($taxonomyAssignerDns, '$this->isPublicWordPressIp($host)') && str_contains($taxonomyAssignerDns, '$this->isPublicWordPressIp($ip)') && str_contains($taxonomyAssignerDns, 'inet_pton($ip)'));

$gscReportDns = $read('gsc-report.php');
$ga4ReportDns = $read('ga4-report.php');
$googleTrendsDns = $read('google-trends.php');
$check('Search Console token, API, multi-inspection and site-fetch requests must use validated DNS-pinned destinations', str_contains($gscReportDns, 'function gsc_google_api_resolve') && str_contains($gscReportDns, "gsc_google_api_resolve('oauth2.googleapis.com')") && str_contains($gscReportDns, "gsc_google_api_resolve('searchconsole.googleapis.com')") && str_contains($gscReportDns, 'CURLOPT_RESOLVE=>$resolve') && str_contains($gscReportDns, 'CURLOPT_RESOLVE=>$tokenResolve'));
$check('Search Console site URL resolver must reject IPv4-mapped IPv6 literals and DNS answers', substr_count($gscReportDns, 'inet_pton(') >= 3 && str_contains($gscReportDns, 'gsc_safe_site_resolve'));
$check('Google Analytics token, API and batch requests must use exact-host DNS pinning', str_contains($ga4ReportDns, 'function ga_google_api_resolve') && str_contains($ga4ReportDns, "ga_google_api_resolve('oauth2.googleapis.com')") && str_contains($ga4ReportDns, 'CURLOPT_RESOLVE=>$resolve') && str_contains($ga4ReportDns, 'CURLOPT_RESOLVE=>$tokenResolve'));
$check('Google Analytics site resolver must reject IPv4-mapped IPv6 DNS answers', substr_count($ga4ReportDns, 'inet_pton(') >= 2 && str_contains($ga4ReportDns, 'ga_safe_page_resolve'));
$check('GA4 single Google API requests must resolve the parsed exact host before cURL and pin the approved IPs', str_contains($ga4ReportDns, "$"."resolve=ga_google_api_resolve((string)$"."parts['host'])") && str_contains($ga4ReportDns, 'CURLOPT_RESOLVE=>$resolve') && strpos($ga4ReportDns, "$"."resolve=ga_google_api_resolve((string)$"."parts['host'])") < strpos($ga4ReportDns, "$"."ch=curl_init($"."url)"));
$check('GA4 site resolver must compare real IPv4-mapped IPv6 bytes, not escaped backslash text', str_contains($ga4ReportDns, 'str_repeat("\\0",10)."\\xff\\xff"'));
$check('Google Trends DNS validation must reject IPv4-mapped IPv6 before pinning', str_contains($googleTrendsDns, 'inet_pton($ip)') && str_contains($googleTrendsDns, 'CURLOPT_RESOLVE=>$resolve'));

$instagramConnector = $read('modules/instagram_connect/index.php');
$check('Instagram connector DNS resolver must reject trailing-dot hosts and IPv4-mapped IPv6 answers', str_contains($instagramConnector, '$rawHost !== $host') && str_contains($instagramConnector, 'inet_pton($ip)') && str_contains($instagramConnector, 'str_repeat("\\0", 10)') && str_contains($instagramConnector, 'FILTER_FLAG_IPV6') && str_contains($instagramConnector, 'CURLOPT_RESOLVE'));
$linkedPublishDns = $read('modules/instagram_connect/publish_linked.php');
$check('Linked Instagram WordPress and Chirpie DNS must reject IPv4-mapped IPv6 and enforce address-family checks', str_contains($linkedPublishDns, 'function linked_public_ip_is_safe') && str_contains($linkedPublishDns, 'inet_pton($ip)') && str_contains($linkedPublishDns, 'str_repeat("\\0", 10) . "\\xff\\xff"') && substr_count($linkedPublishDns, 'linked_public_ip_is_safe($ip)') === 2);

$messengerPublish = $read('modules/wordpress_publishing/publish_messengers.php');
$check('Messenger outbound HTTP wrapper must validate and DNS-pin every provider and media request', str_contains($messengerPublish, '$validatedResolve = messenger_public_url_resolve($url)') && str_contains($messengerPublish, 'if ($validatedResolve !== []) $options[CURLOPT_RESOLVE] = $validatedResolve;') && str_contains($messengerPublish, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($messengerPublish, 'messenger_public_ip_is_safe'));if ($failures) {
    fwrite(STDERR, "Security regression checks failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "Security regression checks passed.\n";

$check('GSC sitemap response size must be bounded', str_contains($gsc, 'CURLOPT_MAXFILESIZE') && str_contains($gsc, 'gzdecode($xml, 10485760)'));

$check('GSC sitemap downloads must enforce a streaming 10 MB response cap', str_contains($gsc, '$maxSitemapBytes=10*1024*1024') && str_contains($gsc, 'strlen($xml)+$length>$maxSitemapBytes') && str_contains($gsc, 'CURLOPT_WRITEFUNCTION'));
$check('GSC page-title fetches must enforce independent streaming 1 MB response caps', str_contains($gsc, '$maxResponseBytes=1048576') && str_contains($gsc, '$buffers[$url]') && str_contains($gsc, 'strlen($buffers[$url])+$length>$maxResponseBytes') && str_contains($gsc, 'CURLOPT_WRITEFUNCTION'));


$check('GSC OAuth token refresh must enforce HTTPS, TLS, no redirects and a streaming 1 MB cap', str_contains($gsc, 'oauth2.googleapis.com/token') && str_contains($gsc, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($gsc, 'CURLOPT_SSL_VERIFYPEER=>true') && str_contains($gsc, 'CURLOPT_SSL_VERIFYHOST=>2') && str_contains($gsc, '$maxTokenResponseBytes=1048576') && str_contains($gsc, 'CURLOPT_WRITEFUNCTION'));
$check('GSC single API requests must enforce HTTPS, TLS and a streaming 5 MB cap', str_contains($gsc, 'function gsc_api(') && str_contains($gsc, '$maxResponseBytes=5*1024*1024') && str_contains($gsc, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS') && str_contains($gsc, 'CURLOPT_WRITEFUNCTION') && str_contains($gsc, 'CURLOPT_RETURNTRANSFER=>false'));
$check('GSC multi API requests must use independent bounded streaming response buffers', str_contains($gsc, 'function gsc_api_multi(') && str_contains($gsc, '$buffers[$index]=') && str_contains($gsc, 'strlen($buffers[$index])+$length>$maxResponseBytes') && str_contains($gsc, 'CURLOPT_WRITEFUNCTION'));
$check('GSC URL inspection batches must enforce HTTPS, TLS and a streaming 2 MB per-response cap', str_contains($gsc, 'function gsc_inspect_many(') && str_contains($gsc, '$maxResponseBytes=2*1024*1024') && str_contains($gsc, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS') && str_contains($gsc, 'CURLOPT_WRITEFUNCTION') && str_contains($gsc, 'strlen($buffers[$index])+$length>$maxResponseBytes'));


$ga4 = $read('ga4-report.php');
$check('GA4 page-title fetches must validate and pin same-origin public IPv4/IPv6 DNS', str_contains($ga4, 'ga_safe_page_resolve') && str_contains($ga4, 'ga_normalize_host') && str_contains($ga4, 'DNS_A|DNS_AAAA') && str_contains($ga4, '$record[\'ipv6\']') && str_contains($ga4, "'['.\$ip.']'"));
$check('GA4 page-title fetches must pin DNS and disable redirects', str_contains($ga4, 'CURLOPT_RESOLVE') && str_contains($ga4, 'CURLOPT_FOLLOWLOCATION=>false'));
$check('GA4 page-title DNS pinning must reject trailing-dot URL and configured hosts before normalization', str_contains($ga4, '$rawHost!==rtrim($rawHost,\'.\')') && str_contains($ga4, '$rawExpectedHost!==rtrim($rawExpectedHost,\'.\')') && str_contains($ga4, '$rawBaseHost!==rtrim($rawBaseHost,\'.\')'));
$check('GA4 page-title fetches must enforce streaming response cap, TLS and redirect controls', str_contains($ga4, 'CURLOPT_MAXFILESIZE=>$maxResponseBytes') && str_contains($ga4, 'CURLOPT_WRITEFUNCTION') && str_contains($ga4, '$buffers[$path]') && str_contains($ga4, 'CURLOPT_SSL_VERIFYPEER=>true') && str_contains($ga4, 'CURLOPT_SSL_VERIFYHOST=>2') && str_contains($ga4, 'CURLOPT_FOLLOWLOCATION=>false') && !str_contains($ga4, 'CURLOPT_RETURNTRANSFER=>true'));

$taxonomy = $read('modules/wordpress_publishing/services/TaxonomyAssigner.php');
$check('Taxonomy WordPress origin must be validated before requests', str_contains($taxonomy, 'validateWordPressOrigin'));
$check('WordPress origin validation must reject trailing-dot hostnames before DNS pinning', substr_count($publisher, 'نام دامنه وردپرس با نقطه پایانی مجاز نیست') >= 2 && substr_count($taxonomy, 'نام دامنه وردپرس با نقطه پایانی مجاز نیست') >= 2 && str_contains($publisher, '$rawBaseHost !== rtrim($rawBaseHost,') && str_contains($taxonomy, '$rawBaseHost !== rtrim($rawBaseHost,'));
$check('Taxonomy REST requests must pin validated DNS and disable redirects', str_contains($taxonomy, 'resolveWordPressOrigin') && str_contains($taxonomy, 'CURLOPT_RESOLVE') && str_contains($taxonomy, 'CURLOPT_FOLLOWLOCATION => false'));
$check('Taxonomy REST responses must be streaming-bounded and TLS-verified', str_contains($taxonomy, '$maxResponseBytes = 8 * 1024 * 1024') && str_contains($taxonomy, 'CURLOPT_RETURNTRANSFER => false') && str_contains($taxonomy, 'CURLOPT_WRITEFUNCTION') && str_contains($taxonomy, 'strlen($responseBody) + $length > $maxResponseBytes') && str_contains($taxonomy, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($taxonomy, 'CURLOPT_SSL_VERIFYHOST => 2'));

$messengers = $read('modules/wordpress_publishing/publish_messengers.php');
$check('Article publishing and taxonomy requests must require an explicit development opt-in for loopback WordPress URLs', substr_count($publisher, "getenv('KAVEH_ALLOW_LOCAL_WORDPRESS') !== '1'") >= 2 && substr_count($taxonomy, "getenv('KAVEH_ALLOW_LOCAL_WORDPRESS') !== '1'") >= 2);
$check('Localhost DNS must be pinned to loopback addresses for article publishing and taxonomy requests', str_contains($publisher, "'localhost:' . \$port . ':127.0.0.1'") && str_contains($publisher, "'localhost:' . \$port . ':[::1]'") && str_contains($taxonomy, "'localhost:' . \$port . ':127.0.0.1'") && str_contains($taxonomy, "'localhost:' . \$port . ':[::1]'"));
$linkedInstagramEndpoint = $read('modules/instagram_connect/publish_linked.php');
$check('Linked Instagram requests must gate local WordPress targets and pin localhost to loopback', str_contains($linkedInstagramEndpoint, "getenv('KAVEH_ALLOW_LOCAL_WORDPRESS') !== '1'") && str_contains($linkedInstagramEndpoint, "'localhost:' . \$port . ':127.0.0.1'") && str_contains($linkedInstagramEndpoint, "'localhost:' . \$port . ':[::1]'"));
$check('WordPress endpoints must reject localhost subdomains', !str_contains($publisher, "str_ends_with(\$host, '.localhost')") && !str_contains($taxonomy, "str_ends_with(\$host, '.localhost')") && str_contains($messengers, '.localhost'));
$check('Messenger bot tokens must be encoded as individual URL path segments', substr_count($messengers, 'rawurlencode($token)') >= 3);
$check('Messenger API responses must be streamed with bounded bytes, HTTPS defaults, TLS and no redirects', str_contains($messengers, 'function messenger_publish_curl') && str_contains($messengers, 'CURLOPT_RETURNTRANSFER => false') && str_contains($messengers, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($messengers, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($messengers, 'CURLOPT_SSL_VERIFYHOST => 2') && str_contains($messengers, 'CURLOPT_WRITEFUNCTION') && str_contains($messengers, '16 * 1024 * 1024'));
$check('Messenger image and upload URLs must be DNS-validated and pinned', str_contains($messengers, 'messenger_public_url_resolve') && str_contains($messengers, 'CURLOPT_RESOLVE'));
$check('Messenger outbound image and upload URL resolver must reject trailing-dot hostnames before DNS lookup and pinning', str_contains($messengers, '$host !== rtrim($host, \'.\')') && strpos($messengers, '$host !== rtrim($host,') < strpos($messengers, 'dns_get_record($host, DNS_A | DNS_AAAA)'));
$check('Messenger image download must not follow redirects', (bool)preg_match('/CURLOPT_FOLLOWLOCATION\\s*=>\\s*false/', $messengers));
$check('Messenger publishing must reject non-scalar and oversized form fields before URL handling', str_contains($messengers, '!is_string($titleInput) || !is_string($articleUrlInput) || !is_string($imageUrlInput)') && str_contains($messengers, 'strlen($articleUrl) > 2048 || strlen($imageUrl) > 2048'));
$check('Messenger image downloads must enforce pixel dimensions and private temporary-file permissions', str_contains($messengers, '$imageWidth > 6000 || $imageHeight > 6000 || $imageWidth * $imageHeight > 25000000') && str_contains($messengers, '$writtenBytes !== strlen($download[\'raw\'])') && str_contains($messengers, '!@chmod($tmp, 0600)'));
$check('Messenger image download must be size-limited and MIME-checked', str_contains($messengers, 'CURLOPT_MAXFILESIZE') && str_contains($messengers, 'getimagesizefromstring'));
$check('Rubika upload URL must be HTTPS-only', str_contains($messengers, 'CURLOPT_PROTOCOLS => CURLPROTO_HTTPS'));


$instagramConnectIndex = $read('modules/instagram_connect/index.php');
$check('Instagram settings must use centralized tenant key protection instead of best-effort .htaccess writes', str_contains($instagramConnectIndex, 'tenant_settings_key($userId)') && !str_contains($instagramConnectIndex, 'file_put_contents($denyFile'));
$check('Instagram connection tests and Chirpie calls must use a strict HTTPS host allowlist', str_contains($instagramConnectIndex, 'function ig_connect_json_request') && str_contains($instagramConnectIndex, 'tapi.bale.ai') && str_contains($instagramConnectIndex, 'botapi.rubika.ir') && str_contains($instagramConnectIndex, 'api.telegram.org') && str_contains($instagramConnectIndex, 'kavehai.lexounwp.workers.dev') && str_contains($instagramConnectIndex, 'chirpie.ai') && str_contains($instagramConnectIndex, 'CURLPROTO_HTTPS'));
$check('Instagram connection tests and Chirpie calls must disable redirects, verify TLS and stream-cap responses', str_contains($instagramConnectIndex, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($instagramConnectIndex, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($instagramConnectIndex, 'CURLOPT_SSL_VERIFYHOST => 2') && str_contains($instagramConnectIndex, 'CURLOPT_WRITEFUNCTION') && str_contains($instagramConnectIndex, 'CURLOPT_MAXFILESIZE => $maxResponseBytes'));
$check('Messaging bot tokens must have bounded lengths and Telegram tokens must be path-encoded', str_contains($instagramConnectIndex, "strlen(\$baleToken) > 4096") && str_contains($instagramConnectIndex, "strlen(\$rubikaToken) > 4096") && str_contains($instagramConnectIndex, "strlen(\$personalTelegramToken) > 4096") && str_contains($instagramConnectIndex, "rawurlencode(\$personalTelegramToken)"));
$check('Chirpie account requests must use the shared bounded outbound helper', str_contains($instagramConnectIndex, "ig_connect_json_request('https://chirpie.ai/api/v1'") && str_contains($instagramConnectIndex, '2 * 1024 * 1024'));
$linkedInstagram = $read('modules/instagram_connect/publish_linked.php');
$check('Linked Instagram WordPress requests must match the configured tenant origin', str_contains($linkedInstagram, 'مقصد درخواست با اتصال وردپرس ذخیره‌شده مطابقت ندارد') && str_contains($linkedInstagram, 'tenant_setting_get'));
$check('Linked Instagram requests must pin public DNS, disable redirects, and stream-cap responses', str_contains($linkedInstagram, 'CURLOPT_RESOLVE') && str_contains($linkedInstagram, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($linkedInstagram, 'CURLOPT_WRITEFUNCTION') && str_contains($linkedInstagram, '$maxResponseBytes') && str_contains($linkedInstagram, 'CURLOPT_MAXFILESIZE => $maxResponseBytes'));
$check('Linked Instagram external service requests must use HTTPS', str_contains($linkedInstagram, 'اتصال Chirpie فقط از HTTPS/443 مجاز است'));
$check('Linked Instagram publishing must verify the article belongs to the authenticated tenant and configured site before external publication', str_contains($linkedInstagram, 'SELECT post_id FROM content_topic_queue WHERE user_id = :user_id AND site_key = :site_key AND post_id = :post_id') && strpos($linkedInstagram, '$ownership->fetchColumn()') < strpos($linkedInstagram, "'https://chirpie.ai/api/v1/posts'"));

$externalResearch = $read('modules/wordpress_publishing/services/ExternalLinkResearch.php');
$check('External link research must disable redirects and restrict outbound protocol to HTTPS', str_contains($externalResearch, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($externalResearch, 'CURLOPT_PROTOCOLS => CURLPROTO_HTTPS'));
$check('External link research must verify TLS and enforce a streaming response cap before buffering', str_contains($externalResearch, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($externalResearch, 'CURLOPT_SSL_VERIFYHOST => 2') && str_contains($externalResearch, 'CURLOPT_MAXFILESIZE => $maxResponseBytes') && str_contains($externalResearch, 'CURLOPT_RETURNTRANSFER => false') && str_contains($externalResearch, 'CURLOPT_WRITEFUNCTION') && str_contains($externalResearch, 'strlen($body) + $length > $maxResponseBytes') && str_contains($externalResearch, '$ok !== true'));
$check('External link research must allowlist provider hosts and pin public DNS', str_contains($externalResearch, "['html.duckduckgo.com', 'fa.wikipedia.org', 'en.wikipedia.org']") && str_contains($externalResearch, 'dns_get_record') && str_contains($externalResearch, 'CURLOPT_RESOLVE') && str_contains($externalResearch, 'FILTER_FLAG_NO_PRIV_RANGE'));
$check('External link research must reject trailing-dot hostnames before DNS pinning', str_contains($externalResearch, '$rawHost !== rtrim($rawHost,') && str_contains($externalResearch, 'if ($rawHost !== rtrim($rawHost, \'.\')) return \'\';'));
$check('Linked Instagram WordPress requests must reject trailing-dot configured and target hostnames', str_contains($linkedInstagramEndpoint, '$rawHost !== rtrim($rawHost,') && str_contains($linkedInstagramEndpoint, '$configuredRawHost !== rtrim($configuredRawHost,'));
$instagramImageEndpoint = $read('modules/instagram_connect/generate_image.php');
$check('Instagram image source and connected WordPress hosts must reject trailing dots before DNS pinning', str_contains($instagramImageEndpoint, '$host !== rtrim($host,') && str_contains($instagramImageEndpoint, '$siteHost !== rtrim($siteHost,'));

$trends = $read('google-trends.php');
$check('Google Trends requests must not follow redirects', (bool)preg_match('/CURLOPT_FOLLOWLOCATION\\s*=>\\s*false/', $trends));
$check('Google Trends responses must be stream-capped before buffering', str_contains($trends, 'CURLOPT_MAXFILESIZE=>$maxResponseBytes') && str_contains($trends, 'CURLOPT_RETURNTRANSFER=>false') && str_contains($trends, 'CURLOPT_WRITEFUNCTION') && str_contains($trends, 'strlen($body)+$length>$maxResponseBytes') && str_contains($trends, '$ok!==true'));
$check('Google Trends requests must validate the fixed HTTPS host and pin public IPv4/IPv6 DNS', str_contains($trends, 'trends.google.com') && str_contains($trends, 'dns_get_record') && str_contains($trends, 'CURLOPT_RESOLVE') && str_contains($trends, 'FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE'));
$check('Google Trends requests must be HTTPS-only with TLS verification', str_contains($trends, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS') && str_contains($trends, 'CURLOPT_SSL_VERIFYPEER=>true') && str_contains($trends, 'CURLOPT_SSL_VERIFYHOST=>2'));
$check('Google Trends cookie file permissions must be restricted', str_contains($trends, 'chmod($cookieFile,0600)'));

$instagramImageCurlEndpoint = $read('modules/instagram_connect/generate_image.php');
$legacyImageCurlEndpoint = $read('modules/wordpress_credentials/generate_image.php');
$check('Instagram image requests must enforce a streaming response size limit', str_contains($instagramImageCurlEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($instagramImageCurlEndpoint, '$maxResponseBytes') && str_contains($instagramImageCurlEndpoint, 'CURLPROTO_HTTPS'));
$check('Legacy image generation requests must enforce a streaming response size limit', str_contains($legacyImageCurlEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($legacyImageCurlEndpoint, '$maxResponseBytes') && str_contains($legacyImageCurlEndpoint, 'CURLPROTO_HTTPS'));

$instagramCaptionEndpoint = $read('modules/instagram_connect/generate_caption.php');
$legacyCaptionEndpoint = $read('modules/wordpress_credentials/generate_caption.php');
$instagramImageEndpoint = $read('modules/instagram_connect/generate_image.php');
$linkedInstagramEndpoint = $read('modules/instagram_connect/publish_linked.php');
$check('Linked Instagram publishing must enforce a streaming response byte limit', str_contains($linkedInstagramEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($linkedInstagramEndpoint, '$maxResponseBytes') && str_contains($linkedInstagramEndpoint, 'CURLPROTO_HTTP | CURLPROTO_HTTPS'));

$check('Instagram caption endpoint must use the canonical tenant site key', str_contains($instagramCaptionEndpoint, 'tenant_site_key(') && !str_contains($instagramCaptionEndpoint, 'hash('));
$check('Legacy caption endpoint must use the canonical tenant site key', str_contains($legacyCaptionEndpoint, 'tenant_site_key(') && !str_contains($legacyCaptionEndpoint, 'hash('));
$check('Instagram image endpoint must use tenant-encrypted Chirpie credentials', str_contains($instagramImageEndpoint, 'tenant_setting_get') && str_contains($instagramImageEndpoint, 'chirpie_api_key') && !str_contains($instagramImageEndpoint, 'ig_image_chirpie_key'));
$check('Instagram publishing history must use the canonical tenant site key', str_contains($linkedInstagramEndpoint, 'tenant_site_key(') && !str_contains($linkedInstagramEndpoint, 'hash('));

$legacyImageEndpoint = $read('modules/wordpress_credentials/generate_image.php');
$check('Legacy WordPress image endpoint must use the canonical tenant site identity', str_contains($legacyImageEndpoint, 'tenant_site_key(') && !str_contains($legacyImageEndpoint, 'hash('));
$check('Legacy WordPress image endpoint must read the tenant-encrypted Chirpie credential', str_contains($legacyImageEndpoint, 'tenant_setting_get') && str_contains($legacyImageEndpoint, 'chirpie_api_key') && !str_contains($legacyImageEndpoint, 'ig_image_chirpie_key'));
$check('Legacy WordPress image endpoint must validate generated image dimensions and bound binary size before GD decoding', str_contains($legacyImageEndpoint, 'strlen($binary) > 25 * 1024 * 1024') && str_contains($legacyImageEndpoint, 'getimagesizefromstring($binary)') && str_contains($legacyImageEndpoint, '$imageInfo[0] > 6000') && str_contains($legacyImageEndpoint, '$imageInfo[1] > 6000') && str_contains($legacyImageEndpoint, '25000000'));
$check('Legacy WordPress image endpoint must validate the final JPEG size without reading the whole file into memory', str_contains($legacyImageEndpoint, 'filesize($temp)') && str_contains($legacyImageEndpoint, '4 * 1024 * 1024') && !str_contains($legacyImageEndpoint, 'file_get_contents($temp)'));

$check('Legacy WordPress image endpoint must restrict outbound requests to official OpenAI and Chirpie hosts', str_contains($legacyImageEndpoint, "['api.openai.com', 'chirpie.ai']") && str_contains($legacyImageEndpoint, 'parse_url($url)') && str_contains($legacyImageEndpoint, 'isset($parts'));
$check('Legacy WordPress image endpoint outbound requests must be HTTPS-only', str_contains($legacyImageEndpoint, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS'));

$instagramImage = $read('modules/instagram_connect/generate_image.php');
$check('Instagram image source must not follow redirects', (bool)preg_match('/CURLOPT_FOLLOWLOCATION\s*=>\s*false/', $instagramImage));
$check('Instagram image source DNS pinning must support public IPv4 and IPv6 without forcing IPv4', str_contains($instagramImage, 'DNS_A | DNS_AAAA') && str_contains($instagramImage, 'ipv6') && str_contains($instagramImage, 'CURLOPT_RESOLVE') && !str_contains($instagramImage, 'CURLOPT_IPRESOLVE'));
$check('Instagram image source must use DNS validation and pinning', str_contains($instagramImage, 'CURLOPT_RESOLVE') && str_contains($instagramImage, 'dns_get_record'));
$check('Instagram image source must restrict to public addresses', str_contains($instagramImage, 'FILTER_FLAG_NO_PRIV_RANGE') && str_contains($instagramImage, 'FILTER_FLAG_NO_RES_RANGE'));

foreach ([
    'modules/instagram_connect/generate_caption.php',
    'modules/wordpress_credentials/generate_caption.php',
    'modules/wordpress_credentials/generate_image.php',
] as $endpoint) {
    $source = $read($endpoint);
    $check($endpoint . ' must authenticate the current user', str_contains($source, 'auth_current_user'));
    $check($endpoint . ' must reject admin role', str_contains($source, 'admin'));
}


$documentReader = $read('modules/knowledge_base/services/KnowledgeDocumentReader.php');

$check('Office document extraction must verify package parts against the declared extension', str_contains($documentReader, "'[Content_Types].xml'") && str_contains($documentReader, "'word/document.xml'") && str_contains($documentReader, "'xl/workbook.xml'") && str_contains($documentReader, "'ppt/presentation.xml'") && str_contains($documentReader, '$missingParts = array_values'));
$check('Office document XML must be streamed with actual decompressed byte caps', str_contains($documentReader, '$zip->getStream($name)') && str_contains($documentReader, 'stream_get_contents($xmlStream, 2 * 1024 * 1024 + 1)') && str_contains($documentReader, 'strlen($xml) > 2 * 1024 * 1024') && !str_contains($documentReader, '$zip->getFromIndex($i)'));

$check('Text and PDF source reads must use bounded regular-file handles with inode revalidation', str_contains($documentReader, 'function readSourceFile(string $path, int $maxBytes)') && str_contains($documentReader, 'lstat($path)') && str_contains($documentReader, 'fstat($handle)') && str_contains($documentReader, 'stream_get_contents($handle, $maxBytes + 1)') && str_contains($documentReader, 'self::readSourceFile($path, 10 * 1024 * 1024)') && !str_contains($documentReader, '$binary = file_get_contents($path)'));
$check('Text document extraction must reject embedded NUL bytes', str_contains($documentReader, 'strpos($text, "\\0") !== false'));
$check('Knowledge document extraction must reject oversized source files', str_contains($documentReader, 'filesize($path)') && str_contains($documentReader, '10 * 1024 * 1024'));
$check('Office document extraction must bound archive entries and expanded XML size', str_contains($documentReader, '$zip->numFiles > 250') && str_contains($documentReader, '2 * 1024 * 1024') && str_contains($documentReader, '8 * 1024 * 1024'));
$check('Office document extraction must reject duplicate or empty ZIP entry names', str_contains($documentReader, '$seenZipEntries = []') && str_contains($documentReader, '$name === \'\' || isset($seenZipEntries[$name])') && str_contains($documentReader, 'نام اجزای فایل Office خالی یا تکراری است.'));

$check('PDF stream decompression must have an explicit output limit', str_contains($documentReader, 'gzuncompress($stream, 2 * 1024 * 1024)') && str_contains($documentReader, '$streamBytes > 2 * 1024 * 1024') && str_contains($documentReader, '$totalPdfStreamBytes > 8 * 1024 * 1024'));


$check('Linked Instagram Chirpie requests must validate and pin public DNS addresses', str_contains($linkedInstagram, 'دامنه Chirpie به IP خصوصی یا رزروشده متصل است') && str_contains($linkedInstagram, 'IP عمومی دامنه Chirpie قابل تأیید نیست') && str_contains($linkedInstagram, '$resolve[] = $host'));


$ga4ReportEndpoint = $read('ga4-report.php');
$check('GA4 OAuth token refresh must enforce HTTPS, TLS, redirect and streaming response cap', str_contains($ga4ReportEndpoint, 'oauth2.googleapis.com/token') && str_contains($ga4ReportEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($ga4ReportEndpoint, '$maxResponseBytes=1048576') && str_contains($ga4ReportEndpoint, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($ga4ReportEndpoint, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS'));
$check('GA4 Google API requests must enforce HTTPS, TLS, redirect and bounded streaming responses', str_contains($ga4ReportEndpoint, 'function ga_api(') && str_contains($ga4ReportEndpoint, 'function ga_api_multi(') && str_contains($ga4ReportEndpoint, '$maxResponseBytes=5*1024*1024') && str_contains($ga4ReportEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($ga4ReportEndpoint, 'CURLOPT_SSL_VERIFYHOST=>2') && str_contains($ga4ReportEndpoint, 'CURLOPT_FOLLOWLOCATION=>false'));
$check('GA4 concurrent API calls must maintain isolated response buffers', str_contains($ga4ReportEndpoint, '$buffers[$index]') && str_contains($ga4ReportEndpoint, 'use(&$buffers,$index,$maxResponseBytes)'));


$knowledgeDocumentsEndpoint = $read('modules/knowledge_base/documents.php');

$check('Knowledge document directories must match the canonical current-user upload path and reject symlinks', str_contains($knowledgeDocumentsEndpoint, 'foreach ([$uploadsRoot, $userRoot, $knowledgeRoot, $directory] as $candidateDirectory)') && str_contains($knowledgeDocumentsEndpoint, '$realUserRoot !== $realUploadsRoot . DIRECTORY_SEPARATOR . $userKey') && str_contains($knowledgeDocumentsEndpoint, '$realDirectory !== $realKnowledgeRoot . DIRECTORY_SEPARATOR . $siteKey'));
$check('Knowledge document manifests must reject symlinks and non-regular files before reading', str_contains($knowledgeDocumentsEndpoint, 'if (is_link($path)) throw new RuntimeException') && str_contains($knowledgeDocumentsEndpoint, 'if (!file_exists($path)) return [];') && str_contains($knowledgeDocumentsEndpoint, 'if (!is_file($path)) throw new RuntimeException') && str_contains($knowledgeDocumentsEndpoint, 'lstat($path)') && str_contains($knowledgeDocumentsEndpoint, 'fstat($handle)'));
$check('Knowledge document lock inode must be revalidated after flock', strpos($knowledgeDocumentsEndpoint, '$pathStat = @lstat($path);', strpos($knowledgeDocumentsEndpoint, 'if (!flock($handle, $operation))')) > strpos($knowledgeDocumentsEndpoint, 'if (!flock($handle, $operation))') && str_contains($knowledgeDocumentsEndpoint, 'فایل قفل اسناد پس از قفل‌گذاری تغییر کرده است'));
$check('Knowledge document storage must deny direct web access before manifest operations', str_contains($knowledgeDocumentsEndpoint, "'.htaccess'") && str_contains($knowledgeDocumentsEndpoint, 'Require all denied') && str_contains($knowledgeDocumentsEndpoint, 'is_link($accessFile)') && str_contains($knowledgeDocumentsEndpoint, 'دسترسی مستقیم به پوشه اسناد مسدود نشده است') && strpos($knowledgeDocumentsEndpoint, 'دسترسی مستقیم به پوشه اسناد مسدود نشده است') < strpos($knowledgeDocumentsEndpoint, "=== 'GET'"));


$knowledgeImagesEndpoint = $read('modules/knowledge_base/images.php');

$check('Knowledge image tenant directories must reject symlinks and match the canonical user/site path', str_contains($knowledgeImagesEndpoint, 'foreach ([$uploadsRoot, $userRoot] as $candidateDirectory)') && str_contains($knowledgeImagesEndpoint, '$realUserRoot !== $realUploadsRoot . DIRECTORY_SEPARATOR . $userKey') && str_contains($knowledgeImagesEndpoint, '$realSiteRoot !== $realSitesRoot . DIRECTORY_SEPARATOR . $siteKey') && str_contains($knowledgeImagesEndpoint, '$realDirectory !== $realSiteRoot . DIRECTORY_SEPARATOR .'));
$check('Knowledge image migration locks must use the validated lock helper', str_contains($knowledgeImagesEndpoint, 'knowledge_image_open_lock($migrationLockPath, LOCK_EX)') && !str_contains($knowledgeImagesEndpoint, '$migrationLock = @fopen($migrationLockPath'));
$check('Knowledge image manifest reads and writes must reject symlinks and validate inode identity', str_contains($knowledgeImagesEndpoint, 'if (is_link($path)) throw new RuntimeException') && str_contains($knowledgeImagesEndpoint, 'if (!file_exists($path)) return [];') && str_contains($knowledgeImagesEndpoint, 'lstat($path)') && str_contains($knowledgeImagesEndpoint, 'fstat($handle)') && str_contains($knowledgeImagesEndpoint, 'فهرست تصاویر پس از قفل‌گذاری تغییر کرده است'));
$check('Knowledge image storage must fail closed if direct web access protection is missing', str_contains($knowledgeImagesEndpoint, '$imageAccessFile') && str_contains($knowledgeImagesEndpoint, 'Require all denied') && str_contains($knowledgeImagesEndpoint, 'is_link($imageAccessFile)') && str_contains($knowledgeImagesEndpoint, 'دسترسی مستقیم به پوشه تصاویر مسدود نشده است'));


$check('Knowledge image access protection must execute before GET image data is returned', strpos($knowledgeImagesEndpoint, '$imageAccessFile') !== false && strpos($knowledgeImagesEndpoint, '$imageAccessFile') < strpos($knowledgeImagesEndpoint, "if (\$method === 'GET')"));
$check('Knowledge image and document Apache rules must contain real newline escapes', str_contains($knowledgeImagesEndpoint, 'Options -Indexes\\nRequire all denied') && str_contains($knowledgeDocumentsEndpoint, 'Options -Indexes\\nRequire all denied') && !str_contains($knowledgeImagesEndpoint, 'Options -Indexes\\\\nRequire all denied') && !str_contains($knowledgeDocumentsEndpoint, 'Options -Indexes\\\\nRequire all denied'));


$check('Knowledge document endpoint must not expose internal exception details in HTTP 500 responses', str_contains($knowledgeDocumentsEndpoint, "error_log('[Knowledge base][' . \$errorId . ']") && str_contains($knowledgeDocumentsEndpoint, 'شناسه پیگیری:') && !str_contains($knowledgeDocumentsEndpoint, "knowledge_json(500, ['success' => false, 'message' => 'خطای پایگاه دانش: ' . \$e->getMessage()])"));

$check('Knowledge document manifest locks must reject symlinks and match the opened inode', str_contains($knowledgeDocumentsEndpoint, 'function knowledge_document_open_lock') && str_contains($knowledgeDocumentsEndpoint, 'lstat($path)') && str_contains($knowledgeDocumentsEndpoint, 'fstat($handle)') && str_contains($knowledgeDocumentsEndpoint, "['ino']") && str_contains($knowledgeDocumentsEndpoint, "['dev']"));
$check('Knowledge image manifest locks must reject symlinks and match the opened inode', str_contains($knowledgeImagesEndpoint, 'function knowledge_image_open_lock') && str_contains($knowledgeImagesEndpoint, 'lstat($path)') && str_contains($knowledgeImagesEndpoint, 'fstat($handle)') && str_contains($knowledgeImagesEndpoint, "['ino']") && str_contains($knowledgeImagesEndpoint, "['dev']"));
$check('Knowledge image uploads must revalidate normalized WebP files under the tenant root before processing', strpos($knowledgeImagesEndpoint, '$safeDestination = knowledge_image_safe_file($directory, $id . \'.webp\', $userRoot);') < strpos($knowledgeImagesEndpoint, 'hash_file(\'sha256\', $dest)') && str_contains($knowledgeImagesEndpoint, 'if ($safeDestination === null)'));
$check('Knowledge image uploads must bound stored count, total bytes and per-request input bytes', str_contains($knowledgeImagesEndpoint, '$maxStoredImages = 100') && str_contains($knowledgeImagesEndpoint, '$maxStoredImageBytes = 40 * 1024 * 1024') && str_contains($knowledgeImagesEndpoint, '$maxBatchInputBytes = 100 * 1024 * 1024') && str_contains($knowledgeImagesEndpoint, '$existingStoredImageBytes + $newStoredImageBytes + $storedImageSize > $maxStoredImageBytes'));
$check('Knowledge image uploads must verify MIME independently and match image metadata before GD decoding', str_contains($knowledgeImagesEndpoint, 'new finfo(FILEINFO_MIME_TYPE)') && str_contains($knowledgeImagesEndpoint, '->file($tmp)') && str_contains($knowledgeImagesEndpoint, '$detectedMime') && str_contains($knowledgeImagesEndpoint, "['mime'] ?? ''") && str_contains($knowledgeImagesEndpoint, '$detectedMime;'));
$check('Knowledge image uploads must cap decoded pixel count and dimensions before GD allocation', str_contains($knowledgeImagesEndpoint, '(int)$info[0] > 8000') && str_contains($knowledgeImagesEndpoint, '(int)$info[1] > 8000') && str_contains($knowledgeImagesEndpoint, '((int)$info[0] * (int)$info[1]) > 16000000') && strpos($knowledgeImagesEndpoint, 'getimagesize($tmp)') < strpos($knowledgeImagesEndpoint, 'imagecreatefromjpeg($tmp)'));


$check('Knowledge image GET responses must bound image count and aggregate raw bytes', str_contains($knowledgeImagesEndpoint, '$maxImageCount = 100') && str_contains($knowledgeImagesEndpoint, '$maxImageBytes = 20 * 1024 * 1024') && str_contains($knowledgeImagesEndpoint, '$totalImageBytes + $size > $maxImageBytes') && str_contains($knowledgeImagesEndpoint, 'strlen($bytes) !== $size'));
$check('Knowledge image endpoint must not expose internal exception details in HTTP 500 responses', str_contains($knowledgeImagesEndpoint, "error_log('[WordPress user image knowledge][' . \$errorId . ']") && str_contains($knowledgeImagesEndpoint, 'شناسه پیگیری:') && !str_contains($knowledgeImagesEndpoint, "knowledge_image_json(500,['success'=>false,'message'=>'خطای پایگاه دانش تصویری: '.\$e->getMessage()])"));


$knowledgeProcessingStore = $read('app/KnowledgeProcessingStore.php');
$check('Knowledge document deletion must remove cached extracted text for the exact tenant and source hash', str_contains($knowledgeProcessingStore, 'public static function deleteSource(PDO $pdo, int $userId, string $siteKey, string $processKey, string $sourceHash)') && str_contains($knowledgeProcessingStore, 'DELETE FROM knowledge_processing_history WHERE user_id=:uid AND site_key=:site AND process_key=:process AND source_hash=:hash') && str_contains($knowledgeDocumentsEndpoint, "KnowledgeProcessingStore::fingerprint(['sha256' => \$sourceHash, 'type' => \$sourceType])") && str_contains($knowledgeDocumentsEndpoint, "KnowledgeProcessingStore::deleteSource(\$pdo, \$userId, \$siteKey, 'document_text', \$processingHash)") && strpos($knowledgeDocumentsEndpoint, 'KnowledgeProcessingStore::deleteSource($pdo, $userId, $siteKey') < strpos($knowledgeDocumentsEndpoint, 'knowledge_save_manifest($manifestPath, $manifest)'));

$knowledgeReader = $read('modules/knowledge_base/services/KnowledgeDocumentReader.php');
$check('Knowledge PDF extraction must verify the PDF file signature after a bounded source read', str_contains($knowledgeReader, "substr(\$binary, 0, 5) !== '%PDF-'") && str_contains($knowledgeReader, 'self::readSourceFile($path, 10 * 1024 * 1024)'));


$check('Knowledge image GET responses must cap aggregate binary bytes and stream regular files safely', str_contains($knowledgeImagesEndpoint, '$maxImageBytes = 20 * 1024 * 1024') && str_contains($knowledgeImagesEndpoint, 'stream_get_contents($handle, $remainingBytes + 1)') && str_contains($knowledgeImagesEndpoint, 'fstat($handle)') && str_contains($knowledgeImagesEndpoint, 'lstat($safeFile)') && !str_contains($knowledgeImagesEndpoint, 'file_get_contents($safeFile)'));
$check('Knowledge image file reads and deletes must remain inside the current user root', str_contains($knowledgeImagesEndpoint, 'function knowledge_image_safe_file(string $directory, string $storedName, ?string $expectedRoot = null)') && str_contains($knowledgeImagesEndpoint, 'is_link($directory)') && str_contains($knowledgeImagesEndpoint, 'strpos($root, $rootLimit . DIRECTORY_SEPARATOR)') && str_contains($knowledgeImagesEndpoint, 'knowledge_image_safe_file($directory, $stored, $userRoot)'));
$check('Knowledge image legacy migration must accept only bounded normalized WebP IDs and never overwrite existing files', str_contains($knowledgeImagesEndpoint, 'function knowledge_image_copy_legacy_file(string $source, string $destination): bool') && str_contains($knowledgeImagesEndpoint, 'if (!preg_match(') && str_contains($knowledgeImagesEndpoint, '$legacyName)) continue;') && str_contains($knowledgeImagesEndpoint, "'xb'") && str_contains($knowledgeImagesEndpoint, '$destination') && str_contains($knowledgeImagesEndpoint, '800 * 1024') && str_contains($knowledgeImagesEndpoint, '4000000') && !str_contains($knowledgeImagesEndpoint, 'copy($legacySafeFile'));
$check('Knowledge image owner and access-control metadata reads must be bounded and inode-verified', str_contains($knowledgeImagesEndpoint, 'function knowledge_image_read_bounded_file(string $path, int $maxBytes): ?string') && str_contains($knowledgeImagesEndpoint, 'knowledge_image_read_bounded_file($ownerFile, 64)') && str_contains($knowledgeImagesEndpoint, 'knowledge_image_read_bounded_file($imageAccessFile, 4096)') && str_contains($knowledgeImagesEndpoint, 'chmod($ownerFile, 0600)'));

$check('Knowledge document file reads and deletes must remain inside the current user root', str_contains($knowledgeDocumentsEndpoint, 'function knowledge_safe_document_file(string $directory, string $storedName, ?string $expectedRoot = null)') && str_contains($knowledgeDocumentsEndpoint, 'is_link($directory)') && str_contains($knowledgeDocumentsEndpoint, 'strpos($root, $rootLimit . DIRECTORY_SEPARATOR)') && str_contains($knowledgeDocumentsEndpoint, 'knowledge_safe_document_file($directory, $storedName, $userRoot)'));
$check('Knowledge document uploads must revalidate the stored file under the tenant root before parsing', strpos($knowledgeDocumentsEndpoint, '$safeTarget = knowledge_safe_document_file($directory, $storedName, $userRoot);') < strpos($knowledgeDocumentsEndpoint, 'KnowledgeDocumentReader::extract($target, $ext)') && str_contains($knowledgeDocumentsEndpoint, 'if ($safeTarget === null)'));
$check('Knowledge document uploads must bound collection count, aggregate storage and batch bytes', str_contains($knowledgeDocumentsEndpoint, '$maxStoredDocuments = 100') && str_contains($knowledgeDocumentsEndpoint, '$maxStoredDocumentBytes = 100 * 1024 * 1024') && str_contains($knowledgeDocumentsEndpoint, '$maxBatchDocumentBytes = 50 * 1024 * 1024') && str_contains($knowledgeDocumentsEndpoint, '$existingDocumentBytes + $newDocumentBytes + $size > $maxStoredDocumentBytes'));

$check('Knowledge document processing history must persist generic failure text instead of parser internals', str_contains($knowledgeDocumentsEndpoint, "KnowledgeProcessingStore::fail(\$pdo, \$processingRunId, \$processingSourceVersion, 'استخراج متن سند ناموفق بود.')") && !str_contains($knowledgeDocumentsEndpoint, 'KnowledgeProcessingStore::fail($pdo, $processingRunId, $processingSourceVersion, $e->getMessage())'));
$check('Knowledge document per-file failures must not expose raw exception messages', str_contains($knowledgeDocumentsEndpoint, "'message' => 'پردازش فایل ناموفق بود. شناسه پیگیری: ' . \$fileErrorId") && !str_contains($knowledgeDocumentsEndpoint, "'message' => \$e->getMessage()"));


$jobQueue = $read('modules/jobs/services/JobQueue.php');
$jobListMethod = substr($jobQueue, (int)strpos($jobQueue, 'public function listJobs('));
$check('Job queue listing must distinguish global NULL ownership from a specific tenant ID', str_contains($jobListMethod, '$userId === null') && str_contains($jobListMethod, 'user_id IS NULL') && str_contains($jobListMethod, 'user_id = :user_id'));
$jobWorkerCli = $read('modules/jobs/worker.php');
$check('Test-only CLI worker must not claim generation queue jobs', str_contains($jobWorkerCli, "\$allowedQueues = array('worker_test');") && str_contains($jobWorkerCli, "registerHandler('test.echo'"));
$jobWorkerService = $read('modules/jobs/services/JobWorker.php');
$check('Worker stale-job recovery must be scoped to the queue it is processing', str_contains($jobQueue, 'public function recoverStale($timeoutMinutes = 15, ?string $queueName = null)') && str_contains($jobQueue, 'AND queue_name = :queue_name') && str_contains($jobWorkerService, 'recoverStale(15, $queueName)'));
$check('Job queue metadata and payloads must be bounded before database insertion', str_contains($jobQueue, 'strlen($queueName) > 32') && str_contains($jobQueue, 'strlen($jobType) > 100') && str_contains($jobQueue, 'strlen($idempotencyKey) > 190') && str_contains($jobQueue, '$priority < -32768') && str_contains($jobQueue, 'strlen($payloadJson) > 1024 * 1024'));
$check('Job results and stored errors must be capped by bytes without splitting UTF-8 characters', str_contains($jobQueue, 'strlen($resultJson) > 1024 * 1024') && str_contains($jobQueue, 'mb_strcut($error, 0, 60000, \'UTF-8\')'));


$check('CLI job worker must acquire the database mutex before processing and release it in finally', strpos($jobWorkerCli, 'acquireWorkerLock()') !== false && strpos($jobWorkerCli, 'acquireWorkerLock()') < strpos($jobWorkerCli, 'processOne($queueName)') && str_contains($jobWorkerCli, 'finally') && str_contains($jobWorkerCli, 'releaseWorkerLock()'));


$jsonStorage = $read('app/JsonStorage.php');
$check('Central JSON storage root and user directories must have restrictive permissions', str_contains($jsonStorage, 'chmod(self::root(), 0700)') && str_contains($jsonStorage, 'chmod($directory, 0700)'));
$check('JSON storage protection must reject .htaccess and index symlinks', str_contains($jsonStorage, 'if (is_link($deny))') && str_contains($jsonStorage, 'if (is_link($index))'));


$check('JSON legacy migration must reject symlinks in caller path components before realpath canonicalization', str_contains($jsonStorage, '$originalCursor = rtrim(APP_ROOT, \'/\\\\\')') && str_contains($jsonStorage, 'foreach (explode(\'/\', $originalRelative) as $originalPart)') && strpos($jsonStorage, 'is_link($originalCursor)') < strpos($jsonStorage, 'realpath($legacyPath)'));
$check('JSON legacy migration must cap source bytes and verify opened file identity before reading', str_contains($jsonStorage, '$maxLegacyBytes = 20 * 1024 * 1024') && str_contains($jsonStorage, "fopen(\$legacyPath, 'rb')") && str_contains($jsonStorage, 'lstat($legacyPath)') && str_contains($jsonStorage, 'fstat($sourceHandle)') && str_contains($jsonStorage, 'stream_get_contents($sourceHandle, $maxLegacyBytes + 1)'));
$check('JSON legacy migration must create temporary files exclusively and never overwrite an existing target', str_contains($jsonStorage, "fopen(\$temporary, 'x+b')") && str_contains($jsonStorage, 'link($temporary, $target)') && str_contains($jsonStorage, "bin2hex(random_bytes(16))") && !str_contains($jsonStorage, '@rename($temporary, $target)'));
$check('JSON legacy migration must retain source files because pathname unlink cannot guarantee inode identity', str_contains($jsonStorage, 'Identical legacy duplicate retained for manual cleanup') && str_contains($jsonStorage, 'Legacy source retained after concurrent migration') && str_contains($jsonStorage, 'Migrated legacy source retained') && !str_contains($jsonStorage, '@unlink($legacyPath)'));
$check('JSON migration locks must reject symlinks and verify the opened file inode', str_contains($jsonStorage, 'is_link($migrationLockPath)') && str_contains($jsonStorage, "lstat(\$migrationLockPath)") && str_contains($jsonStorage, "fstat(\$migrationLock)") && str_contains($jsonStorage, "['ino']") && str_contains($jsonStorage, "['dev']"));
$check('JSON legacy migration locks must be revalidated after exclusive flock', strpos($jsonStorage, 'if (!flock($migrationLock, LOCK_EX))') < strpos($jsonStorage, '$lockPathStat = @lstat($migrationLockPath);', strpos($jsonStorage, 'if (!flock($migrationLock, LOCK_EX))')) && str_contains($jsonStorage, 'فایل قفل انتقال JSON پس از قفل‌گذاری تغییر کرده است'));
$check('JSON storage protection must create deny rules exclusively and verify their contents', str_contains($jsonStorage, "fopen(\$deny, 'x')") && str_contains($jsonStorage, 'Require all denied') && str_contains($jsonStorage, 'Deny from all') && str_contains($jsonStorage, '$denyRules'));
$check('JSON storage deny rules must be read through a bounded inode-verified regular-file handle', str_contains($jsonStorage, 'function readSmallRegularFile(string $path, int $maxBytes): ?string') && str_contains($jsonStorage, 'self::readSmallRegularFile($deny, 4096)') && str_contains($jsonStorage, 'stream_get_contents($handle, $maxBytes + 1)') && str_contains($jsonStorage, 'lstat($path)') && str_contains($jsonStorage, 'fstat($handle)'));
$check('JSON storage must fail closed if private directory, lock, temporary, marker, or target permissions cannot be enforced', str_contains($jsonStorage, 'chmod(self::root(), 0700)') && str_contains($jsonStorage, 'chmod($directory, 0700)') && str_contains($jsonStorage, 'chmod($migrationLockPath, 0600)') && str_contains($jsonStorage, 'chmod($temporary, 0600)') && str_contains($jsonStorage, 'chmod($target, 0600)') && str_contains($jsonStorage, 'chmod($deny, 0600)') && str_contains($jsonStorage, 'chmod($index, 0600)'));




$articleHistory = $read('modules/jobs/index.php');
$check('Article history links must only use credential-free HTTP or HTTPS site origins', str_contains($articleHistory, "['http', 'https']") && str_contains($articleHistory, "isset(\$siteUrlParts['user'])") && str_contains($articleHistory, "isset(\$siteUrlParts['pass'])") && str_contains($articleHistory, '$siteUrl = \'\';'));


$seoSaveRendered = $read('modules/seo-check/save-rendered.php');
$check('SEO rendered report save must enforce a 2 MB request body limit before JSON decoding', str_contains($seoSaveRendered, "file_get_contents('php://input',false,null,0,2097153)") && str_contains($seoSaveRendered, 'strlen($rawInput)>2097152') && strpos($seoSaveRendered, 'strlen($rawInput)>2097152') < strpos($seoSaveRendered, 'json_decode($rawInput,true)'));


$knowledgeDocumentsManifest = $read('modules/knowledge_base/documents.php');
$knowledgeImagesManifest = $read('modules/knowledge_base/images.php');
$check('Knowledge document manifest reads and writes must be capped at 5 MB', str_contains($knowledgeDocumentsManifest, 'stream_get_contents($handle, 5 * 1024 * 1024 + 1)') && str_contains($knowledgeDocumentsManifest, 'strlen($raw) > 5 * 1024 * 1024') && str_contains($knowledgeDocumentsManifest, 'strlen($json) > 5 * 1024 * 1024'));
$check('Knowledge image manifest reads, rollback snapshots, and writes must be capped at 5 MB', substr_count($knowledgeImagesManifest, 'stream_get_contents($handle, 5 * 1024 * 1024 + 1)') >= 2 && str_contains($knowledgeImagesManifest, 'strlen($raw) > 5 * 1024 * 1024') && str_contains($knowledgeImagesManifest, 'strlen($oldRaw) > 5 * 1024 * 1024') && str_contains($knowledgeImagesManifest, 'strlen($json) > 5 * 1024 * 1024'));
$check('Knowledge document GET response must cap manifest entries at 100', str_contains($knowledgeDocumentsManifest, 'count($documentManifest) > 100') && str_contains($knowledgeDocumentsManifest, 'دریافت هم‌زمان'));
$knowledgeDocumentReader = $read('modules/knowledge_base/services/KnowledgeDocumentReader.php');
$check('Knowledge PDF extraction must cap individual and aggregate decompressed stream bytes', str_contains($knowledgeDocumentReader, '$totalPdfStreamBytes = 0') && str_contains($knowledgeDocumentReader, 'gzuncompress($stream, 2 * 1024 * 1024)') && str_contains($knowledgeDocumentReader, '$totalPdfStreamBytes > 8 * 1024 * 1024'));


$seoRenderedSaveEndpoint = $read('modules/seo-check/save-rendered.php');
$seoReportSanitizer = $read('app/seo_report_html.php');
$seoHistoryPage = $read('modules/user-management/seo-history.php');
$check('Shared SEO report sanitizer must use a non-network HTML parser and strict allowlists', str_contains($seoReportSanitizer, 'LIBXML_NONET') && str_contains($seoReportSanitizer, '$allowedTags =') && str_contains($seoReportSanitizer, '$allowedAttributes =') && str_contains($seoReportSanitizer, 'removeAttributeNode($attribute)') && str_contains($seoReportSanitizer, 'return strpos($safeHtml'));
$check('Archived SEO reports must be sanitized both before database storage and before legacy records are rendered', str_contains($seoRenderedSaveEndpoint, 'seo_report_sanitize_html($html)') && strpos($seoRenderedSaveEndpoint, '$html=$safeHtml') < strpos($seoRenderedSaveEndpoint, 'UPDATE user_seo_analysis_history SET report_html=:html') && str_contains($seoHistoryPage, 'seo_report_sanitize_html((string)$item[\'report_html\'])') && str_contains($seoHistoryPage, '<?= $safeArchivedHtml ?>'));

$preparedMessageImageEndpoint = $read('modules/prepared-messages/image.php');
$check('Prepared message image delivery must verify opened file identity and cap bytes before MIME detection and output', str_contains($preparedMessageImageEndpoint, 'fopen($file, \'rb\')') && str_contains($preparedMessageImageEndpoint, 'lstat($filePath)') && str_contains($preparedMessageImageEndpoint, 'fstat($handle)') && str_contains($preparedMessageImageEndpoint, 'stream_get_contents($handle, 10 * 1024 * 1024 + 1)') && str_contains($preparedMessageImageEndpoint, 'strlen($imageBytes) > 10 * 1024 * 1024') && str_contains($preparedMessageImageEndpoint, 'finfo(FILEINFO_MIME_TYPE))->buffer($imageBytes)') && str_contains($preparedMessageImageEndpoint, 'echo $imageBytes'));

$wordpressSettingsEndpoint = $read('modules/wordpress_publishing/settings.php');
$check('WordPress settings unexpected failures must log details and return only a tracking ID', str_contains($wordpressSettingsEndpoint, "error_log('[WordPress publishing settings][' . \$errorId . ']") && str_contains($wordpressSettingsEndpoint, 'شناسه پیگیری:') && !str_contains($wordpressSettingsEndpoint, "wp_settings_json(500, ['success' => false, 'message' => 'ذخیره تنظیمات انجام نشد: ' . \$e->getMessage()])"));


$check('WordPress brand logos must be served only from a protected tenant directory and reject symlinks', str_contains($wordpressSettingsEndpoint, 'function wp_settings_protect_logo_directory') && str_contains($wordpressSettingsEndpoint, 'Require all denied') && str_contains($wordpressSettingsEndpoint, 'Options -Indexes\\n<IfModule mod_authz_core.c>') && !str_contains($wordpressSettingsEndpoint, 'Options -Indexes\\\\n<IfModule mod_authz_core.c>') && str_contains($wordpressSettingsEndpoint, 'is_link($logoPath)') && str_contains($wordpressSettingsEndpoint, 'realpath($logoPath)') && strpos($wordpressSettingsEndpoint, 'wp_settings_protect_logo_directory($logoDir, false)') < strpos($wordpressSettingsEndpoint, 'foreach ($candidateNames as $candidate)') && str_contains($wordpressSettingsEndpoint, 'wp_settings_protect_logo_directory($logoDir, true)'));


$check('WordPress brand logo removal must validate the tenant directory before filesystem operations', strpos($wordpressSettingsEndpoint, 'wp_settings_protect_logo_directory($logoDir, false);') < strpos($wordpressSettingsEndpoint, "if ((\$_POST['remove_brand_logo'] ?? '') === '1')"));
$check('WordPress brand logo uploads must validate actual file size, image dimensions, and MIME consistency', str_contains($wordpressSettingsEndpoint, 'filesize($uploadTmp)') && str_contains($wordpressSettingsEndpoint, 'getimagesize($uploadTmp)') && str_contains($wordpressSettingsEndpoint, '$imageInfo[0]*$imageInfo[1]'));
$check('WordPress brand logo responses must cap bytes and verify opened file identity before base64 encoding', str_contains($wordpressSettingsEndpoint, 'fopen($logoReal, \'rb\')') && str_contains($wordpressSettingsEndpoint, 'fstat($logoHandle)') && str_contains($wordpressSettingsEndpoint, 'stream_get_contents($logoHandle, 5 * 1024 * 1024 + 1)') && str_contains($wordpressSettingsEndpoint, 'strlen($logoBytes) > 5 * 1024 * 1024') && str_contains($wordpressSettingsEndpoint, 'base64_encode($logoBytes)'));



$gscReportEndpoint = $read('gsc-report.php');
$check('GSC token refresh must enforce HTTPS, TLS, no redirects and a streaming 1 MB response cap', str_contains($gscReportEndpoint, '$maxTokenResponseBytes=1048576') && str_contains($gscReportEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($gscReportEndpoint, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($gscReportEndpoint, 'CURLOPT_SSL_VERIFYPEER=>true') && str_contains($gscReportEndpoint, 'CURLOPT_SSL_VERIFYHOST=>2') && str_contains($gscReportEndpoint, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS'));
$check('GSC single and multi API requests must enforce independent streaming 5 MB response caps', substr_count($gscReportEndpoint, '$maxResponseBytes=5*1024*1024') >= 2 && substr_count($gscReportEndpoint, 'CURLOPT_WRITEFUNCTION') >= 4 && str_contains($gscReportEndpoint, '$buffers[$index]') && str_contains($gscReportEndpoint, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($gscReportEndpoint, 'CURLOPT_SSL_VERIFYPEER=>true'));
$check('GSC URL inspection batches must cap each response at 2 MB and reject redirects', str_contains($gscReportEndpoint, '$maxResponseBytes=2*1024*1024') && str_contains($gscReportEndpoint, '$buffers[$index]') && str_contains($gscReportEndpoint, 'CURLOPT_FOLLOWLOCATION=>false') && str_contains($gscReportEndpoint, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS'));


$instagramConnectEndpoint = $read('modules/instagram_connect/index.php');
$check('Bale, Rubika and Telegram connection test exceptions must be logged and sanitized', str_contains($instagramConnectEndpoint, "error_log('[Bale connection test][' . \$errorId . '] ' . \$e->getMessage())") && str_contains($instagramConnectEndpoint, "error_log('[Rubika connection test][' . \$errorId . '] ' . \$e->getMessage())") && str_contains($instagramConnectEndpoint, "error_log('[Telegram connection test][' . \$errorId . '] ' . \$e->getMessage())") && !str_contains($instagramConnectEndpoint, "'تست بله ناموفق بود: ' . \$e->getMessage()") && !str_contains($instagramConnectEndpoint, "'تست روبیکا ناموفق بود: ' . \$e->getMessage()") && !str_contains($instagramConnectEndpoint, "'تست تلگرام ناموفق بود: ' . \$e->getMessage()"));


$operationsApi = $read('modules/user-management/operations_api.php');
$check('Knowledge document extraction failures must persist a generic message instead of parser internals', str_contains($operationsApi, "KnowledgeProcessingStore::fail(\$pdo,\$docRunId,(int)\$docProcessing['source_version'],'استخراج متن سند ناموفق بود.')") && !str_contains($operationsApi, "KnowledgeProcessingStore::fail(\$pdo,\$docRunId,(int)\$docProcessing['source_version'],\$extractError->getMessage())"));


$instagramConnectEndpoint = $read('modules/instagram_connect/index.php');

$check('Instagram account cache reads must reject symlinks and cap JSON at one megabyte', str_contains($instagramConnectEndpoint, 'function ig_connect_read_accounts_cache') && str_contains($instagramConnectEndpoint, '$maxBytes = 1024 * 1024') && str_contains($instagramConnectEndpoint, 'stream_get_contents($handle, $maxBytes + 1)') && str_contains($instagramConnectEndpoint, 'lstat($path)') && str_contains($instagramConnectEndpoint, 'fstat($handle)') && !str_contains($instagramConnectEndpoint, 'file_get_contents($accountsCacheFile)'));
$check('Instagram account cache writes must use exclusive verified temporary files and atomic replacement', str_contains($instagramConnectEndpoint, 'function ig_connect_write_accounts_cache') && str_contains($instagramConnectEndpoint, "fopen(\$temporary, 'x+b')") && str_contains($instagramConnectEndpoint, 'random_bytes(16)') && str_contains($instagramConnectEndpoint, 'hash_equals(hash(\'sha256\', $json), $tempHash)') && str_contains($instagramConnectEndpoint, 'rename($temporary, $path)') && !str_contains($instagramConnectEndpoint, 'file_put_contents($accountsCacheFile'));
$check('Instagram Connect provider requests must use fixed HTTPS hosts and bounded responses', str_contains($instagramConnectEndpoint, 'function ig_connect_json_request') && str_contains($instagramConnectEndpoint, 'api.telegram.org') && str_contains($instagramConnectEndpoint, 'chirpie.ai') && str_contains($instagramConnectEndpoint, 'CURLOPT_PROTOCOLS => CURLPROTO_HTTPS') && str_contains($instagramConnectEndpoint, 'CURLOPT_WRITEFUNCTION') && str_contains($instagramConnectEndpoint, 'CURLOPT_FOLLOWLOCATION => false'));
$instagramImageEndpoint = $read('modules/instagram_connect/generate_image.php');
$check('Instagram shared image preparation must accept only JPEG PNG and WebP source images', str_contains($instagramImageEndpoint, '$allowedImageTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG]') && str_contains($instagramImageEndpoint, 'IMAGETYPE_WEBP') && str_contains($instagramImageEndpoint, "['image/jpeg', 'image/png', 'image/webp']"));

$check('Instagram JPEG upload temp files must be size-checked and read with a strict byte limit', str_contains($instagramImageEndpoint, '$maxUploadBytes = 4 * 1024 * 1024') && str_contains($instagramImageEndpoint, 'filesize($temp)') && str_contains($instagramImageEndpoint, "fopen(\$temp, 'rb')") && str_contains($instagramImageEndpoint, 'stream_get_contents($tempHandle, $maxUploadBytes + 1)') && !str_contains($instagramImageEndpoint, 'file_get_contents($temp)'));
$check('Instagram source image processing must pin Chirpie DNS and cap decoded image dimensions', str_contains($instagramImageEndpoint, "\$chirpieResolve = ig_image_public_host_resolution('chirpie.ai')") && str_contains($instagramImageEndpoint, "'POST',") && str_contains($instagramImageEndpoint, '$chirpieResolve') && str_contains($instagramImageEndpoint, 'getimagesizefromstring') && str_contains($instagramImageEndpoint, '$sourceWidth * $sourceHeight') && str_contains($instagramImageEndpoint, '@chmod($temp, 0600)'));


$linkedInstagramEndpoint = $read('modules/instagram_connect/publish_linked.php');
$linkedRequestStart = strpos($linkedInstagramEndpoint, 'function linked_request(');
$linkedRequestEnd = strpos($linkedInstagramEndpoint, 'function linked_is_instagram_url(', $linkedRequestStart);
$linkedRequestBody = $linkedRequestStart !== false && $linkedRequestEnd !== false ? substr($linkedInstagramEndpoint, $linkedRequestStart, $linkedRequestEnd - $linkedRequestStart) : '';
$check('Linked Instagram outbound requests must reuse the already authenticated tenant ID without re-reading session identity', str_contains($linkedInstagramEndpoint, 'function linked_request(int $userId,') && str_contains($linkedRequestBody, 'tenant_setting_get($pdo, $userId, \'wp_site_url\')') && !str_contains($linkedRequestBody, 'auth_current_user(') && substr_count($linkedInstagramEndpoint, 'linked_request($userId,') === 4);



$check('GSC sitemap and page-title fetches must explicitly restrict protocols and verify TLS', substr_count($gsc, 'CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS') >= 2 && substr_count($gsc, 'CURLOPT_SSL_VERIFYPEER=>true') >= 4 && substr_count($gsc, 'CURLOPT_SSL_VERIFYHOST=>2') >= 4);
$check('GSC site fetches must validate and pin both public IPv4 and IPv6 DNS answers', str_contains($gsc, 'DNS_A|DNS_AAAA') && str_contains($gsc, '$record[\'ipv6\']') && str_contains($gsc, 'strpos($ip,\':\')!==false?\'[\'.$ip.\']\':$ip') && !str_contains($gsc, 'CURL_IPRESOLVE_V4'));


$check('GSC host normalization must handle bracketed IPv6 URL authorities', str_contains($gsc, 'substr($host, 1, -1)') && str_contains($gsc, 'gsc_normalize_host($host)'));


$tenantSettings = $read('app/tenant_settings.php');
$tenantMigrationStart = strpos($tenantSettings, 'function tenant_settings_migrate_legacy(');
$tenantMigrationEnd = strpos($tenantSettings, 'function tenant_connection_setting_key(', $tenantMigrationStart);
$tenantMigrationBody = $tenantMigrationStart !== false && $tenantMigrationEnd !== false ? substr($tenantSettings, $tenantMigrationStart, $tenantMigrationEnd - $tenantMigrationStart) : '';
$check('Legacy SEO site URL must be selected before the migration deletes its setting row', str_contains($tenantMigrationBody, "setting_key IN (\\'wp_site_url\\',\\'seo_site_url\\'") && str_contains($tenantMigrationBody, 'foreach ($allowed as $key) $delete->execute'));


$tenantConnectionKeyStart = strpos($tenantSettings, 'function tenant_connection_setting_key(');
$tenantConnectionKeyEnd = strpos($tenantSettings, 'function tenant_settings_ensure_schema(', $tenantConnectionKeyStart);
$tenantConnectionKeyBody = $tenantConnectionKeyStart !== false && $tenantConnectionKeyEnd !== false ? substr($tenantSettings, $tenantConnectionKeyStart, $tenantConnectionKeyEnd - $tenantConnectionKeyStart) : '';
$check('SEO site URL must use the encrypted per-tenant settings store', str_contains($tenantConnectionKeyBody, "'seo_site_url'"));


$imageStyleIndex = $read('modules/image-style-library/index.php');
$privateReadyStart = strpos($imageStyleIndex, 'function image_style_library_private_ready(');
$privateReadyEnd = strpos($imageStyleIndex, 'function image_style_library_read_json(', $privateReadyStart);
$privateReadyBody = $privateReadyStart !== false && $privateReadyEnd !== false ? substr($imageStyleIndex, $privateReadyStart, $privateReadyEnd - $privateReadyStart) : '';
$check('Image style library access-control metadata must use bounded inode-verified reads and restrictive permissions', str_contains($imageStyleIndex, 'function image_style_library_read_small_file(') && str_contains($privateReadyBody, 'image_style_library_read_small_file($deny, 4096)') && str_contains($privateReadyBody, '@chmod($path, 0700)') && str_contains($privateReadyBody, '@chmod($deny, 0600)') && !str_contains($privateReadyBody, 'file_get_contents($deny)'));


$modelTitleRun = $read('modules/model-title-test/run.php');
$keywordBankGenerate = $read('modules/user-management/keyword-bank_generate.php');
$keywordImageStart = strpos($keywordBankGenerate, 'function keyword_ai_image_data(string $file):array{');
$keywordImageEnd = strpos($keywordBankGenerate, '\n}', $keywordImageStart);
$keywordImageBlock = $keywordImageStart !== false ? substr($keywordBankGenerate, $keywordImageStart, $keywordImageEnd !== false ? $keywordImageEnd - $keywordImageStart : 5000) : '';
$check('Keyword bank image processing must use bounded inode-verified reads and validate pixel dimensions before GD decode', str_contains($keywordImageBlock, 'lstat($file)') && str_contains($keywordImageBlock, 'fstat($handle)') && str_contains($keywordImageBlock, 'stream_get_contents($handle,5*1024*1024+1)') && str_contains($keywordImageBlock, 'getimagesizefromstring($bytes)') && str_contains($keywordImageBlock, '24000000') && strpos($keywordImageBlock, 'imagecreatefromstring($bytes)') > strpos($keywordImageBlock, 'getimagesizefromstring($bytes)') && !str_contains($keywordImageBlock, 'file_get_contents($file)') && substr_count($keywordImageBlock, 'stream_get_contents($handle') === 1);
$knowledgeImages = $read('modules/knowledge_base/images.php');
$check('Knowledge image upload must fail closed when restrictive file permissions cannot be applied', str_contains($knowledgeImages, 'if (!@chmod($dest, 0600))') && str_contains($knowledgeImages, "تنظیم دسترسی امن فایل تصویر ناموفق بود.") && strpos($knowledgeImages, '@chmod($dest,0600)') === false);


$secretStore = $read('app/secret_store.php');
$secretDirStart = strpos($secretStore, 'function app_secret_dir(');
$secretDirEnd = strpos($secretStore, 'function app_secret_key(', $secretDirStart);
$secretDirBody = $secretDirStart !== false && $secretDirEnd !== false ? substr($secretStore, $secretDirStart, $secretDirEnd - $secretDirStart) : '';
$check('System secret directory metadata must use bounded inode-verified reads and restrictive permissions', str_contains($secretStore, 'function app_secret_read_small_file(') && str_contains($secretDirBody, 'app_secret_read_small_file($deny, 4096)') && str_contains($secretDirBody, '@chmod($dir, 0700)') && str_contains($secretDirBody, '@chmod($deny, 0644)') && str_contains($secretDirBody, '@chmod($index, 0644)') && !str_contains($secretDirBody, 'file_get_contents($deny)'));


$tenantLegacyImages = $read('app/tenant_settings.php');
$tenantLegacyMigrationStart = strpos($tenantLegacyImages, 'function tenant_site_key_migrate_legacy_paths(');
$tenantLegacyMigrationEnd = strpos($tenantLegacyImages, 'function tenant_site_key(', $tenantLegacyMigrationStart);
$tenantLegacyMigrationBody = $tenantLegacyMigrationStart !== false && $tenantLegacyMigrationEnd !== false ? substr($tenantLegacyImages, $tenantLegacyMigrationStart, $tenantLegacyMigrationEnd - $tenantLegacyMigrationStart) : '';
$check('Legacy tenant image migration must bound manifest reads, reject symlinks, and validate copied image bytes', str_contains($tenantLegacyImages, 'function tenant_settings_read_bounded_file(') && str_contains($tenantLegacyImages, 'function tenant_settings_copy_legacy_image(') && str_contains($tenantLegacyMigrationBody, 'tenant_settings_read_bounded_file($sourceManifestPath, 2 * 1024 * 1024)') && str_contains($tenantLegacyMigrationBody, 'tenant_settings_read_bounded_file($targetManifestPath, 2 * 1024 * 1024)') && str_contains($tenantLegacyMigrationBody, 'tenant_settings_read_bounded_file($ownerFile, 80)') && str_contains($tenantLegacyMigrationBody, 'tenant_settings_copy_legacy_image($sourceFile, $targetFile, min(25 * 1024 * 1024, $remainingBytes))') && str_contains($tenantLegacyMigrationBody, 'count($sourceItems) > 500') && str_contains($tenantLegacyMigrationBody, '$maxMigrationBytes = 100 * 1024 * 1024') && !str_contains($tenantLegacyMigrationBody, '@copy($sourceFile, $targetFile)'));


$backup = $read('backup.php');
$backupWriterStart = strpos($backup, '$writeSql = static function');
$backupWriterEnd = strpos($backup, "\n    };", $backupWriterStart);
$backupWriter = $backupWriterStart !== false && $backupWriterEnd !== false ? substr($backup, $backupWriterStart, $backupWriterEnd - $backupWriterStart) : '';
$check('Full database backup SQL writer must handle partial writes until every byte is stored', str_contains($backupWriter, 'while ($offset < $length)') && str_contains($backupWriter, '$written === false || $written === 0') && str_contains($backupWriter, '$offset += $written'));

$keywordBankGenerate = $read('modules/user-management/keyword-bank_generate.php');
$check('Keyword bank AI endpoint must reject non-scalar CSRF and user IDs before using their values', str_contains($keywordBankGenerate, '!is_string($csrfToken)||!csrf_is_valid($csrfToken)') && str_contains($keywordBankGenerate, 'is_string($userIdInput)||is_int($userIdInput)') && strpos($keywordBankGenerate, '!is_string($csrfToken)') < strpos($keywordBankGenerate, '$userIdInput=$_POST'));
$check('Keyword bank AI manifest reads must be bounded and verify the opened file identity and size', str_contains($keywordBankGenerate, 'function keyword_ai_manifest(string $path):array') && str_contains($keywordBankGenerate, 'stream_get_contents($handle,5*1024*1024+1)') && str_contains($keywordBankGenerate, 'lstat($path)') && str_contains($keywordBankGenerate, 'fstat($handle)') && str_contains($keywordBankGenerate, 'strlen($raw)!=='));

$check('Instagram caption endpoints must validate scalar CSRF tokens before authentication', str_contains($instagramCaptionEndpoint, '$csrfToken = $_POST[\'_csrf_token\'] ?? null;') && str_contains($instagramCaptionEndpoint, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)') && strpos($instagramCaptionEndpoint, '!is_string($csrfToken)') < strpos($instagramCaptionEndpoint, 'auth_ensure_schema($pdo)') && str_contains($legacyCaptionEndpoint, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)'));
$check('Instagram image endpoints must validate scalar CSRF tokens before authentication', str_contains($instagramImageEndpoint, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)') && strpos($instagramImageEndpoint, '!is_string($csrfToken)') < strpos($instagramImageEndpoint, 'auth_ensure_schema($pdo)') && str_contains($legacyImageEndpoint, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)'));
$check('Instagram source image URL must be a bounded scalar string', str_contains($instagramImageEndpoint, '!is_string($sourceUrlInput) || strlen($sourceUrlInput) > 2048') && str_contains($instagramImageEndpoint, '$sourceUrl = trim($sourceUrlInput)'));
$check('Legacy Instagram image temp file permissions must be enforced before encoding', str_contains($legacyImageEndpoint, '!@chmod($temp, 0600) || !imagejpeg($dest,$temp,92)') && !str_contains($legacyImageEndpoint, "@chmod(\$temp, 0600);"));

$knowledgeImagesEndpoint = $read('modules/knowledge_base/images.php');
$knowledgeDocumentsEndpoint = $read('modules/knowledge_base/documents.php');
$check('Knowledge base image endpoint must reject non-scalar CSRF tokens before mutation', str_contains($knowledgeImagesEndpoint, '$csrfToken = $_POST[\'csrf_token\'] ?? null;') && str_contains($knowledgeImagesEndpoint, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)'));
$check('Knowledge base document endpoint must reject non-scalar CSRF tokens before mutation', str_contains($knowledgeDocumentsEndpoint, '$csrfToken = $_POST[\'csrf_token\'] ?? null;') && str_contains($knowledgeDocumentsEndpoint, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)'));
$check('Knowledge base document access rules must use bounded inode-verified reads', str_contains($knowledgeDocumentsEndpoint, 'function knowledge_document_read_small_file(string $path, int $maxBytes): ?string') && str_contains($knowledgeDocumentsEndpoint, 'stream_get_contents($handle, $maxBytes + 1)') && str_contains($knowledgeDocumentsEndpoint, 'knowledge_document_read_small_file($accessFile, 4096)') && !str_contains($knowledgeDocumentsEndpoint, '$accessRules = @file_get_contents($accessFile)'));

$keywordBank = $read('modules/user-management/keyword-bank_api.php');
$check('Keyword bank API must reject non-scalar CSRF, user ID, action and tag ID values', str_contains($keywordBank, '!is_string($csrfToken)||!csrf_is_valid($csrfToken)') && str_contains($keywordBank, 'is_string($userIdInput)||is_int($userIdInput)') && str_contains($keywordBank, '!is_string($actionInput)') && str_contains($keywordBank, 'is_string($tagIdInput)||is_int($tagIdInput)'));
$check('Title feedback API must reject non-scalar CSRF, IDs and action values', str_contains($titleFeedback, '!is_string($csrfToken)||!csrf_is_valid($csrfToken)') && str_contains($titleFeedback, 'is_string($uidInput)||is_int($uidInput)') && str_contains($titleFeedback, 'is_string($topicIdInput)||is_int($topicIdInput)') && str_contains($titleFeedback, '!is_string($actionInput)'));

$operationsApi = $read('modules/user-management/operations_api.php');
$check('Content operations API must reject non-scalar action and CSRF values', str_contains($operationsApi, '$actionInput') && str_contains($operationsApi, '!is_string($actionInput)') && str_contains($operationsApi, '!is_string($csrfToken)||!csrf_is_valid($csrfToken)'));
$check('Content operations admin target user ID must be scalar before integer validation', str_contains($operationsApi, '$userIdInput=$_POST[\'user_id\']??null;') && str_contains($operationsApi, 'is_string($userIdInput)||is_int($userIdInput)'));

$feedbackDelete = $read('modules/feedback/delete.php');
$feedbackMarkRead = $read('modules/feedback/mark-read.php');
$preparedPreference = $read('modules/prepared-messages/preference.php');
$check('Feedback delete must reject non-scalar CSRF and notification IDs', str_contains($feedbackDelete, '!is_string($csrfToken)||!csrf_is_valid($csrfToken)') && str_contains($feedbackDelete, 'is_string($notificationIdInput)||is_int($notificationIdInput)'));
$check('Feedback mark-read must reject non-scalar CSRF and notification IDs', str_contains($feedbackMarkRead, '!is_string($csrfToken)||!csrf_is_valid($csrfToken)') && str_contains($feedbackMarkRead, 'is_string($notificationIdInput)||is_int($notificationIdInput)'));
$check('Prepared-message preference must reject non-scalar CSRF tokens', str_contains($preparedPreference, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)'));

$instagramConnect = $read('modules/instagram_connect/index.php');
$check('Instagram legacy secret migration must use bounded inode-verified reads', str_contains($instagramConnect, 'function ig_read_legacy_secret_file(string $path, int $maxBytes): ?string') && str_contains($instagramConnect, 'ig_read_legacy_secret_file($settingsFile, 16384)') && str_contains($instagramConnect, 'ig_read_legacy_secret_file($keyFile, 128)') && !str_contains($instagramConnect, '@file_get_contents($settingsFile)') && !str_contains($instagramConnect, '@file_get_contents($keyFile)'));

$feedbackInbox = $read('modules/feedback/index.php');
$preparedMessages = $read('modules/prepared-messages/index.php');
$check('Feedback inbox must reject non-scalar CSRF and notification IDs', str_contains($feedbackInbox, 'is_string($csrfToken)&&csrf_is_valid($csrfToken)') && str_contains($feedbackInbox, 'is_string($notificationIdInput)||is_int($notificationIdInput)'));
$check('Prepared messages must validate CSRF, action, ID, text and upload metadata types', str_contains($preparedMessages, '!is_string($csrfToken) || !csrf_is_valid($csrfToken)') && str_contains($preparedMessages, '!is_string($actionInput)') && str_contains($preparedMessages, 'is_string($titleInput)') && str_contains($preparedMessages, 'is_string($uploadTmpName)') && str_contains($preparedMessages, 'is_int($uploadSize)'));

$preparedMessagesStorage = $read('modules/prepared-messages/index.php');
$check('Prepared-message access rules must use bounded inode-verified reads and enforce readable permissions', str_contains($preparedMessagesStorage, 'function prepared_messages_read_small_file(string $path, int $maxBytes): ?string') && str_contains($preparedMessagesStorage, 'prepared_messages_read_small_file($denyFile, 4096)') && str_contains($preparedMessagesStorage, '!@chmod($denyFile, 0644)') && !str_contains($preparedMessagesStorage, '$rules = @file_get_contents($denyFile)'));

$knowledgeImages = $read('modules/knowledge_base/images.php');
$check('Knowledge image manifest reads must verify file identity after bounded reads', str_contains($knowledgeImages, '$afterStat = @fstat($handle); $pathAfter = @lstat($path);') && str_contains($knowledgeImages, '(int)$afterStat[\'size\'] !== strlen($raw)'));
$check('Knowledge image mutations must reject non-scalar action and metadata fields', str_contains($knowledgeImages, 'if (!is_string($actionInput))') && str_contains($knowledgeImages, '!is_string($titleInput) || !is_string($descriptionInput) || !is_string($promptInput)'));
$check('Knowledge image uploads must validate parallel upload metadata arrays and scalar entries', str_contains($knowledgeImages, '!is_array($files[\'tmp_name\'])') && str_contains($knowledgeImages, 'count($files[\'size\']) !== count($files[\'name\'])') && str_contains($knowledgeImages, '!is_int($sizeInput) || !is_int($errorInput)'));
$uploadDecodeStart = strpos($knowledgeImages, '$info = @getimagesize($tmp);');
$uploadDecodeEnd = strpos($knowledgeImages, '$source = false;', $uploadDecodeStart);
$uploadValidation = $uploadDecodeStart !== false && $uploadDecodeEnd !== false ? substr($knowledgeImages, $uploadDecodeStart, $uploadDecodeEnd - $uploadDecodeStart) : '';
$check('Knowledge image uploads must cap dimensions and total pixels before invoking GD decoders', str_contains($uploadValidation, '(int)$info[0] > 8000') && str_contains($uploadValidation, '(int)$info[1] > 8000') && str_contains($uploadValidation, '((int)$info[0] * (int)$info[1]) > 16000000') && strpos($uploadValidation, '$source = false;') === false);
$mttImageStart = strpos($modelTitleRun, 'function mtt_image(string $file): array {');
$mttImageEnd = strpos($modelTitleRun, 'function ', $mttImageStart + 10);
$mttImageBlock = $mttImageStart !== false ? substr($modelTitleRun, $mttImageStart, $mttImageEnd !== false ? $mttImageEnd - $mttImageStart : 5000) : '';
$check('Model title test image processing must bound file reads and reject oversized pixel dimensions before GD decode', str_contains($mttImageBlock, '5 * 1024 * 1024') && str_contains($mttImageBlock, 'getimagesizefromstring($bytes)') && str_contains($mttImageBlock, '24000000') && strpos($mttImageBlock, 'imagecreatefromstring($bytes)') > strpos($mttImageBlock, 'getimagesizefromstring($bytes)'));

$check('Knowledge image serving must revalidate opened-file identity after reading and validate WebP bytes before base64 output', str_contains($knowledgeImagesEndpoint, '$afterStat = @fstat($handle)') && str_contains($knowledgeImagesEndpoint, '$pathAfter = @lstat($safeFile)') && str_contains($knowledgeImagesEndpoint, '(int)$pathAfter[\'ino\'] !== (int)$handleStat[\'ino\']') && str_contains($knowledgeImagesEndpoint, 'getimagesizefromstring($bytes)') && str_contains($knowledgeImagesEndpoint, 'image/webp') && str_contains($knowledgeImagesEndpoint, '$totalImageBytes + $size > $maxImageBytes'));

$check('Job completion and failure must require the exact claim ownership token', str_contains($jobQueue, 'lock_token CHAR(64) NULL') && str_contains($jobQueue, '$lockToken = bin2hex(random_bytes(32))') && str_contains($jobQueue, 'AND lock_token = :lock_token') && str_contains($jobWorkerService, 'complete($jobId, (string)($job[\'lock_token\'] ?? \'\'), $result)') && str_contains($jobWorkerService, 'fail($jobId, (string)($job[\'lock_token\'] ?? \'\'), $e->getMessage())'));

$check('Job lock-token schema migration must tolerate concurrent requests only when the column now exists', str_contains($jobQueue, 'catch (PDOException $migrationError)') && str_contains($jobQueue, 'Another request may have completed the same additive migration.') && str_contains($jobQueue, 'throw $migrationError;') && str_contains($jobQueue, 'SHOW COLUMNS FROM jobs LIKE \'lock_token\''));

$jobsIndex = $read('modules/jobs/index.php');
$check('Published Instagram links in article history must require HTTPS, an exact host allowlist, no credentials and a safe post path', str_contains($jobsIndex, "\$instagramScheme === 'https'") && str_contains($jobsIndex, "['instagram.com', 'www.instagram.com', 'm.instagram.com']") && str_contains($jobsIndex, "!isset(\$instagramParts['user'])") && str_contains($jobsIndex, "!isset(\$instagramParts['pass'])") && str_contains($jobsIndex, "preg_match('~^/(p|reel|tv)/[^/?#]+/?$~', \$instagramPath)"));

$operationsPage = $read('modules/user-management/operations.php');
$check('Operations API error responses must be parsed in an inert document, never injected into the live DOM', substr_count($operationsPage, "new DOMParser()->parseFromString") === 0 && substr_count($operationsPage, "new DOMParser().parseFromString(raw,'text/html')") === 2 && !str_contains($operationsPage, 'detail.innerHTML=raw'));

$operationsPage = $read('modules/user-management/operations.php');
$check('Brand-logo drag HTML must be built with a DOM node and only HTTP(S) URLs', str_contains($operationsPage, "['http:','https:'].includes(absoluteLogo.protocol)") && str_contains($operationsPage, "document.createElement('img')") && str_contains($operationsPage, "setData('text/html',dragImage.outerHTML)") && !str_contains($operationsPage, "setData('text/html','<img src=\"'+absoluteLogoUrl"));

$imageStylePage = $read('modules/image-style-library/index.php');
$check('Image-style uploads must fail closed when private file permissions cannot be set', str_contains($imageStylePage, '} elseif (!@chmod($destination, 0600)) {') && str_contains($imageStylePage, 'تنظیم دسترسی امن فایل تصویر ناموفق بود؛ تصویر ذخیره نشد.') && !str_contains($imageStylePage, '@chmod($destination, 0600);'));

$preparedMessagesPage = $read('modules/prepared-messages/index.php');
$check('Prepared-message image uploads must fail closed when private file permissions cannot be set', str_contains($preparedMessagesPage, 'if (!@chmod($newImagePath, 0600)) {') && str_contains($preparedMessagesPage, 'تنظیم دسترسی امن تصویر ناموفق بود؛ تصویر ذخیره نشد.') && str_contains($preparedMessagesPage, 'if (!is_link($newImagePath) && is_file($newImagePath)) @unlink($newImagePath);'));

$modelTitlePage = $read('modules/model-title-test/index.php');
$check('Model title test must persist structured result data and rebuild restored content with textContent, never saved HTML', str_contains($modelTitlePage, 'body:card.dataset.resultState ? JSON.parse(saved.body) : null') === false && str_contains($modelTitlePage, 'body:card.dataset.resultState ? JSON.parse(card.dataset.resultState) : null') && str_contains($modelTitlePage, 'function renderStoredBody(card,state)') && str_contains($modelTitlePage, 'message.textContent=state.message.slice(0,2000)') && str_contains($modelTitlePage, 'articleTitle.textContent=idea.article_title.slice(0,1000)') && str_contains($modelTitlePage, 'socialTitle.textContent=idea.social_title.slice(0,1000)') && !str_contains($modelTitlePage, 'innerHTML=saved.body') && !str_contains($modelTitlePage, "body:card.querySelector('.model-title-test-body').innerHTML"));

$dashboardPage = $read('modules/dashboard/index.php');
$check('Dashboard secret visibility icons must only inject fixed, source-controlled SVG path literals', substr_count($dashboardPage, 'innerHTML = show') === 4 && substr_count($dashboardPage, 'M3 3l18 18') >= 3 && !str_contains($dashboardPage, 'innerHTML = data') && !str_contains($dashboardPage, 'innerHTML = response'));
$wordpressPublishingPage = $read('modules/wordpress_publishing/index.php');
$iconHelperStart = strpos($wordpressPublishingPage, 'const iconButton=(label,svg)=>');
$iconHelper = $iconHelperStart !== false ? substr($wordpressPublishingPage, $iconHelperStart, 500) : '';
$check('WordPress image icon helper must be called only with fixed SVG markup, never API or user-provided strings', str_contains($iconHelper, 'b.innerHTML=svg') && substr_count($wordpressPublishingPage, "iconButton('حذف تصویر','<svg") === 1 && substr_count($wordpressPublishingPage, 'iconButton(') === 1);

if ($failures) {
    fwrite(STDERR, "Security regression checks failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "Security regression checks passed.\n";

