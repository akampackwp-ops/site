<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/openai.php';
require_once dirname(__DIR__, 2) . '/app/authorization.php';
require_once dirname(__DIR__, 2) . '/app/rate_limit.php';
const CHATBOT_VERSION = 1;
const CHATBOT_LEVELS = ['PUBLIC' => 0, 'INTERNAL' => 1, 'MANAGER' => 2, 'SENIOR_MANAGER' => 3, 'CEO' => 4, 'MEDIA' => 5, 'RESTRICTED' => 0];

function chatbot_root(): string {
    if (!defined('CMS_PRIVATE_PATH')) throw new RuntimeException('فضای خصوصی CMS در دسترس نیست.');
    return CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'chatbot';
}
function chatbot_storage_bootstrap(): void {
    $root = chatbot_root();
    foreach ([$root, $root . '/knowledge', $root . '/knowledge/public', $root . '/knowledge/internal', $root . '/knowledge/manager', $root . '/knowledge/senior_manager', $root . '/knowledge/ceo', $root . '/knowledge/media', $root . '/knowledge/restricted'] as $dir) {
        clearstatcache(true,$dir);
        $before=@lstat($dir);
        if($before!==false&&(($before['mode']&0170000)!==0040000))throw new RuntimeException('مسیر ذخیره‌سازی چت‌بات باید پوشه واقعی و بدون symlink باشد.');
        if($before===false&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('ساخت فضای خصوصی چت‌بات ممکن نشد.');
        clearstatcache(true,$dir);
        $after=@lstat($dir);
        if(!is_array($after)||(($after['mode']&0170000)!==0040000)||is_link($dir))throw new RuntimeException('هویت پوشه ذخیره‌سازی چت‌بات معتبر نیست.');
        if(PHP_OS_FAMILY!=='Windows'){
            if(!@chmod($dir,0700))throw new RuntimeException('تنظیم مجوز خصوصی پوشه چت‌بات ممکن نیست.');
            clearstatcache(true,$dir);$mode=@fileperms($dir);
            if(!is_int($mode)||($mode&0777)!==0700)throw new RuntimeException('مجوز پوشه ذخیره‌سازی چت‌بات خصوصی نیست.');
        }
    }

}
function chatbot_db(): PDO { return cms_auth_db(); }
function chatbot_tables_install(): void {
    $pdo = chatbot_db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS mod_chatbot_chats (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, session_id VARCHAR(96) NOT NULL,
        visitor_name VARCHAR(120) NOT NULL DEFAULT '', visitor_phone VARCHAR(40) NOT NULL DEFAULT '',
        user_level VARCHAR(24) NOT NULL DEFAULT 'PUBLIC', question TEXT NOT NULL, answer MEDIUMTEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_chat_phone_time (visitor_phone, created_at), KEY idx_chat_session_time (session_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $chatColumns = $pdo->query("SHOW COLUMNS FROM mod_chatbot_chats")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('visitor_email', $chatColumns, true)) $pdo->exec("ALTER TABLE mod_chatbot_chats ADD COLUMN visitor_email VARCHAR(254) NOT NULL DEFAULT '' AFTER visitor_phone");
    if (!in_array('visitor_details', $chatColumns, true)) $pdo->exec("ALTER TABLE mod_chatbot_chats ADD COLUMN visitor_details LONGTEXT NULL AFTER visitor_email");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mod_chatbot_cache (
        question_hash CHAR(64) NOT NULL PRIMARY KEY, answer MEDIUMTEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mod_chatbot_access_codes (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, code_hash CHAR(64) NOT NULL UNIQUE,
        display_code VARCHAR(32) NOT NULL, full_name VARCHAR(120) NOT NULL,
        access_level VARCHAR(24) NOT NULL DEFAULT 'PUBLIC', gender VARCHAR(8) NOT NULL DEFAULT '',
        active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_chatbot_code_active (active, access_level)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mod_chatbot_rate_limits (
        ip_hash CHAR(64) NOT NULL PRIMARY KEY, window_started_at DATETIME NOT NULL, attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        KEY idx_chatbot_rate_window (window_started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $rateIndex = $pdo->query("SHOW INDEX FROM mod_chatbot_rate_limits WHERE Key_name = 'idx_chatbot_rate_window'")->fetch(PDO::FETCH_ASSOC);
    if (!$rateIndex) $pdo->exec('ALTER TABLE mod_chatbot_rate_limits ADD KEY idx_chatbot_rate_window (window_started_at)');
}
function chatbot_config_path(): string { return chatbot_root() . DIRECTORY_SEPARATOR . 'settings.json'; }
function chatbot_config(): array {
    chatbot_storage_bootstrap();
    $path = chatbot_config_path();
    clearstatcache(true,$path);$fileInfo=@lstat($path);
    if($fileInfo===false){
        if(is_link($path)||file_exists($path))throw new RuntimeException('مسیر تنظیمات چت‌بات قابل بررسی نیست.');
        return ['enabled'=>true,'title'=>'پشتیبانی آنلاین','telegram_token'=>'','telegram_chat_id'=>'','cache_enabled'=>true,'version'=>1,'history_version'=>1];
    }
    if(!is_array($fileInfo)||(($fileInfo['mode']&0170000)!==0100000)||is_link($path))throw new RuntimeException('مسیر تنظیمات چت‌بات باید یک فایل عادی و بدون symlink باشد.');
    $data = json_decode(chatbot_private_file_read($path,65536), true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($data) || array_is_list($data)) throw new RuntimeException('ساختار تنظیمات چت‌بات معتبر نیست.');
    return $data + ['enabled' => true, 'title' => 'پشتیبانی آنلاین', 'telegram_token' => '', 'telegram_chat_id' => '', 'cache_enabled' => true, 'version' => 1, 'history_version' => 1];
}
function chatbot_config_lock() {
    $path=chatbot_root().DIRECTORY_SEPARATOR.'settings.lock';
    if(is_link($path))throw new RuntimeException('قفل تنظیمات چت‌بات معتبر نیست.');
    $before=@lstat($path);
    if($before!==false&&(($before['mode']&0170000)!==0100000))throw new RuntimeException('مسیر قفل تنظیمات معتبر نیست.');
    $handle=@fopen($path,'c+b');
    if(!is_resource($handle))throw new RuntimeException('قفل تنظیمات چت‌بات در دسترس نیست.');
    $opened=fstat($handle);clearstatcache(true,$path);$after=@lstat($path);
    if(!is_array($opened)||!is_array($after)||(($opened['mode']&0170000)!==0100000)||(($after['mode']&0170000)!==0100000)||is_link($path)||($opened['dev']??null)!==($after['dev']??null)||($opened['ino']??null)!==($after['ino']??null)||($before!==false&&(($before['dev']??null)!==($opened['dev']??null)||($before['ino']??null)!==($opened['ino']??null)))){fclose($handle);throw new RuntimeException('هویت فایل قفل تنظیمات تغییر کرده است.');}
    if(PHP_OS_FAMILY!=='Windows'){if(!@chmod($path,0600)){fclose($handle);throw new RuntimeException('مجوز قفل تنظیمات خصوصی نیست.');}clearstatcache(true,$path);$mode=@fileperms($path);if(!is_int($mode)||($mode&0777)!==0600){fclose($handle);throw new RuntimeException('بررسی مجوز قفل تنظیمات ناموفق بود.');}}
    if(!flock($handle,LOCK_EX)){fclose($handle);throw new RuntimeException('گرفتن قفل تنظیمات ناموفق بود.');}
    return $handle;
}
function chatbot_config_unlock($handle): void {
    if(is_resource($handle)){flock($handle,LOCK_UN);fclose($handle);}
}
function chatbot_config_write(array $data): void {
    $path=chatbot_config_path();
    if(is_link($path))throw new RuntimeException('تنظیمات چت‌بات معتبر نیست.');
    $json=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
    $tmp=$path.'.tmp.'.bin2hex(random_bytes(16));
    $handle=@fopen($tmp,'x+b');
    if(!is_resource($handle))throw new RuntimeException('ساخت فایل موقت تنظیمات ممکن نیست.');
    $identity=fstat($handle);
    $offset=0;$length=strlen($json);
    try{
        if(!is_array($identity)||(($identity['mode']&0170000)!==0100000))throw new RuntimeException('هویت فایل موقت تنظیمات معتبر نیست.');
        while($offset<$length){$written=fwrite($handle,substr($json,$offset));if(!is_int($written)||$written<1)throw new RuntimeException('نوشتن تنظیمات کامل نشد.');$offset+=$written;}
        if(!fflush($handle))throw new RuntimeException('ثبت داده تنظیمات انجام نشد.');
        if(function_exists('fsync')&&!@fsync($handle))throw new RuntimeException('پایدارسازی فایل تنظیمات انجام نشد.');
        if(PHP_OS_FAMILY!=='Windows'&&!@chmod($tmp,0600))throw new RuntimeException('تنظیم مجوز خصوصی تنظیمات ممکن نیست.');
        clearstatcache(true,$tmp);$pathInfo=@lstat($tmp);$handleInfo=fstat($handle);
        if(!is_array($pathInfo)||!is_array($handleInfo)||(($pathInfo['mode']&0170000)!==0100000)||is_link($tmp)||($pathInfo['dev']??null)!==($identity['dev']??null)||($pathInfo['ino']??null)!==($identity['ino']??null)||($handleInfo['dev']??null)!==($identity['dev']??null)||($handleInfo['ino']??null)!==($identity['ino']??null)||(int)$pathInfo['size']!==$length)throw new RuntimeException('بررسی فایل موقت تنظیمات ناموفق بود.');
        if(!fclose($handle))throw new RuntimeException('بستن فایل تنظیمات ناموفق بود.');
        $handle=null;
        if(is_link($path)||!@rename($tmp,$path))throw new RuntimeException('ثبت اتمیک تنظیمات انجام نشد.');
        clearstatcache(true,$path);$final=@lstat($path);
        if(!is_array($final)||(($final['mode']&0170000)!==0100000)||is_link($path)||(int)$final['size']!==$length)throw new RuntimeException('بررسی نهایی تنظیمات ناموفق بود.');
        if(PHP_OS_FAMILY!=='Windows'){if(!@chmod($path,0600))throw new RuntimeException('مجوز نهایی فایل تنظیمات خصوصی نیست.');clearstatcache(true,$path);$final=@lstat($path);if(!is_array($final)||(($final['mode']&0777)!==0600))throw new RuntimeException('مجوز نهایی فایل تنظیمات خصوصی نیست.');}
    }catch(Throwable $exception){
        if(is_resource($handle))fclose($handle);
        clearstatcache(true,$tmp);$failed=@lstat($tmp);
        if(is_array($failed)&&is_array($identity)&&($failed['dev']??null)===($identity['dev']??null)&&($failed['ino']??null)===($identity['ino']??null))@unlink($tmp);
        throw $exception;
    }
}
function chatbot_input_string(array $input,string $key,string $default=''): string {
    if(!array_key_exists($key,$input))return $default;
    if(!is_string($input[$key]))throw new InvalidArgumentException('یکی از فیلدهای متنی درخواست معتبر نیست.');
    return $input[$key];
}
function chatbot_input_checkbox(array $input,string $key): bool {
    if(!array_key_exists($key,$input))return false;
    if($input[$key]!=='1')throw new InvalidArgumentException('مقدار گزینه تنظیمات معتبر نیست.');
    return true;
}
function chatbot_config_save(array $input): void {
    $lock=chatbot_config_lock();
    try{
        $current = chatbot_config();
        $title = trim(chatbot_input_string($input, 'title', 'پشتیبانی آنلاین'));
        $token = trim(chatbot_input_string($input, 'telegram_token'));
        if ($token === '') $token = (string)($current['telegram_token'] ?? '');
        $chatId = trim(chatbot_input_string($input, 'telegram_chat_id'));
        if ($title === '' || mb_strlen($title) > 80 || strlen($token) > 300 || strlen($chatId) > 80) throw new InvalidArgumentException('تنظیمات واردشده معتبر نیست.');
        $data = ['enabled' => chatbot_input_checkbox($input, 'enabled'), 'title' => $title, 'telegram_token' => $token, 'telegram_chat_id' => $chatId, 'cache_enabled' => chatbot_input_checkbox($input, 'cache_enabled'), 'version' => (int)($current['version'] ?? 1) + 1, 'history_version' => (int)($current['history_version'] ?? 1)];
        chatbot_config_write($data);
    }finally{chatbot_config_unlock($lock);}
}
function chatbot_csrf(): string {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (empty($_SESSION['chatbot_csrf'])) $_SESSION['chatbot_csrf'] = bin2hex(random_bytes(32));
    return (string)$_SESSION['chatbot_csrf'];
}
function chatbot_csrf_valid(mixed $value): bool {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    return is_string($value) && isset($_SESSION['chatbot_csrf']) && hash_equals((string)$_SESSION['chatbot_csrf'], $value);
}
function chatbot_level(string $level): int { return CHATBOT_LEVELS[$level] ?? 0; }
function chatbot_access_context(): array {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $codeHash = (string)($_SESSION['chatbot_code_hash'] ?? '');
    if ($codeHash !== '') {
        $stmt = chatbot_db()->prepare('SELECT full_name, access_level, gender FROM mod_chatbot_access_codes WHERE code_hash = :hash AND active = 1 LIMIT 1');
        $stmt->execute(['hash' => $codeHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !isset(CHATBOT_LEVELS[$row['access_level']]) || $row['access_level'] === 'RESTRICTED') {
            unset($_SESSION['chatbot_name'], $_SESSION['chatbot_level'], $_SESSION['chatbot_gender'], $_SESSION['chatbot_code_hash']);
            $codeHash = '';
        } else {
            $_SESSION['chatbot_name'] = (string)$row['full_name'];
            $_SESSION['chatbot_level'] = (string)$row['access_level'];
            $_SESSION['chatbot_gender'] = (string)$row['gender'];
        }
    }
    return ['name' => (string)($_SESSION['chatbot_name'] ?? 'کاربر گرامی'), 'level' => (string)($_SESSION['chatbot_level'] ?? 'PUBLIC'), 'gender' => (string)($_SESSION['chatbot_gender'] ?? ''), 'code_hash' => $codeHash];
}
function chatbot_detect_access_code(string $question): ?array {
    if (!preg_match('/(?<![a-zA-Z0-9])[a-zA-Z0-9]{4,32}(?![a-zA-Z0-9])/', $question, $m)) return null;
    $code = strtolower($m[0]);
    $stmt = chatbot_db()->prepare('SELECT full_name, access_level, gender, code_hash FROM mod_chatbot_access_codes WHERE code_hash = :hash AND active = 1 LIMIT 1');
    $stmt->execute(['hash' => hash_hmac('sha256', $code, cms_rate_limit_secret())]); $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || !isset(CHATBOT_LEVELS[$row['access_level']])) return null;
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (!session_regenerate_id(true)) throw new RuntimeException('تغییر شناسه نشست پس از ورود ناموفق بود.');
    $_SESSION['chatbot_name'] = (string)$row['full_name']; $_SESSION['chatbot_level'] = (string)$row['access_level'];
    $_SESSION['chatbot_gender'] = (string)$row['gender']; $_SESSION['chatbot_code_hash'] = (string)$row['code_hash'];
    return $row;
}
function chatbot_private_file_read(string $path,int $maxBytes): string {
    if($maxBytes<1||$maxBytes>1048576)throw new InvalidArgumentException('محدودیت خواندن فایل خصوصی معتبر نیست.');
    clearstatcache(true,$path);$before=@lstat($path);
    if(!is_array($before)||(($before['mode']&0170000)!==0100000)||is_link($path)||!is_int($before['size']??null)||$before['size']<0||$before['size']>$maxBytes)throw new RuntimeException('فایل دانش یا مجوز دسترسی معتبر نیست.');
    $handle=@fopen($path,'rb');if(!is_resource($handle))throw new RuntimeException('خواندن فایل دانش ممکن نیست.');
    try{
        $opened=fstat($handle);
        if(!is_array($opened)||(($opened['mode']&0170000)!==0100000)||($opened['dev']??null)!==($before['dev']??null)||($opened['ino']??null)!==($before['ino']??null)||($opened['size']??null)!==$before['size']||($opened['mtime']??null)!==($before['mtime']??null)||($opened['ctime']??null)!==($before['ctime']??null))throw new RuntimeException('هویت فایل دانش هنگام بازکردن تغییر کرده است.');
        $content=stream_get_contents($handle,$maxBytes+1);
        if(!is_string($content)||strlen($content)>$maxBytes)throw new RuntimeException('اندازه فایل دانش از حد مجاز بیشتر است.');
        $afterHandle=fstat($handle);clearstatcache(true,$path);$afterPath=@lstat($path);
        if(!is_array($afterHandle)||!is_array($afterPath)||is_link($path)||($afterHandle['dev']??null)!==($opened['dev']??null)||($afterHandle['ino']??null)!==($opened['ino']??null)||($afterPath['dev']??null)!==($opened['dev']??null)||($afterPath['ino']??null)!==($opened['ino']??null)||($afterHandle['size']??null)!==strlen($content)||($afterPath['size']??null)!==strlen($content)||($afterHandle['mtime']??null)!==($opened['mtime']??null)||($afterHandle['ctime']??null)!==($opened['ctime']??null)||($afterPath['mtime']??null)!==($opened['mtime']??null)||($afterPath['ctime']??null)!==($opened['ctime']??null))throw new RuntimeException('فایل دانش حین خواندن تغییر کرده است.');
        return $content;
    }finally{fclose($handle);}
}
function chatbot_knowledge_text(array $context): string {
    $root = chatbot_root() . '/knowledge'; $userLevel = (string)($context['level'] ?? 'PUBLIC'); $rank = chatbot_level($userLevel); $codeHash = (string)($context['code_hash'] ?? ''); $chunks = []; $used = 0;
    $append = static function (string $text) use (&$chunks, &$used): void {
        $limit = 80000;
        if ($used >= $limit) return;
        $piece = mb_substr($text, 0, $limit - $used);
        if ($piece !== '') { $chunks[] = $piece; $used += mb_strlen($piece); }
    };
    foreach (CHATBOT_LEVELS as $name => $requiredRank) {
        if ($name === 'RESTRICTED' || ($name !== 'PUBLIC' && $name !== $userLevel)) continue;
        $directory = $root . '/' . strtolower($name);
        clearstatcache(true,$directory);$dirStat=@lstat($directory);
        if(!is_array($dirStat)||(($dirStat['mode']&0170000)!==0040000)||is_link($directory))throw new RuntimeException('پوشه دانش دارای سطح دسترسی معتبر نیست.');
        $txtFiles=glob($directory.'/*.txt');$mdFiles=glob($directory.'/*.md');
        if($txtFiles===false||$mdFiles===false)throw new RuntimeException('فهرست فایل‌های دانش خوانده نشد.');
        $files=array_merge($txtFiles,$mdFiles);sort($files,SORT_STRING);
        foreach($files as $path){
            $text=chatbot_private_file_read($path,1048576);
            $allowedPath=$path.'.json';clearstatcache(true,$allowedPath);$allowedStat=@lstat($allowedPath);
            if($allowedStat!==false){
                $allowed=json_decode(chatbot_private_file_read($allowedPath,65536),true,16,JSON_THROW_ON_ERROR);
                if(!is_array($allowed)||!array_is_list($allowed)||!in_array($codeHash,$allowed,true))continue;
            }
            $append($text);
        }
    }
    $restrictedDirectory=$root.'/restricted';
    if($codeHash!==''){
        clearstatcache(true,$restrictedDirectory);$dirStat=@lstat($restrictedDirectory);
        if(!is_array($dirStat)||(($dirStat['mode']&0170000)!==0040000)||is_link($restrictedDirectory))throw new RuntimeException('پوشه دانش محدود معتبر نیست.');
        $txtFiles=glob($restrictedDirectory.'/*.txt');$mdFiles=glob($restrictedDirectory.'/*.md');
        if($txtFiles===false||$mdFiles===false)throw new RuntimeException('فهرست دانش محدود خوانده نشد.');
        $files=array_merge($txtFiles,$mdFiles);sort($files,SORT_STRING);
        foreach($files as $path){
            $text=chatbot_private_file_read($path,1048576);
            $allowedPath=$path.'.json';$allowed=json_decode(chatbot_private_file_read($allowedPath,65536),true,16,JSON_THROW_ON_ERROR);
            if(!is_array($allowed)||!array_is_list($allowed)||!in_array($codeHash,$allowed,true))continue;
            $append($text);
        }
    }
    $knowledge=implode("\n\n",array_slice($chunks,0,40));
    foreach(CHATBOT_LEVELS as $levelName=>$requiredRank){
        if($levelName==='RESTRICTED'||$rank>=$requiredRank)continue;
        $pattern='/\\[ACCESS:'.preg_quote($levelName,'/').'\\](.*?)\\[\\/ACCESS:'.preg_quote($levelName,'/') .'\\]/s';
        $knowledge=preg_replace($pattern,'',$knowledge)??$knowledge;
    }
    return $knowledge;
}
function chatbot_language(string $question): string {
    if (preg_match('/\p{Arabic}/u', $question)) return 'fa';
    if (preg_match('/[а-яА-ЯЁё]/u', $question)) return 'ru';
    return 'en';
}
function chatbot_telegram(string $question, string $name, string $phone): void {
    $config = chatbot_config(); $token = trim((string)($config['telegram_token'] ?? '')); $chatId = trim((string)($config['telegram_chat_id'] ?? ''));
    if ($token === '' || $chatId === '' || !function_exists('curl_init')) return;
    $ch = curl_init('https://api.telegram.org/bot' . rawurlencode($token) . '/sendMessage');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['chat_id' => $chatId, 'text' => "❗ سؤال نیازمند بررسی\nنام: {$name}\nموبایل: {$phone}\nسؤال: {$question}"]), CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10]);
    curl_exec($ch); curl_close($ch);
}
function chatbot_extract_contact_details(string $message): array {
    $details = [];
    if (preg_match('/[A-Z0-9._%+\\-]+@[A-Z0-9.\\-]+\\.[A-Z]{2,}/iu', $message, $match)) $details['email'] = mb_substr($match[0], 0, 254);
    if (preg_match('/(?<![0-9])(?:\\+?98|0098|[0۰])?[9۹][0-9۰-۹]{9}(?![0-9۰-۹])|(?<![0-9۰-۹])[0۰][0-9۰-۹]{2,3}[0-9۰-۹]{7,8}(?![0-9۰-۹])/u', $message, $match)) $details['phone'] = mb_substr($match[0], 0, 40);
    $patterns = [
        'name' => '/(?:نام(?:\s*و\s*نام\s*خانوادگی)?|اسم)\s*(?:من)?\s*[:：]?\s*([\p{L}‌ ]{2,80}?)(?=[،,؛;.!؟?\n]|$)/u',
        'company' => '/(?:شرکت|مجموعه|سازمان)\s*(?:من)?\s*[:：]?\s*([^،,؛;.!؟?\n]{2,100})/u',
        'city' => '/شهر\s*(?:من)?\s*[:：]?\s*([^،,؛;.!؟?\n]{2,60})/u',
        'address' => '/آدرس\s*(?:من)?\s*[:：]?\s*([^\n]{5,240})/u',
    ];
    foreach ($patterns as $key => $pattern) {
        if (!isset($details[$key]) && preg_match($pattern, $message, $match)) {
            $value = trim($match[1], " \t\n\r\0\x0B،,؛;.!؟?");
            if ($value !== '') $details[$key] = mb_substr($value, 0, $key === 'address' ? 240 : 120);
        }
    }
    return $details;
}
function chatbot_handle_question(array $data): array {
    if (!isset($data['question']) || !is_string($data['question'])) throw new InvalidArgumentException('متن پیام باید رشته متنی معتبر باشد.');
    foreach (['name', 'phone', 'email', 'session_id'] as $field) {
        if (array_key_exists($field, $data) && !is_string($data[$field])) throw new InvalidArgumentException('ساختار اطلاعات ارسالی معتبر نیست.');
    }
    $question = trim($data['question']);
    $name = trim(strip_tags($data['name'] ?? ''));
    $phone = trim($data['phone'] ?? '');
    $email = trim($data['email'] ?? '');
    $providedDetails = chatbot_extract_contact_details($question);
    if ($name !== '') $providedDetails['name'] = $name;
    if ($phone !== '') $providedDetails['phone'] = $phone;
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) $providedDetails['email'] = $email;
    $sessionId = $data['session_id'] ?? '';
    if ($question === '' || mb_strlen($question) > 3000 || mb_strlen($name) > 100 || mb_strlen($phone) > 30 || mb_strlen($email) > 254) throw new InvalidArgumentException('متن پیام یا اطلاعات تماس معتبر نیست.');
    $config = chatbot_config(); if (empty($config['enabled'])) throw new RuntimeException('چت‌بات موقتاً غیرفعال است.');
    if (!preg_match('/\A[a-zA-Z0-9_-]{12,96}\z/D', $sessionId)) $sessionId = bin2hex(random_bytes(20));
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $access = chatbot_detect_access_code($question);
    if ($access !== null) { $salutation = $access['gender'] === 'M' ? 'آقای ' : ($access['gender'] === 'F' ? 'خانم ' : ''); return ['reply' => 'سلام ' . $salutation . $access['full_name'] . " 👋\nدر خدمتم.", 'session_id' => $sessionId]; }
    $context = chatbot_access_context();
    if ($context['code_hash'] === '' && $name !== '') $context['name'] = $name;
    if ($phone !== '') $context['phone'] = $phone;
    if ($email !== '') $context['email'] = $email;
    $context['contact_details'] = $providedDetails;
    $hash = hash('sha256', mb_strtolower(trim($question)) . '|' . $context['level'] . '|' . $context['code_hash'] . '|' . mb_strtolower((string)$context['name']));
    if (!empty($config['cache_enabled'])) {
        $stmt = chatbot_db()->prepare('SELECT answer FROM mod_chatbot_cache WHERE question_hash = :hash LIMIT 1'); $stmt->execute(['hash' => $hash]); $cached = $stmt->fetchColumn();
        if (is_string($cached) && $cached !== '') { chatbot_log($sessionId, $context, $question, $cached); return ['reply' => $cached, 'session_id' => $sessionId]; }
    }
    $openai = cms_openai_config_read();
    if (empty($openai['tested_at']) || cms_openai_api_key() === '') throw new RuntimeException('ابتدا کلید API مرکزی را در تنظیمات سایت ذخیره و اتصال را آزمایش کنید.');
    $level = (string)$context['level']; $rank = chatbot_level($level); $salutation = $context['gender'] === 'M' ? 'آقای ' : ($context['gender'] === 'F' ? 'خانم ' : '');
    $greeting = $salutation . (string)$context['name']; $kb = chatbot_knowledge_text($context); $language = chatbot_language($question);
    $template=chatbot_private_file_read(__DIR__.DIRECTORY_SEPARATOR.'prompts'.DIRECTORY_SEPARATOR.'company-assistant.txt',65536);
    $input=strtr($template,['{{greeting}}'=>$greeting,'{{level}}'=>$level,'{{rank}}'=>(string)$rank,'{{language}}'=>$language,'{{knowledge}}'=>$kb,'{{question}}'=>$question]);
    $model = (string)($openai['model'] ?? ''); if (!isset(cms_openai_models()[$model])) throw new RuntimeException('مدل API مرکزی معتبر نیست.');
    $response = cms_openai_http(cms_openai_api_key(), ['model' => $model, 'store' => false, 'input' => $input, 'max_output_tokens' => 900]);
    try { $answer = cms_openai_response_text($response); } catch (RuntimeException $emptyResponse) { $answer = ''; }
    $usage = is_array($response['usage'] ?? null) ? $response['usage'] : [];
    $inputTokens = max(0, (int)($usage['input_tokens'] ?? 0)); $outputTokens = max(0, (int)($usage['output_tokens'] ?? 0));
    $rates = ['gpt-6-luna' => [0.10, 0.50], 'gpt-5.4-mini' => [0.75, 4.50]];
    $estimated = isset($rates[$model]) ? (($inputTokens * $rates[$model][0]) + ($outputTokens * $rates[$model][1])) / 1000000 : 0.0;
    try { cms_openai_usage_log(['module' => 'chatbot', 'order_id' => $sessionId, 'model' => $model, 'input_tokens' => $inputTokens, 'output_tokens' => $outputTokens, 'estimated_usd' => round($estimated, 8), 'response_id' => (string)($response['id'] ?? '')]); }
    catch (Throwable $e) { error_log('Chatbot API usage record failed: ' . get_class($e)); }
    if ($answer === 'NOT_FOUND' || $answer === '') {
        $answer = match ($language) { 'fa' => 'این سؤال نیاز به بررسی دارد، اپراتور با شما در تماس خواهد بود.', 'ru' => 'Этот вопрос требует проверки, оператор свяжется с вами.', default => 'This question needs review. An operator will contact you.' };
        chatbot_telegram($question, (string)$context['name'], $phone);
    }
    chatbot_log($sessionId, $context, $question, $answer);
    if (!empty($config['cache_enabled']) && $answer !== '' && mb_strlen($answer) < 500 && !str_contains($answer, 'اپراتور با شما')) {
        $stmt = chatbot_db()->prepare('INSERT INTO mod_chatbot_cache (question_hash, answer) VALUES (:hash, :answer) ON DUPLICATE KEY UPDATE answer = VALUES(answer), created_at = CURRENT_TIMESTAMP'); $stmt->execute(['hash' => $hash, 'answer' => $answer]);
    }
    return ['reply' => $answer, 'session_id' => $sessionId];
}
function chatbot_log(string $sessionId, array $context, string $question, string $answer): void {
    $pdo = chatbot_db();
    $details = is_array($context['contact_details'] ?? null) ? $context['contact_details'] : [];
    $existingStmt = $pdo->prepare('SELECT visitor_name, visitor_phone, visitor_email, visitor_details FROM mod_chatbot_chats WHERE session_id = :session ORDER BY id DESC LIMIT 1');
    $existingStmt->execute(['session' => $sessionId]);
    $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
    $previousDetails = is_array($existing) ? json_decode((string)($existing['visitor_details'] ?? '{}'), true) : [];
    if (!is_array($previousDetails)) $previousDetails = [];
    $details = array_merge($previousDetails, $details);
    $name = mb_substr((string)($details['name'] ?? ($existing['visitor_name'] ?? '')), 0, 120);
    $phone = mb_substr((string)($details['phone'] ?? $context['phone'] ?? ($existing['visitor_phone'] ?? '')), 0, 40);
    $email = mb_substr((string)($details['email'] ?? $context['email'] ?? ($existing['visitor_email'] ?? '')), 0, 254);
    $encodedDetails = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $stmt = $pdo->prepare('INSERT INTO mod_chatbot_chats (session_id, visitor_name, visitor_phone, visitor_email, visitor_details, user_level, question, answer) VALUES (:session, :name, :phone, :email, :details_insert, :level, :question, :answer)');
    $stmt->execute(['session' => $sessionId, 'name' => $name, 'phone' => $phone, 'email' => $email, 'details_insert' => $encodedDetails, 'level' => (string)($context['level'] ?? 'PUBLIC'), 'question' => $question, 'answer' => $answer]);
    $update = $pdo->prepare('UPDATE mod_chatbot_chats SET visitor_name = :name_value, visitor_phone = :phone_value, visitor_email = :email_value, visitor_details = :details_value WHERE session_id = :session');
    $update->execute(['name_value' => $name, 'phone_value' => $phone, 'email_value' => $email, 'details_value' => $encodedDetails, 'session' => $sessionId]);
}
function chatbot_private_file_write(string $path,string $content): void {
    $directory=dirname($path);clearstatcache(true,$directory);$dir=@lstat($directory);
    if(!is_array($dir)||(($dir['mode']&0170000)!==0040000)||is_link($directory))throw new RuntimeException('پوشه مقصد فایل خصوصی معتبر نیست.');
    clearstatcache(true,$path);if(@lstat($path)!==false||is_link($path))throw new RuntimeException('فایل مقصد از قبل وجود دارد.');
    $tmp=$path.'.tmp.'.bin2hex(random_bytes(16));$handle=@fopen($tmp,'x+b');
    if(!is_resource($handle))throw new RuntimeException('ساخت فایل موقت خصوصی ممکن نیست.');
    $identity=fstat($handle);$offset=0;$length=strlen($content);
    try{
        if(!is_array($identity)||(($identity['mode']&0170000)!==0100000))throw new RuntimeException('هویت فایل موقت خصوصی معتبر نیست.');
        while($offset<$length){$written=fwrite($handle,substr($content,$offset));if(!is_int($written)||$written<1)throw new RuntimeException('نوشتن فایل خصوصی کامل نشد.');$offset+=$written;}
        if(!fflush($handle))throw new RuntimeException('ثبت فایل خصوصی ناموفق بود.');
        if(function_exists('fsync')&&!@fsync($handle))throw new RuntimeException('پایدارسازی فایل خصوصی ناموفق بود.');
        if(PHP_OS_FAMILY!=='Windows'&&!@chmod($tmp,0600))throw new RuntimeException('تنظیم مجوز فایل خصوصی ناموفق بود.');
        clearstatcache(true,$tmp);$info=@lstat($tmp);$opened=fstat($handle);
        if(!is_array($info)||!is_array($opened)||(($info['mode']&0170000)!==0100000)||is_link($tmp)||($info['dev']??null)!==($identity['dev']??null)||($info['ino']??null)!==($identity['ino']??null)||($opened['dev']??null)!==($identity['dev']??null)||($opened['ino']??null)!==($identity['ino']??null)||(int)$info['size']!==$length)throw new RuntimeException('بررسی فایل موقت خصوصی ناموفق بود.');
        if(PHP_OS_FAMILY!=='Windows'&&(($info['mode']&0777)!==0600))throw new RuntimeException('مجوز فایل موقت خصوصی معتبر نیست.');
        if(!fclose($handle))throw new RuntimeException('بستن فایل خصوصی ناموفق بود.');$handle=null;
        clearstatcache(true,$path);if(@lstat($path)!==false||is_link($path)||!@rename($tmp,$path))throw new RuntimeException('ثبت اتمیک فایل خصوصی ناموفق بود.');
        clearstatcache(true,$path);$final=@lstat($path);
        if(!is_array($final)||(($final['mode']&0170000)!==0100000)||is_link($path)||($final['dev']??null)!==($identity['dev']??null)||($final['ino']??null)!==($identity['ino']??null)||(int)$final['size']!==$length)throw new RuntimeException('بررسی نهایی فایل خصوصی ناموفق بود.');
        if(PHP_OS_FAMILY!=='Windows'&&(($final['mode']&0777)!==0600))throw new RuntimeException('مجوز نهایی فایل خصوصی معتبر نیست.');
    }catch(Throwable $e){
        if(is_resource($handle))fclose($handle);
        foreach([$tmp,$path] as $cleanupPath){
            clearstatcache(true,$cleanupPath);$failed=@lstat($cleanupPath);
            if(is_array($failed)&&(($failed['mode']&0170000)===0100000)&&!is_link($cleanupPath)
                &&is_array($identity)&&($failed['dev']??null)===($identity['dev']??null)&&($failed['ino']??null)===($identity['ino']??null)){
                @unlink($cleanupPath);
            }
        }
        throw $e;
    }
}
function chatbot_add_knowledge(array $file, string $level, array $allowedHashes = []): void {
    chatbot_storage_bootstrap();
    if (!isset(CHATBOT_LEVELS[$level]) || ($level === 'RESTRICTED' && $allowedHashes === []) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_int($file['size']??null) || $file['size']<1 || $file['size']>1048576 || !is_string($file['name']??null)) throw new InvalidArgumentException('فایل یا سطح دسترسی معتبر نیست.');
    $extension=strtolower(pathinfo((string)($file['name']??''),PATHINFO_EXTENSION));
    if(!in_array($extension,['txt','md'],true)||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))throw new InvalidArgumentException('فقط فایل متنی TXT یا MD مجاز است.');
    $content=file_get_contents($file['tmp_name']);
    if(!is_string($content)||strlen($content)!==$file['size']||preg_match('//u',$content)!==1||trim($content)==='')throw new InvalidArgumentException('محتوای فایل باید متن UTF-8 معتبر باشد.');
    $allowedHashes=array_values(array_unique(array_filter($allowedHashes,static fn($v):bool=>is_string($v)&&preg_match('/\\A[a-f0-9]{64}\\z/D',$v)===1)));
    if($level==='RESTRICTED'){
        if($allowedHashes===[])throw new InvalidArgumentException('برای فایل محدود، دست‌کم یک کد دسترسی فعال انتخاب کنید.');
        $stmt=chatbot_db()->prepare('SELECT code_hash FROM mod_chatbot_access_codes WHERE active = 1 AND code_hash = :hash');
        foreach($allowedHashes as $hash){$stmt->execute(['hash'=>$hash]);if($stmt->fetchColumn()===false)throw new InvalidArgumentException('یکی از کدهای انتخاب‌شده معتبر یا فعال نیست.');}
    }
    $path=chatbot_root().'/knowledge/'.strtolower($level).'/'.bin2hex(random_bytes(12)).'.txt';
    chatbot_private_file_write($path,$content);
    if($level==='RESTRICTED'){
        try{chatbot_private_file_write($path.'.json',json_encode($allowedHashes,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));}
        catch(Throwable $e){
            clearstatcache(true,$path);$info=@lstat($path);
            if(is_array($info)&&(($info['mode']&0170000)===0100000)&&!is_link($path)&&!@unlink($path))throw new RuntimeException('ثبت مجوز فایل و پاک‌سازی فایل ناقص هر دو ناموفق بودند.',0,$e);
            throw $e;
        }
    }
}
