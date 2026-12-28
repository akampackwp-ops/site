<?php
declare(strict_types=1);

const CONTENT_STUDIO_VERSION = 1;
const CONTENT_STUDIO_MAX_JSON_BYTES = 8388608;
const CONTENT_STUDIO_MAX_GITHUB_FILE_BYTES = 900000;

final class ContentStudioDuplicateDeliveryException extends InvalidArgumentException {}

require_once __DIR__ . '/social.php';
require_once dirname(__DIR__,2) . '/app/order_chatgpt.php';
require_once dirname(__DIR__,2) . '/app/seo.php';
require_once dirname(__DIR__,2) . '/app/media_repository.php';

function content_studio_storage_root(): string {
    if (!defined('CMS_PRIVATE_PATH')) throw new RuntimeException('فضای ذخیره‌سازی خصوصی در دسترس نیست.');
    return CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'content_studio';
}
function content_studio_storage_bootstrap(): void {
    $private=(string)CMS_PRIVATE_PATH;if(is_link($private)||!is_dir($private)||realpath($private)===false)throw new RuntimeException('مسیر فضای خصوصی CMS معتبر نیست.');
    $privateReal=realpath($private);$documentRootRaw=(string)($_SERVER['DOCUMENT_ROOT']??'');$documentRoot=$documentRootRaw!==''?realpath($documentRootRaw):false;if($documentRoot!==false&&($privateReal===$documentRoot||str_starts_with($privateReal,$documentRoot.DIRECTORY_SEPARATOR)))throw new RuntimeException('فضای خصوصی ماژول باید خارج از DocumentRoot باشد.');
    $root=content_studio_storage_root();
    foreach ([dirname($root),$root,$root.'/articles',$root.'/queue',$root.'/deleted-articles'] as $dir) {
        if (is_link($dir)) throw new RuntimeException('مسیر ذخیره‌سازی ماژول امن نیست.');
        if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('ساخت فضای خصوصی ماژول ممکن نشد.');
        $real=realpath($dir);
        if ($real===false || is_link($dir) || !is_dir($real) || !is_readable($real) || !is_writable($real)) throw new RuntimeException('فضای خصوصی ماژول معتبر نیست.');
        if (PHP_OS_FAMILY!=='Windows') {
            if(!@chmod($dir,0700))throw new RuntimeException('محدودکردن دسترسی فضای خصوصی ممکن نشد.');
            clearstatcache(true,$dir);$mode=@fileperms($dir);
            if(!is_int($mode)||($mode&0777)!==0700)throw new RuntimeException('مجوز فضای خصوصی پس از تنظیم قابل تأیید نیست.');
        }
    }
}
function content_studio_json_read(string $path,array $default=[]):array {
    if (is_link($path)) throw new RuntimeException('فایل JSON نمی‌تواند symlink باشد.');
    if (!file_exists($path)) return $default;
    $pathStat=@lstat($path);
    if(!is_array($pathStat)||(($pathStat['mode']??0)&0170000)!==0100000||!is_readable($path))throw new RuntimeException('فایل JSON ماژول معتبر نیست.');
    $handle=@fopen($path,'rb');
    if(!is_resource($handle))throw new RuntimeException('خواندن فایل JSON ماژول ممکن نیست.');
    try{
        $stat=fstat($handle);
        if(!is_array($stat)||(($stat['mode']??0)&0170000)!==0100000||!is_int($stat['size']??null)||$stat['size']>CONTENT_STUDIO_MAX_JSON_BYTES||($stat['dev']??null)!==($pathStat['dev']??null)||($stat['ino']??null)!==($pathStat['ino']??null))throw new RuntimeException('نوع، هویت یا اندازه فایل JSON ماژول معتبر نیست.');
        $raw=stream_get_contents($handle,CONTENT_STUDIO_MAX_JSON_BYTES+1);
        $after=@fstat($handle);$pathAfter=@lstat($path);
        if(!is_string($raw)||strlen($raw)>CONTENT_STUDIO_MAX_JSON_BYTES)throw new RuntimeException('حجم فایل JSON ماژول از حد مجاز بیشتر است.');
        if(!is_array($after)||!is_array($pathAfter)||(($after['mode']??0)&0170000)!==0100000||(($pathAfter['mode']??0)&0170000)!==0100000||($after['dev']??null)!==($stat['dev']??null)||($after['ino']??null)!==($stat['ino']??null)||($pathAfter['dev']??null)!==($stat['dev']??null)||($pathAfter['ino']??null)!==($stat['ino']??null)||(int)($after['size']??-1)!==(int)$stat['size']||strlen($raw)!==(int)$stat['size']||($after['mtime']??null)!==($stat['mtime']??null)||($after['ctime']??null)!==($stat['ctime']??null))throw new RuntimeException('فایل JSON هنگام خواندن تغییر کرده یا مسیر آن جایگزین شده است.');
    }finally{fclose($handle);}
    $value=json_decode($raw,true,48,JSON_THROW_ON_ERROR);
    if (!is_array($value)||array_is_list($value)) throw new RuntimeException('ساختار JSON ماژول معتبر نیست.');
    return $value;
}
function content_studio_json_write(string $path,array $value):void {
    $dir=dirname($path);
    if(is_link($dir)||!is_dir($dir)||is_link($path)||(file_exists($path)&&!is_file($path))) throw new RuntimeException('مسیر مقصد JSON امن نیست.');
    $json=json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    if(strlen($json)>CONTENT_STUDIO_MAX_JSON_BYTES) throw new RuntimeException('حجم اطلاعات از حد مجاز بیشتر است.');
    $tmp=$path.'.tmp.'.bin2hex(random_bytes(8)); $h=@fopen($tmp,'x+b');
    if(!is_resource($h)) throw new RuntimeException('فایل موقت JSON ساخته نشد.');
    $createdHandleStat=@fstat($h);$createdPathStat=@lstat($tmp);
    if(!is_array($createdHandleStat)||!is_array($createdPathStat)||(($createdHandleStat['mode']??0)&0170000)!==0100000||(($createdPathStat['mode']??0)&0170000)!==0100000||($createdHandleStat['dev']??null)!==($createdPathStat['dev']??null)||($createdHandleStat['ino']??null)!==($createdPathStat['ino']??null)){fclose($h);if(is_array($createdHandleStat)&&is_array($createdPathStat)&&($createdHandleStat['dev']??null)===($createdPathStat['dev']??null)&&($createdHandleStat['ino']??null)===($createdPathStat['ino']??null))@unlink($tmp);throw new RuntimeException('هویت فایل موقت JSON قابل تأیید نیست.');}
    try {
        if(PHP_OS_FAMILY!=='Windows'&&!@chmod($tmp,0600)) throw new RuntimeException('مجوز فایل خصوصی تنظیم نشد.');
        $offset=0;$jsonLength=strlen($json);while($offset<$jsonLength){$written=fwrite($h,substr($json,$offset));if(!is_int($written)||$written<1)throw new RuntimeException('ذخیره JSON کامل نشد.');$offset+=$written;}if(!fflush($h))throw new RuntimeException('ذخیره JSON کامل نشد.');
        if(function_exists('fsync')&&!@fsync($h))throw new RuntimeException('پایدارسازی فایل موقت JSON روی دیسک ناموفق بود.');
        $tempHandleStat=@fstat($h);$tempPathStat=@lstat($tmp);
        if(!is_array($tempHandleStat)||!is_array($tempPathStat)||(($tempHandleStat['mode']??0)&0170000)!==0100000||(($tempPathStat['mode']??0)&0170000)!==0100000||($tempHandleStat['dev']??null)!==($tempPathStat['dev']??null)||($tempHandleStat['ino']??null)!==($tempPathStat['ino']??null)||(int)($tempHandleStat['size']??-1)!==strlen($json)||(PHP_OS_FAMILY!=='Windows'&&(($tempHandleStat['mode']??0)&0777)!==0600))throw new RuntimeException('هویت، اندازه یا مجوز فایل موقت JSON قابل تأیید نیست.');
    }catch(Throwable $e){fclose($h);$current=@lstat($tmp);if(is_array($current)&&($current['dev']??null)===($createdHandleStat['dev']??null)&&($current['ino']??null)===($createdHandleStat['ino']??null))@unlink($tmp);throw $e;}
    fclose($h);
    if(!@rename($tmp,$path)){$failedTemp=@lstat($tmp);if(is_array($failedTemp)&&($failedTemp['dev']??null)===($tempHandleStat['dev']??null)&&($failedTemp['ino']??null)===($tempHandleStat['ino']??null))@unlink($tmp);throw new RuntimeException('ذخیره اتمیک JSON ناموفق بود.');}
    clearstatcache(true,$path);$published=@lstat($path);
    if(!is_array($published)||(($published['mode']??0)&0170000)!==0100000||($published['dev']??null)!==($tempHandleStat['dev']??null)||($published['ino']??null)!==($tempHandleStat['ino']??null)||(int)($published['size']??-1)!==strlen($json)||(PHP_OS_FAMILY!=='Windows'&&(($published['mode']??0)&0777)!==0600))throw new RuntimeException('هویت، اندازه یا مجوز فایل JSON پس از انتشار اتمیک قابل تأیید نیست.');
}

/** Reject shared index content unless its embedded owner matches this installation. */
function content_studio_shared_index_assert_site_owner(array $data,string $label):void {
    if(!isset($data['site_id'])||!is_string($data['site_id'])||!hash_equals(cms_order_chatgpt_site_id(),$data['site_id']))throw new RuntimeException($label.' فاقد مالکیت معتبر سایت جاری است؛ همگام‌سازی متوقف شد.');
}
function content_studio_topic_index_path():string{return content_studio_storage_root().'/topic-index.json';}
function content_studio_topic_normalize(string $value):string {
    $lower=function_exists('mb_strtolower')?mb_strtolower(trim($value),'UTF-8'):strtolower(trim($value));$value=strtr($lower,['ي'=>'ی','ى'=>'ی','ك'=>'ک',"\u{200c}"=>' ',"\u{200f}"=>' ']);
    $value=preg_replace('/[^\p{L}\p{N}]+/u',' ',$value)??'';
    return trim(preg_replace('/\s+/u',' ',$value)??'');
}
function content_studio_topic_signature(array $article):array {
    $title=content_studio_topic_normalize((string)($article['title']??''));
    $slug=content_studio_topic_normalize(str_replace('-',' ',(string)($article['slug']??'')));
    $focus=content_studio_topic_normalize((string)($article['focus_keyword']??''));
    $related=is_array($article['related_keywords']??null)?array_values(array_filter(array_map('content_studio_topic_normalize',array_values(array_filter($article['related_keywords'],'is_string'))),static fn($value)=>$value!=='')) : [];
    $headings=[];$bodies=[];
    foreach(($article['sections']??[])as$section){if(!is_array($section))continue;$headings[]=content_studio_topic_normalize((string)($section['heading']??''));$bodies[]=content_studio_topic_normalize((string)($section['body']??''));}
    $topic=trim(implode(' ',array_filter(array_merge([$title,$focus],$related,$headings),static fn($v)=>is_string($v)&&$v!=='')));
    $tokens=array_values(array_unique(array_filter(preg_split('/\s+/u',$topic)?:[],static fn($v)=>content_studio_text_length($v)>1)));
    sort($tokens);$tokens=array_slice($tokens,0,40);
    $full=trim(implode(' ',$headings).' '.implode(' ',$bodies));
    return ['title'=>$title,'slug'=>$slug,'focus_keyword'=>$focus,'tokens'=>$tokens,'content_hash'=>$full!==''?hash('sha256',$full):''];
}
function content_studio_topic_index_lock() {
    $dir=content_studio_storage_root();$path=$dir.'/topic-index.lock';
    if(is_link($dir)||!is_dir($dir)||is_link($path))throw new RuntimeException('مسیر قفل فهرست موضوعات معتبر نیست.');
    $before=@lstat($path);if($before!==false&&(($before['mode']??0)&0170000)!==0100000)throw new RuntimeException('نوع فایل قفل فهرست موضوعات معتبر نیست.');
    $handle=@fopen($path,'c+b');if(!is_resource($handle))throw new RuntimeException('قفل فهرست موضوعات ایجاد نشد.');
    try{
        $opened=@fstat($handle);$after=@lstat($path);
        if(!is_array($opened)||(($opened['mode']??0)&0170000)!==0100000||!is_array($after)||(($after['mode']??0)&0170000)!==0100000||($opened['dev']??null)!==($after['dev']??null)||($opened['ino']??null)!==($after['ino']??null))throw new RuntimeException('هویت فایل قفل فهرست موضوعات قابل تأیید نیست.');
        if(PHP_OS_FAMILY!=='Windows'){
            if(!@chmod($path,0600))throw new RuntimeException('مجوز خصوصی قفل فهرست موضوعات تنظیم نشد.');
            clearstatcache(true,$path);$mode=@fstat($handle);$verified=@lstat($path);
            if(!is_array($mode)||!is_array($verified)||($mode['dev']??null)!==($opened['dev']??null)||($mode['ino']??null)!==($opened['ino']??null)||($verified['dev']??null)!==($opened['dev']??null)||($verified['ino']??null)!==($opened['ino']??null)||(($mode['mode']??0)&0777)!==0600)throw new RuntimeException('مجوز خصوصی قفل فهرست موضوعات قابل تأیید نیست.');
        }
        if(!flock($handle,LOCK_EX))throw new RuntimeException('قفل فهرست موضوعات دریافت نشد.');
        return $handle;
    }catch(Throwable $e){fclose($handle);throw $e;}
}
function content_studio_topic_index_unlock($handle):void {
    if(is_resource($handle)){flock($handle,LOCK_UN);fclose($handle);}
}
function content_studio_topic_index_read():array {
    $lock=content_studio_topic_index_lock();
    try{return content_studio_topic_index_read_unlocked();}finally{content_studio_topic_index_unlock($lock);}
}
function content_studio_topic_index_validate(array $index):array {
    if(($index['schema']??null)!==1||!is_array($index['items']??null)||!array_is_list($index['items'])||count($index['items'])>100000)throw new RuntimeException('ساختار فهرست موضوعات معتبر نیست.');
    $seenFiles=[];
    foreach($index['items'] as$item){
        if(!is_array($item)||array_is_list($item))throw new RuntimeException('رکورد فهرست موضوعات معتبر نیست.');
        foreach(['title','slug','focus_keyword','content_hash','order_id','article_file','indexed_at']as$key)if(!is_string($item[$key]??null))throw new RuntimeException('فیلد رکورد فهرست موضوعات معتبر نیست.');
        if($item['title']===''||strlen($item['title'])>2048||strlen($item['slug'])>2048||strlen($item['focus_keyword'])>2048||strlen($item['content_hash'])>64||($item['content_hash']!==''&&preg_match('/\\A[a-f0-9]{64}\\z/D',$item['content_hash'])!==1)||strlen($item['order_id'])>191||strlen($item['article_file'])>255||$item['article_file']===''||strlen($item['indexed_at'])>64)throw new RuntimeException('مقادیر رکورد فهرست موضوعات معتبر نیست.');
        if(str_starts_with($item['article_file'],'cms:')){
            $cmsId=substr($item['article_file'],4);
            if($item['order_id']!=='cms-existing'||$cmsId===''||!cms_content_json_id_is_valid($cmsId))throw new RuntimeException('شناسه مقاله CMS در فهرست موضوعات معتبر نیست.');
        }else{
            if(preg_match('/\\A([0-9]{8}-[0-9]{6}-[a-f0-9]{8})-[0-9]{3}\\.json\\z/D',$item['article_file'],$fileMatch)!==1||$item['order_id']!==$fileMatch[1])throw new RuntimeException('شناسه فایل مقاله و سفارش در فهرست موضوعات همخوانی ندارد.');
        }
        if(isset($seenFiles[$item['article_file']]))throw new RuntimeException('شناسه فایل مقاله در فهرست موضوعات تکراری است.');
        $seenFiles[$item['article_file']]=true;
        if(!is_array($item['tokens']??null)||!array_is_list($item['tokens'])||count($item['tokens'])>40)throw new RuntimeException('کلیدواژه‌های فهرست موضوعات معتبر نیست.');
        foreach($item['tokens']as$token)if(!is_string($token)||$token===''||strlen($token)>256)throw new RuntimeException('کلیدواژه فهرست موضوعات معتبر نیست.');
    }
    return $index;
}
function content_studio_topic_index_read_unlocked():array {
    $path=content_studio_topic_index_path();
    if(is_file($path))return content_studio_topic_index_validate(content_studio_json_read($path,['schema'=>1,'items'=>[]]));
    $items=[];$files=glob(content_studio_storage_root().'/articles/*.json');
    if(!is_array($files))throw new RuntimeException('فهرست فایل‌های مقاله قابل خواندن نیست.');
    foreach($files as$file){
        $stat=@lstat($file);
        if(!is_array($stat)||(($stat['mode']??0)&0170000)!==0100000||is_link($file))throw new RuntimeException('یکی از فایل‌های بانک مقالات معتبر نیست؛ ساخت فهرست موضوعات متوقف شد.');
        $article=content_studio_json_read($file);$sig=content_studio_topic_signature($article);
        if($sig['title']!=='')$items[]=$sig+['order_id'=>(string)($article['order_id']??''),'article_file'=>basename($file),'indexed_at'=>gmdate(DATE_ATOM)];
    }
    $index=content_studio_topic_index_validate(['schema'=>1,'updated_at'=>gmdate(DATE_ATOM),'items'=>$items]);
    content_studio_json_write($path,$index);
    return $index;
}

function content_studio_topic_index_seed_cms(PDO $pdo):array {
    $lock=content_studio_topic_index_lock();
    try{return content_studio_topic_index_seed_cms_unlocked($pdo);}finally{content_studio_topic_index_unlock($lock);}
}
function content_studio_topic_index_seed_cms_unlocked(PDO $pdo):array {
    $index=content_studio_topic_index_read_unlocked();$byFile=[];
    foreach($index['items']as$item){
        $file=$item['article_file'];
        if(!str_starts_with($file,'cms:')&&!content_studio_article_is_deleted($file))$byFile[$file]=$item;
    }
    $total=cms_content_repository_count($pdo,'article','','all');$scanned=0;$seen=[];
    for($offset=0;$offset<$total;$offset+=100){
        $rows=cms_content_repository_list($pdo,'article',min(100,$total-$offset),$offset,'','all');
        if(!is_array($rows)||!array_is_list($rows))throw new RuntimeException('فهرست مقالات CMS ساختار معتبر ندارد؛ همگام‌سازی موضوعات متوقف شد.');
        $expected=min(100,$total-$offset);
        if(count($rows)!==$expected)throw new RuntimeException('تعداد مقالات CMS هنگام ساخت فهرست تغییر کرده یا ناقص است؛ همگام‌سازی موضوعات متوقف شد.');
        foreach($rows as$row){
            if(!is_array($row)||!is_string($row['public_id']??null)||$row['public_id']===''||!cms_content_json_id_is_valid($row['public_id']))throw new RuntimeException('شناسه یکی از مقالات CMS معتبر نیست؛ همگام‌سازی موضوعات متوقف شد.');
            $publicId=$row['public_id'];$file='cms:'.$publicId;
            if(isset($seen[$file]))throw new RuntimeException('شناسه تکراری مقاله در فهرست CMS دیده شد؛ همگام‌سازی موضوعات متوقف شد.');
            $seen[$file]=true;$scanned++;
            $full=cms_content_repository_find($pdo,$publicId);
            if(!is_array($full)||($full['content_type']??null)!=='article'||!is_array($full['source_document']??null))throw new RuntimeException('منبع یکی از مقالات CMS قابل تأیید نیست؛ همگام‌سازی موضوعات متوقف شد.');
            $doc=$full['source_document'];
            if(!is_array($doc['sections']??null)||!array_is_list($doc['sections']))throw new RuntimeException('ساختار بخش‌های یکی از مقالات CMS معتبر نیست؛ همگام‌سازی موضوعات متوقف شد.');
            $article=['title'=>(string)($full['title']??$doc['title']??''),'slug'=>(string)($full['slug']??''),'focus_keyword'=>(string)($full['seo_keyword']??''),'related_keywords'=>is_array($doc['related_keywords']??null)?$doc['related_keywords']:[],'sections'=>[]];
            foreach($doc['sections']as$section){
                if(!is_array($section))throw new RuntimeException('یکی از بخش‌های مقاله CMS معتبر نیست؛ همگام‌سازی موضوعات متوقف شد.');
                $article['sections'][]=['heading'=>(string)($section['heading']??''),'body'=>(string)($section['body']??strip_tags((string)($section['html']??'')))];
            }
            $sig=content_studio_topic_signature($article);
            if($sig['title']==='')throw new RuntimeException('عنوان یکی از مقالات CMS برای فهرست موضوعات خالی است؛ همگام‌سازی متوقف شد.');
            $sig['order_id']='cms-existing';$sig['article_file']=$file;$sig['indexed_at']=gmdate(DATE_ATOM);$byFile[$file]=$sig;
        }
    }
    if($scanned!==$total)throw new RuntimeException('همه مقالات CMS در فهرست موضوعات بررسی نشدند؛ همگام‌سازی متوقف شد.');
    $index['schema']=1;$index['updated_at']=gmdate(DATE_ATOM);$index['items']=array_values($byFile);
    $index=content_studio_topic_index_validate($index);
    content_studio_json_write(content_studio_topic_index_path(),$index);
    return $index;
}

function content_studio_topic_match(array $candidate,array $existing):?array {
    if(($candidate['title']??'')!==''&&($candidate['title']??'')===($existing['title']??''))return ['kind'=>'exact_title','score'=>1.0];
    if(($candidate['slug']??'')!==''&&($candidate['slug']??'')===($existing['slug']??''))return ['kind'=>'exact_slug','score'=>1.0];
    if(($candidate['content_hash']??'')!==''&&hash_equals((string)$candidate['content_hash'],(string)($existing['content_hash']??'')))return ['kind'=>'exact_content','score'=>1.0];
    $a=$candidate['tokens']??[];$b=$existing['tokens']??[];if(!is_array($a)||!is_array($b)||count($a)<3||count($b)<3)return null;
    $intersection=count(array_intersect($a,$b));$union=count(array_unique(array_merge($a,$b)));$score=$union>0?$intersection/$union:0.0;
    if($score>=0.72)return ['kind'=>'similar_topic','score'=>round($score,3)];
    return null;
}
function content_studio_topic_index_sync_state_path():string{return content_studio_storage_root().'/topic-index-sync.json';}
function content_studio_topic_index_sync_state_clear():void {
    $path=content_studio_topic_index_sync_state_path();$stat=@lstat($path);
    if($stat===false)return;
    if((($stat['mode']??0)&0170000)!==0100000||is_link($path))throw new RuntimeException('فایل وضعیت همگام‌سازی فهرست موضوعات معتبر نیست.');
    if(!@unlink($path))throw new RuntimeException('وضعیت همگام‌سازی فهرست موضوعات پس از انتشار پاک نشد.');
    clearstatcache(true,$path);if(@lstat($path)!==false)throw new RuntimeException('پاک‌شدن وضعیت همگام‌سازی فهرست موضوعات تأیید نشد.');
}
function content_studio_topic_index_publish_unlocked(array $index):void {
    $index=content_studio_topic_index_validate($index);
    $index['site_id']=cms_order_chatgpt_site_id();
    $itemsJson=json_encode($index['items'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    content_studio_json_write(content_studio_topic_index_sync_state_path(),['schema'=>1,'status'=>'pending','items_hash'=>hash('sha256',$itemsJson),'updated_at'=>gmdate(DATE_ATOM)]);
    $path=cms_order_chatgpt_remote_directory('content_studio','shared').'/topic-index.json';
    try{
        $current=content_studio_github_file_read($path);
        content_studio_shared_index_assert_site_owner($current['data'],'فهرست موضوعات GitHub');
        if(json_encode($current['data']['items']??[],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)=== $itemsJson){content_studio_topic_index_sync_state_clear();return;}
        content_studio_github_file_write($path,$index,'content-studio: update topic index',$current['sha']);
    }catch(RuntimeException $e){
        if(!str_contains($e->getMessage(),'پیدا نشد'))throw $e;
        content_studio_github_file_write($path,$index,'content-studio: create topic index');
    }
    content_studio_topic_index_sync_state_clear();
}
function content_studio_topic_index_publish(array $index):void {
    $lock=content_studio_topic_index_lock();
    try{$latest=content_studio_topic_index_read_unlocked();content_studio_topic_index_publish_unlocked($latest);}finally{content_studio_topic_index_unlock($lock);}
}
function content_studio_topic_index_upsert_unlocked(array $incoming):array {
    if(!array_is_list($incoming)||count($incoming)>100)throw new InvalidArgumentException('فهرست تغییرات موضوعات معتبر نیست.');
    $index=content_studio_topic_index_read_unlocked();$byFile=[];$incomingFiles=[];
    foreach($index['items']as$item)$byFile[$item['article_file']]=$item;
    foreach($incoming as$item){
        if(!is_array($item)||array_is_list($item)||!is_string($item['article_file']??null)||$item['article_file']==='')throw new InvalidArgumentException('شناسه مقاله در تغییرات فهرست موضوعات معتبر نیست.');
        $file=$item['article_file'];
        if(isset($incomingFiles[$file]))throw new InvalidArgumentException('شناسه مقاله در یک بسته تغییرات تکرار شده است.');
        $incomingFiles[$file]=true;$byFile[$file]=$item;
    }
    $index['schema']=1;$index['updated_at']=gmdate(DATE_ATOM);$index['items']=array_values($byFile);
    $index=content_studio_topic_index_validate($index);
    content_studio_json_write(content_studio_topic_index_path(),$index);
    content_studio_topic_index_publish_unlocked($index);
    return $index;
}
function content_studio_topic_index_upsert(array $incoming):array {
    $lock=content_studio_topic_index_lock();
    try{return content_studio_topic_index_upsert_unlocked($incoming);}finally{content_studio_topic_index_unlock($lock);}
}

function content_studio_topic_index_remove(string $articleFile):array {
    if($articleFile===''||strlen($articleFile)>255||str_contains($articleFile,'/')||str_contains($articleFile,chr(92))||str_contains($articleFile,chr(0)))throw new InvalidArgumentException('شناسه مقاله برای حذف از فهرست موضوعات معتبر نیست.');
    $lock=content_studio_topic_index_lock();
    try{
        $index=content_studio_topic_index_read_unlocked();$items=[];
        foreach($index['items']as$item)if(($item['article_file']??null)!==$articleFile)$items[]=$item;
        $index['schema']=1;$index['updated_at']=gmdate(DATE_ATOM);$index['items']=$items;
        $index=content_studio_topic_index_validate($index);
        content_studio_json_write(content_studio_topic_index_path(),$index);
        content_studio_topic_index_publish_unlocked($index);
        return $index;
    }finally{content_studio_topic_index_unlock($lock);}
}

function content_studio_config_path():string{return content_studio_storage_root().'/connection.json';}
function content_studio_config():array {
    $path = content_studio_config_path();
    $config = content_studio_json_read($path, ['schema'=>1,'site_url'=>'']);
    $stored = $config['token'] ?? '';
    $legacyToken = is_array($stored) ? cms_social_decrypt($stored) : (is_string($stored) ? $stored : '');
    if ($legacyToken !== '') cms_github_import_legacy_token($legacyToken);
    $legacyRepository = is_string($config['repository'] ?? null) ? trim($config['repository']) : '';
    $legacyBranch = is_string($config['branch'] ?? null) && trim($config['branch']) !== '' ? trim($config['branch']) : 'main';
    $central = cms_github_repository_settings();
    if ($central['repository'] === '' && $legacyRepository !== ''
        && preg_match('/\\A[a-zA-Z0-9_.-]+\\/[a-zA-Z0-9_.-]+\\z/D', $legacyRepository) === 1) {
        $githubConfig = cms_github_config_read();
        $githubConfig['repository'] = $legacyRepository;
        $githubConfig['branch'] = $legacyBranch;
        $githubConfig['repository_updated_at'] = gmdate(DATE_ATOM);
        cms_github_config_write($githubConfig);
    }
    unset($config['token'], $config['repository'], $config['branch']);
    $config['schema'] = 1;
    $config['site_url'] = is_string($config['site_url'] ?? null) ? $config['site_url'] : '';
    content_studio_json_write($path, $config);
    return $config;
}


function content_studio_article_public_url(array $article):string {
    $slug=$article['slug']??null;
    if(!is_string($slug)||!cms_content_slug_is_valid($slug)||strtolower($slug)!==$slug)throw new InvalidArgumentException('نامک مقاله برای ساخت پیوند عمومی معتبر نیست.');
    $siteConfig=content_studio_config();
    $siteUrl=rtrim((string)($siteConfig['site_url']??''),'/');
    if($siteUrl===''){
        $destination=content_studio_social_destination_config();
        $parts=parse_url((string)($destination['url']??''));
        if(is_array($parts)&&strtolower((string)($parts['scheme']??''))==='https'&&is_string($parts['host']??null)&&$parts['host']!=='')$siteUrl='https://'.$parts['host'].(isset($parts['port'])?':'.(int)$parts['port']:'');
    }
    if($siteUrl==='')throw new RuntimeException('نشانی اصلی سایت برای ساخت لینک مقاله در تنظیمات استودیو محتوا ثبت نشده است.');
    $basePath=defined('CMS_BASE_PATH')?trim((string)CMS_BASE_PATH,'/'):'';
    $path=($basePath!==''?'/'.$basePath:'').'/article/'.rawurlencode($slug);
    return $siteUrl.$path;
}
function content_studio_social_destination_path():string {
    return content_studio_storage_root().'/social-destination.json';
}
function content_studio_social_destination_config():array {
    $stored=content_studio_json_read(content_studio_social_destination_path(),['schema'=>1,'url'=>'','token'=>[],'channels'=>[]]);
    if(($stored['schema']??null)!==1||!is_string($stored['url']??null)||!is_array($stored['channels']??null))throw new RuntimeException('تنظیمات اتصال مرکز عملیات به سایت مقصد معتبر نیست.');
    $token=cms_social_decrypt(is_array($stored['token']??null)?$stored['token']:[]);
    return ['url'=>(string)$stored['url'],'token'=>$token,'channels'=>array_values(array_filter($stored['channels'],static fn($v):bool=>is_string($v))),'last_four'=>(string)($stored['last_four']??''),'updated_at'=>(string)($stored['updated_at']??'')];
}
function content_studio_social_destination_save(array $input):array {
    content_studio_storage_bootstrap();
    $current=content_studio_social_destination_config();
    $url=trim((string)($input['destination_url']??$current['url']));
    $token=trim((string)($input['destination_token']??''));
    $channels=$input['destination_channels']??[];
    if(!is_array($channels)||!array_is_list($channels))throw new InvalidArgumentException('فهرست شبکه‌های مقصد معتبر نیست.');
    $parts=parse_url($url);
    if(!is_array($parts)||!in_array(strtolower((string)($parts['scheme']??'')),['https','http'],true)||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||preg_match('/[\\x00-\\x20\\\\]/',$url)===1)throw new InvalidArgumentException('آدرس سایت مقصد باید URL معتبر HTTPS باشد.');
    $scheme=strtolower((string)$parts['scheme']);$host=strtolower((string)$parts['host']);
    if($scheme!=='https'&&!in_array($host,['localhost','127.0.0.1','::1'],true))throw new InvalidArgumentException('برای اتصال به سایت آنلاین فقط HTTPS مجاز است.');
    $url=rtrim($url,'/');
    $platforms=cms_social_platforms();$normalized=[];
    foreach($channels as$channel){if(!is_string($channel)||!isset($platforms[$channel]))throw new InvalidArgumentException('یکی از شبکه‌های انتخاب‌شده معتبر نیست.');if(!in_array($channel,$normalized,true))$normalized[]=$channel;}
    if($normalized===[])throw new InvalidArgumentException('حداقل یک شبکه اجتماعی برای ارسال به سایت مقصد انتخاب کن.');
    if($token===''&&$current['token']!=='')$token=$current['token'];
    if(preg_match('/\\A[a-f0-9]{64}\\z/D',$token)!==1)throw new InvalidArgumentException('کلید دریافت صف سایت مقصد باید یک کلید ۶۴ رقمی معتبر باشد.');
    $record=['schema'=>1,'url'=>$url,'token'=>cms_social_encrypt($token),'last_four'=>substr($token,-4),'channels'=>$normalized,'updated_at'=>gmdate(DATE_ATOM)];
    content_studio_json_write(content_studio_social_destination_path(),$record);
    return ['url'=>$url,'channels'=>$normalized,'last_four'=>$record['last_four'],'updated_at'=>$record['updated_at']];
}
function content_studio_social_destination_disconnect():void {
    content_studio_storage_bootstrap();
    content_studio_json_write(content_studio_social_destination_path(),[
        'schema'=>1,
        'url'=>'',
        'token'=>[],
        'last_four'=>'',
        'channels'=>[],
        'updated_at'=>gmdate(DATE_ATOM),
    ]);
}
function content_studio_social_destination_test():array {
    $config=content_studio_social_destination_config();
    if($config['url']===''||$config['token']==='')throw new RuntimeException('ابتدا آدرس و کلید سایت مقصد را ذخیره کن.');
    $handle=curl_init(rtrim($config['url'],'/').'/api/social-queue.php');
    if($handle===false)throw new RuntimeException('راه‌اندازی آزمایش اتصال سایت مقصد ناموفق بود.');
    curl_setopt_array($handle,[CURLOPT_HTTPGET=>true,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$config['token'],'Accept: application/json'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>30,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    $raw=curl_exec($handle);$status=(int)curl_getinfo($handle,CURLINFO_HTTP_CODE);$error=curl_error($handle);curl_close($handle);
    if(!is_string($raw)||$raw===''||strlen($raw)>16384)throw new RuntimeException('پاسخ آزمایش سایت مقصد قابل خواندن نیست: '.substr($error,0,180));
    $response=json_decode($raw,true);
    if(!is_array($response)||empty($response['ok'])||$status!==200)throw new RuntimeException('اتصال به سایت مقصد تأیید نشد (HTTP '.$status.').');
    $available=is_array($response['available_channels']??null)?$response['available_channels']:[];
    $missing=array_values(array_diff($config['channels'],$available));
    if($missing!==[])throw new RuntimeException('سایت مقصد برای این شبکه‌ها اتصال فعال ندارد: '.implode('،',$missing));
    return ['connected'=>true,'available_channels'=>$available,'checked_at'=>(string)($response['checked_at']??gmdate(DATE_ATOM))];
}
function content_studio_social_destination_enabled_channels():array {
    $config=content_studio_social_destination_config();
    return $config['url']!==''&&$config['token']!==''?$config['channels']:[];
}
function content_studio_assert_article_media_site_ownership(PDO $pdo,array $article):void {
    if(!cms_order_chatgpt_remote_record_belongs_to_site($article))throw new RuntimeException('مالکیت مقاله با سایت جاری تطبیق ندارد؛ استفاده از رسانه متوقف شد.');
    $state=is_array($article['state']??null)?$article['state']:[];
    $directories=cms_media_storage_directories();
    $privateRoots=[];
    foreach(['files','root'] as $key){
        $root=realpath($directories[$key]??'');
        if($root!==false)$privateRoots[$root]=true;
    }
    foreach(['website_image','social_image'] as $slot){
        if(!array_key_exists($slot,$state)||$state[$slot]===null)continue;
        $reference=$state[$slot];
        $publicId=is_array($reference)?($reference['public_id']??null):null;
        if(!is_string($publicId)||!cms_media_public_id_is_valid($publicId))throw new RuntimeException('شناسه رسانه مقاله معتبر نیست؛ استفاده از تصویر متوقف شد.');
        $media=cms_media_repository_find($pdo,$publicId);
        if(!is_array($media)||($media['public_id']??null)!==$publicId||!is_string($media['stored_name']??null))throw new RuntimeException('رسانه به کتابخانه خصوصی همین نصب تعلق ندارد؛ استفاده از آن متوقف شد.');
        $path=cms_media_resolve_stored_file($media['stored_name']);
        $real=realpath($path);$parent=$real===false?false:realpath(dirname($real));
        if($real===false||$parent===false||!isset($privateRoots[$parent])||is_link($path)||!is_file($real)||!is_readable($real))throw new RuntimeException('فایل رسانه خارج از فضای خصوصی نصب جاری است؛ استفاده از آن متوقف شد.');
        if(!in_array((string)($media['mime_type']??''),['image/jpeg','image/png','image/webp'],true))throw new RuntimeException('نوع رسانه مقاله معتبر نیست.');
    }
}
function content_studio_social_destination_deliver(PDO $pdo,array $article,string $articleFile,array $queueItem):array {
    content_studio_assert_article_media_site_ownership($pdo,$article);
    $config=content_studio_social_destination_config();
    if($config['url']===''||$config['token']==='')throw new RuntimeException('اتصال مرکز عملیات به سایت مقصد تنظیم نشده است.');
    $image=is_array($queueItem['image']??null)?$queueItem['image']:[];
    $publicId=$image['public_id']??null;
    if(!is_string($publicId)||!cms_media_public_id_is_valid($publicId))throw new InvalidArgumentException('شناسه تصویر شبکه اجتماعی معتبر نیست.');
    $media=cms_media_repository_find($pdo,$publicId);
    if(!is_array($media)||!is_string($media['stored_name']??null)||!is_string($media['mime_type']??null))throw new RuntimeException('تصویر شبکه اجتماعی در کتابخانه رسانه مرکز عملیات پیدا نشد.');
    $imagePath=cms_media_resolve_stored_file($media['stored_name']);
    if(!is_string($imagePath)||$imagePath===''||is_link($imagePath)||!is_file($imagePath)||!is_readable($imagePath))throw new RuntimeException('فایل تصویر شبکه اجتماعی در مسیر امن پیدا نشد.');
    $mime=(string)$media['mime_type'];
    if(!in_array($mime,['image/jpeg','image/png','image/webp'],true))throw new InvalidArgumentException('نوع تصویر شبکه اجتماعی برای ارسال مقصد پشتیبانی نمی‌شود.');
    $filename=(string)($media['original_name']??basename($imagePath));
    $channels=is_array($queueItem['channels']??null)?array_values($queueItem['channels']):[];
    $social=is_array($article['social']??null)?$article['social']:[];
    $schedule=(string)($queueItem['schedule_at']??'');
    $imageHash=hash_file('sha256',$imagePath);
    if(!is_string($imageHash))throw new RuntimeException('محاسبه شناسه تصویر برای ارسال مقصد ناموفق بود.');
    $articleUrl=content_studio_article_public_url($article);
    $socialTitle=trim((string)($article['social_title']??$article['title']??''));
    if($socialTitle==='')throw new RuntimeException('عنوان سوشال برای انتشار خالی است.');
    $sourceHash=hash('sha256',json_encode(['article_file'=>$articleFile,'title'=>(string)($article['title']??''),'social_title'=>$socialTitle,'article_url'=>$articleUrl,'schedule_at'=>$schedule,'channels'=>$channels,'social_content'=>$social,'image_sha256'=>$imageHash,'image_alt'=>(string)($image['alt_text']??'')],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    $payload=['schema_version'=>1,'source_id'=>'content-studio:'.$articleFile.':'.substr($sourceHash,0,12),'source_article'=>$articleFile,'source_hash'=>$sourceHash,'title'=>(string)($article['title']??''),'social_title'=>$socialTitle,'article_url'=>$articleUrl,'schedule_at'=>$schedule,'channels'=>$channels,'social_content'=>$social,'image'=>['filename'=>$filename,'mime_type'=>$mime,'alt_text'=>(string)($image['alt_text']??''),'sha256'=>$imageHash]];
    $endpoint=rtrim($config['url'],'/').'/api/social-queue.php';
    $curlFile=curl_file_create($imagePath,$mime,$filename);
    $handle=curl_init($endpoint);
    if($handle===false)throw new RuntimeException('راه‌اندازی اتصال به صف اجتماعی سایت مقصد ناموفق بود.');
    curl_setopt_array($handle,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>['payload'=>json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),'image'=>$curlFile],CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$config['token'],'Accept: application/json'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>120,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    $raw=curl_exec($handle);$status=(int)curl_getinfo($handle,CURLINFO_HTTP_CODE);$error=curl_error($handle);curl_close($handle);
    if(!is_string($raw)||$raw===''||strlen($raw)>32768)throw new RuntimeException('پاسخ سایت مقصد قابل خواندن نیست: '.substr($error,0,180));
    $response=json_decode($raw,true);
    if(!is_array($response)||empty($response['ok'])||!in_array($status,[200,201],true))throw new RuntimeException('ثبت صف در سایت مقصد ناموفق بود (HTTP '.$status.'): '.(is_string($response['message']??null)?substr($response['message'],0,500):'پاسخ نامعتبر'));
    $queueFile=$response['queue_file']??null;
    if(!is_string($queueFile)||preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}-social\\.json\\z/D',$queueFile)!==1)throw new RuntimeException('شناسه صف دریافتی از سایت مقصد معتبر نیست.');
    return ['queue_file'=>$queueFile,'status'=>(string)($response['status']??'queued'),'duplicate'=>!empty($response['duplicate']),'reactivated'=>!empty($response['reactivated']),'media_public_id'=>(string)($response['media_public_id']??''),'schedule_at'=>(string)($response['schedule_at']??$schedule),'source_hash'=>$sourceHash];
}

function content_studio_config_save(string $siteUrl=''):void {
    $siteUrl=trim($siteUrl);
    if($siteUrl!==''){
        $parts=parse_url($siteUrl);
        if(!is_array($parts)||strtolower((string)($parts['scheme']??''))!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||!in_array((string)($parts['path']??''),['','/'],true)||(int)($parts['port']??443)!==443||filter_var($siteUrl,FILTER_VALIDATE_URL)===false)throw new InvalidArgumentException('نشانی اصلی سایت باید یک دامنه HTTPS بدون مسیر اضافی باشد.');
        $siteUrl='https://'.strtolower((string)$parts['host']);
    }
    content_studio_json_write(content_studio_config_path(),['schema'=>1,'site_url'=>$siteUrl,'updated_at'=>gmdate(DATE_ATOM)]);
}
function content_studio_github_request(string $method,string $path,?array $payload=null):array {
    $result=cms_github_workspace_request(strtoupper($method),$path,$payload??[]);
    if(strtoupper($method)==='GET'&&$result===[])throw new RuntimeException('مسیر در GitHub پیدا نشد؛ پوشه یا فایل هنوز ایجاد نشده است.');
    return $result;
}
function content_studio_github_file_read(string $path):array {
    $file=content_studio_github_request('GET',$path);if(($file['type']??'')!=='file'||!isset($file['content']))throw new RuntimeException('فایل JSON در GitHub معتبر نیست.');
    $raw=base64_decode((string)$file['content'],true);if(!is_string($raw)||strlen($raw)>CONTENT_STUDIO_MAX_GITHUB_FILE_BYTES)throw new RuntimeException('حجم فایل GitHub باید کمتر از ۹۰۰ کیلوبایت باشد و محتوای فایل نیز باید در پاسخ API موجود باشد.');
    $data=json_decode($raw,true,48,JSON_THROW_ON_ERROR);if(!is_array($data)||array_is_list($data))throw new RuntimeException('ساختار فایل GitHub معتبر نیست.');
    return ['data'=>$data,'sha'=>(string)($file['sha']??'')];
}
function content_studio_github_file_write(string $path,array $data,string $message,?string $sha=null):array {
    $siteId=cms_order_chatgpt_site_id();
    if(preg_match('#\\Asites/'.preg_quote($siteId,'#').'/order-chatgpt/content_studio/(?:orders|status|deliveries|shared)/[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}\\.json\\z#D',$path)!==1
        ||($data['site_id']??null)!==$siteId
        ||(isset($data['module'])&&$data['module']!=='content_studio'))throw new InvalidArgumentException('ثبت فایل Content Studio فقط برای هویت نصب جاری مجاز است.');
    $existing=null;
    try{$existing=content_studio_github_file_read($path);}catch(RuntimeException $e){if(!str_contains($e->getMessage(),'پیدا نشد'))throw $e;}
    if($existing!==null){
        content_studio_shared_index_assert_site_owner($existing['data'],'فایل موجود Content Studio در GitHub');
        if($sha===null||$sha===''||!hash_equals($existing['sha'],$sha))throw new RuntimeException('نسخه فایل موجود Content Studio یا مالکیت آن قابل تأیید نیست؛ بازنویسی متوقف شد.');
    }elseif($sha!==null&&$sha!=='')throw new RuntimeException('نسخه فایل Content Studio برای به‌روزرسانی پیدا نشد.');
    $json=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";if(strlen($json)>CONTENT_STUDIO_MAX_GITHUB_FILE_BYTES)throw new InvalidArgumentException('هر فایل سفارش یا تحویل باید کمتر از ۹۰۰ کیلوبایت باشد.');$payload=['message'=>$message,'content'=>base64_encode($json)];
    if($existing!==null)$payload['sha']=$existing['sha'];return content_studio_github_request('PUT',$path,$payload);
}
function content_studio_github_directory(string $path):array {
    try{$items=content_studio_github_request('GET',$path);}catch(RuntimeException $e){if(str_contains($e->getMessage(),'پیدا نشد'))return[];throw$e;}
    if(!array_is_list($items))return[];return array_values(array_filter($items,static fn(array $i):bool=>($i['type']??'')==='file'&&str_ends_with((string)($i['name']??''),'.json')));
}
function content_studio_site_content_index_path():string{return content_studio_storage_root().'/content-index.json';}
function content_studio_site_content_index_seed(PDO $pdo):array {
    if(!defined('CMS_BASE_PATH'))throw new RuntimeException('مسیر پایه سایت برای ساخت فهرست پیوندها در دسترس نیست.');
    $config=content_studio_config();$siteUrl=rtrim((string)($config['site_url']??''),'/');$basePath=rtrim((string)CMS_BASE_PATH,'/');$items=[];$categories=[];$categoriesAvailable=function_exists('cms_content_category_tables_ready')&&cms_content_category_tables_ready($pdo);if($categoriesAvailable){foreach(cms_content_category_list($pdo)as$category){$categoryId=filter_var($category['id']??null,FILTER_VALIDATE_INT);if($categoryId===false||$categoryId<1||!is_string($category['name']??null)||trim($category['name'])===''||!is_string($category['slug']??null)||!is_string($category['description']??'')||content_studio_text_length((string)($category['description']??''))>2000)throw new RuntimeException('فهرست دسته‌بندی‌های CMS معتبر نیست؛ همگام‌سازی متوقف شد.');$categories[]=['id'=>$categoryId,'name'=>trim($category['name']),'slug'=>$category['slug'],'description'=>(string)($category['description']??'')];}}if(count($categories)>1000)throw new RuntimeException('تعداد دسته‌بندی‌های CMS از سقف فهرست مشترک بیشتر است؛ همگام‌سازی متوقف شد.');$limit=1000;$totals=['article'=>cms_content_repository_count($pdo,'article','','published'),'page'=>cms_content_repository_count($pdo,'page','','published')];$truncated=array_sum($totals)>$limit;
    foreach(['article','page']as$type){
        $total=$totals[$type];
        for($offset=0;$offset<$total;$offset+=100){
            if(count($items)>=$limit){$truncated=true;break 2;}
            $requested=min(100,$limit-count($items),$total-$offset);
            $rows=cms_content_repository_list($pdo,$type,$requested,$offset,'','published');
            if(!is_array($rows)||!array_is_list($rows)||count($rows)!==$requested)throw new RuntimeException('فهرست محتوای منتشرشده هنگام همگام‌سازی ناقص یا هم‌زمان در حال تغییر است؛ ساخت فهرست پیوندها متوقف شد.');
            foreach($rows as$row){
                if(!is_array($row)||!is_string($row['slug']??null)||!is_string($row['title']??null))throw new RuntimeException('رکورد محتوای منتشرشده برای ساخت فهرست پیوندها معتبر نیست.');
                $slug=$row['slug'];if(!cms_content_slug_is_valid($slug))throw new RuntimeException('نامک یکی از محتواهای منتشرشده معتبر نیست؛ فهرست پیوندها ناقص خواهد شد.');
                $path=$basePath.'/'.$type.'/'.rawurlencode($slug);
                $items[]=['content_type'=>$type,'title'=>$row['title'],'slug'=>$slug,'status'=>'published','path'=>$path,'url'=>$siteUrl!==''?$siteUrl.$path:$path,'updated_at'=>(string)($row['updated_at']??$row['published_at']??'')];
                if(count($items)>=$limit){break 2;}
            }
        }
    }
    usort($items,static fn(array $a,array $b):int=>strcmp((string)$a['content_type'].'|'.(string)$a['title'],(string)$b['content_type'].'|'.(string)$b['title']));
    $index=['schema'=>1,'site_id'=>cms_order_chatgpt_site_id(),'site_url'=>$siteUrl,'base_path'=>$basePath,'generated_at'=>gmdate(DATE_ATOM),'truncated'=>$truncated,'categories_available'=>$categoriesAvailable,'categories'=>$categories,'items'=>$items];
    content_studio_json_write(content_studio_site_content_index_path(),$index);return $index;
}
function content_studio_site_content_index_publish(array $index):void {
    $path=cms_order_chatgpt_remote_directory('content_studio','shared').'/content-index.json';
    try{$current=content_studio_github_file_read($path);content_studio_shared_index_assert_site_owner($current['data'],'فهرست محتوای سایت در GitHub');if(($current['data']['items']??[])===($index['items']??[])&&($current['data']['categories']??[])===($index['categories']??[])&&($current['data']['categories_available']??false)===($index['categories_available']??false)&&($current['data']['site_url']??'')===($index['site_url']??'')&&($current['data']['base_path']??'')===($index['base_path']??'')&&($current['data']['truncated']??false)===($index['truncated']??false))return;content_studio_github_file_write($path,$index,'content-studio: refresh published content inventory',$current['sha']);}
    catch(RuntimeException $e){if(!str_contains($e->getMessage(),'پیدا نشد'))throw $e;content_studio_github_file_write($path,$index,'content-studio: create published content inventory');}
}
function content_studio_registry_remote_path():string {
    return cms_order_chatgpt_remote_directory('content_studio','shared').'/content-registry.json';
}
function content_studio_text_length(string $value):int {
    if(function_exists('mb_strlen'))return mb_strlen($value,'UTF-8');
    $count=preg_match_all('/./us',$value);
    if($count===false)throw new InvalidArgumentException('متن UTF-8 معتبر نیست.');
    return$count;
}
function content_studio_registry_normalize(string $value):string {
    $value=function_exists('mb_strtolower')?mb_strtolower(trim($value),'UTF-8'):strtolower(trim($value));
    $value=strtr($value,['ي'=>'ی','ى'=>'ی','ك'=>'ک',"\u{200c}"=>' ',"\u{200f}"=>' ']);
    return trim(preg_replace('/\s+/u',' ',preg_replace('/[^\p{L}\p{N}]+/u',' ',$value)??'')??'');
}
/**
 * Build a compact cross-channel inventory. It records both private editorial
 * source paths and CMS draft/published paths without exporting article bodies.
 */
function content_studio_registry_build(array $topicIndex,array $contentIndex):array {
    $publishedBySlug=[];
    foreach(($contentIndex['items']??[]) as $item) {
        if(!is_array($item)||($item['content_type']??'')!=='article'||!is_string($item['slug']??null))continue;
        $publishedBySlug[$item['slug']]=$item;
    }
    $articles=[];$social=[];$localSlugs=[];
    foreach(content_studio_articles() as $article) {
        $file=(string)($article['_file']??'');
        if($file===''||!preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}\.json\z/D',$file))continue;
        $slug=(string)($article['slug']??'');$state=is_array($article['state']??null)?$article['state']:[];
        $draft=is_array($state['cms_draft']??null)?$state['cms_draft']:[];
        $published=$publishedBySlug[$slug]??null;
        $archived=!empty($article['feedback']['archived']);
        $status=$archived?'archived':(is_array($published)?'published':(!empty($draft['public_id'])?'draft':'generated'));
        $record=[
            'title'=>(string)($article['title']??''),
            'normalized_title'=>content_studio_registry_normalize((string)($article['title']??'')),
            'slug'=>$slug,
            'focus_keyword'=>(string)($article['focus_keyword']??''),
            'topic_tokens'=>content_studio_topic_signature($article)['tokens'],
            'content_hash'=>content_studio_topic_signature($article)['content_hash'],
            'status'=>$status,
            'order_id'=>(string)($article['order_id']??''),
            'article_file'=>$file,
            'source_path'=>'modules/content_studio/articles/'.$file,
            'draft_path'=>!empty($draft['public_id'])?'cms://content_items/'.(string)$draft['public_id']:null,
            'draft_status'=>(string)($draft['status']??''),
            'published_path'=>is_array($published)?(string)($published['path']??''):null,
            'published_url'=>is_array($published)?(string)($published['url']??''):null,
            'updated_at'=>(string)($article['received_at']??''),
            'archived'=>$archived,
        ];
        $articles[]=$record;if($slug!=='')$localSlugs[$slug]=true;
        $socialData=is_array($article['social']??null)?$article['social']:[];
        $queueName=substr($file,0,-5).'-social.json';
        $queuePath=content_studio_storage_root().'/queue/'.$queueName;
        $queue=is_file($queuePath)&&!is_link($queuePath)?content_studio_json_read($queuePath):[];
        foreach($socialData as $platform=>$entry) {
            if(!is_string($platform)||!isset(content_studio_social_platforms()[$platform]))continue;
            $caption=is_string($entry)?trim($entry):(is_array($entry)?trim((string)($entry['caption']??$entry['text']??$entry['content']??'')):'');
            if($caption==='')$caption=trim((string)($article['social_title']??''));
            if($caption==='')continue;
            $social[]=[
                'article_file'=>$file,'article_title'=>(string)($article['title']??''),'source_path'=>'modules/content_studio/articles/'.$file,
                'platform'=>$platform,'caption'=>$caption,
                'normalized_caption'=>content_studio_registry_normalize($caption),
                'caption_hash'=>hash('sha256',content_studio_registry_normalize($caption)),
                'status'=>(string)($queue['status']??'generated'),
                'queue_path'=>is_file($queuePath)&&!is_link($queuePath)?'modules/content_studio/queue/'.$queueName:null,
                'published_url'=>is_array($queue['results'][$platform]??null)?(string)($queue['results'][$platform]['url']??''):'',
                'provider_post_id'=>is_array($queue['results'][$platform]??null)?(string)($queue['results'][$platform]['provider_id']??''):'',
                'channel_status'=>is_array($queue['results'][$platform]??null)?(!empty($queue['results'][$platform]['ok'])?'published':(!empty($queue['results'][$platform]['uncertain'])?'needs_review':'failed')):(string)($queue['status']??'generated'),
                'scheduled_at'=>(string)($queue['schedule_at']??''),
                'updated_at'=>(string)($queue['updated_at']??$article['received_at']??''),
            ];
        }
    }
    // Include CMS articles created outside Content Studio as duplicate guards too.
    foreach(($topicIndex['items']??[]) as $item) {
        if(!is_array($item)||!is_string($item['article_file']??null)||!str_starts_with($item['article_file'],'cms:'))continue;
        $id=substr($item['article_file'],4);$slug=(string)($item['slug']??'');
        if($slug!==''&&isset($localSlugs[$slug]))continue;
        $published=$publishedBySlug[$slug]??null;
        $articles[]=[
            'title'=>(string)($item['title']??''),'normalized_title'=>content_studio_registry_normalize((string)($item['title']??'')),
            'slug'=>$slug,'focus_keyword'=>(string)($item['focus_keyword']??''),
            'topic_tokens'=>is_array($item['tokens']??null)?$item['tokens']:[],
            'content_hash'=>(string)($item['content_hash']??''),
            'status'=>is_array($published)?'published':'draft','order_id'=>'cms-existing',
            'article_file'=>(string)$item['article_file'],'source_path'=>'cms://content_items/'.$id,
            'draft_path'=>is_array($published)?null:'cms://content_items/'.$id,
            'draft_status'=>is_array($published)?'':'draft',
            'published_path'=>is_array($published)?(string)($published['path']??''):null,
            'published_url'=>is_array($published)?(string)($published['url']??''):null,
            'updated_at'=>(string)($item['indexed_at']??''),'archived'=>false,
        ];
    }
    usort($articles,static fn(array $a,array $b):int=>strcmp((string)($b['updated_at']??''),(string)($a['updated_at']??'')));
    usort($social,static fn(array $a,array $b):int=>strcmp((string)($b['updated_at']??''),(string)($a['updated_at']??'')));
    $articlesTruncated=count($articles)>3000;$socialPostsTruncated=count($social)>500;$contentInventoryTruncated=!empty($contentIndex['truncated']);
    $articles=array_slice($articles,0,3000);$social=array_slice($social,0,500);
    $truncated=$articlesTruncated||$socialPostsTruncated||$contentInventoryTruncated;
    $registry=['schema'=>1,'site_id'=>cms_order_chatgpt_site_id(),'generated_at'=>gmdate(DATE_ATOM),'site_url'=>(string)($contentIndex['site_url']??''),'initialized'=>true,'truncated'=>$truncated,'articles_truncated'=>$articlesTruncated,'social_posts_truncated'=>$socialPostsTruncated,'content_inventory_truncated'=>$contentInventoryTruncated,'articles'=>$articles,'social_posts'=>$social];
    $json=json_encode($registry,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    while(strlen($json)>850000&&$social!==[]) {$social=array_slice($social,0,max(0,count($social)-max(1,(int)ceil(count($social)/10))));$socialPostsTruncated=true;$truncated=true;$registry['social_posts']=$social;$registry['social_posts_truncated']=true;$registry['truncated']=true;$json=json_encode($registry,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    while(strlen($json)>850000&&$articles!==[]) {$articles=array_slice($articles,0,max(0,count($articles)-max(1,(int)ceil(count($articles)/10))));$articlesTruncated=true;$truncated=true;$registry['articles']=$articles;$registry['articles_truncated']=true;$registry['truncated']=true;$json=json_encode($registry,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    if(strlen($json)>850000)throw new RuntimeException('فهرست محتوای تولیدشده از حد مجاز فایل مشترک بیشتر است؛ همگام‌سازی امن انجام نشد.');
    return $registry;
}
function content_studio_registry_publish(array $registry):void {
    $path=content_studio_registry_remote_path();
    try {
        $current=content_studio_github_file_read($path);
        content_studio_shared_index_assert_site_owner($current['data'],'Registry محتوای مشترک GitHub');
        $same=($current['data']['articles']??null)===($registry['articles']??null)
            &&($current['data']['social_posts']??null)===($registry['social_posts']??null)
            &&($current['data']['site_url']??'')===($registry['site_url']??'')
            &&($current['data']['initialized']??false)===($registry['initialized']??false)
            &&($current['data']['truncated']??false)===($registry['truncated']??false)
            &&($current['data']['articles_truncated']??false)===($registry['articles_truncated']??false)
            &&($current['data']['social_posts_truncated']??false)===($registry['social_posts_truncated']??false)
            &&($current['data']['content_inventory_truncated']??false)===($registry['content_inventory_truncated']??false);
        if($same)return;
        content_studio_github_file_write($path,$registry,'content-studio: refresh generated content registry',$current['sha']);
    } catch(RuntimeException $e) {
        if(!str_contains($e->getMessage(),'پیدا نشد'))throw $e;
        content_studio_github_file_write($path,$registry,'content-studio: create generated content registry');
    }
}
/** Publish the local editorial and URL indexes before the worker exposes an article order. */
function content_studio_publish_shared_indexes(?PDO $pdo = null): array {
    $pdo = $pdo ?? cms_auth_db();
    content_studio_storage_bootstrap();
    $topicIndex = content_studio_topic_index_seed_cms($pdo);
    content_studio_topic_index_publish($topicIndex);
    $contentIndex = content_studio_site_content_index_seed($pdo);
    content_studio_site_content_index_publish($contentIndex);
    $feedbackLock=content_studio_feedback_index_lock();
    try{$feedbackIndex=content_studio_feedback_index_seed_unlocked();content_studio_feedback_index_publish($feedbackIndex);}
    finally{content_studio_feedback_index_unlock($feedbackLock);}
    // The registry is the readiness marker; publish it only after every dependency is available.
    $registry = content_studio_registry_build($topicIndex, $contentIndex);
    content_studio_registry_publish($registry);
    return ['topics' => count($topicIndex['items'] ?? []), 'content' => count($contentIndex['items'] ?? []), 'categories' => count($contentIndex['categories'] ?? []), 'categories_available' => !empty($contentIndex['categories_available']), 'content_truncated' => !empty($contentIndex['truncated']), 'registry_articles' => count($registry['articles']), 'registry_social_posts' => count($registry['social_posts']), 'registry_truncated' => !empty($registry['truncated']), 'registry_initialized' => !empty($registry['initialized']), 'social_posts_truncated' => !empty($registry['social_posts_truncated']), 'content_inventory_truncated' => !empty($registry['content_inventory_truncated']), 'feedback_items' => count($feedbackIndex['items'] ?? [])];
}
function content_studio_translation_targets_validate(array $targets):array {
    if(!array_is_list($targets)||count($targets)>10)throw new InvalidArgumentException('فهرست زبان‌های ترجمه معتبر نیست.');
    $validated=[];
    foreach($targets as$locale){
        if(!is_string($locale)||preg_match('/\A[a-z]{2,3}(?:-[A-Z]{2}|-[0-9]{3})?\z/D',$locale)!==1||in_array($locale,$validated,true))throw new InvalidArgumentException('کد زبان ترجمه نامعتبر یا تکراری است.');
        $validated[]=$locale;
    }
    return$validated;
}
function content_studio_delivery_string_list_validate(mixed $value,int $maxItems,int $maxLength,string $label):array {
    if(!is_array($value)||!array_is_list($value)||count($value)>$maxItems)throw new InvalidArgumentException($label.' معتبر نیست.');
    $validated=[];
    foreach($value as$item){
        if(!is_string($item)||preg_match('//u',$item)!==1||trim($item)===''||content_studio_text_length($item)>$maxLength||in_array(trim($item),$validated,true))throw new InvalidArgumentException($label.' دارای مقدار خالی، تکراری یا نامعتبر است.');
        $validated[]=trim($item);
    }
    return$validated;
}
function content_studio_delivery_category_ids_validate(mixed $value,PDO $pdo):array {
    if(!is_array($value)||!array_is_list($value)||count($value)>50)throw new InvalidArgumentException('فهرست شناسه‌های دسته‌بندی معتبر نیست.');
    $ids=[];
    foreach($value as$id){
        if(!is_int($id)||$id<1||in_array($id,$ids,true))throw new InvalidArgumentException('شناسه دسته‌بندی باید عدد صحیح مثبت و غیرتکراری باشد.');
        $ids[]=$id;
    }
    if(!function_exists('cms_content_category_validate_ids'))throw new RuntimeException('اعتبارسنجی دسته‌بندی‌های CMS در دسترس نیست.');
    return cms_content_category_validate_ids($pdo,'article',$ids);
}
function content_studio_order_reference_path(string $file):string {
    if(!in_array($file,['WRITING_RULES.md','PRODUCTION_WORKFLOW.md'],true))throw new InvalidArgumentException('نام فایل مرجع سفارش معتبر نیست.');
    $sharedDirectory=cms_order_chatgpt_remote_directory('content_studio','shared');
    $root=dirname($sharedDirectory);
    if($root===''||$root==='.'||$root==='/')throw new RuntimeException('مسیر ریشه مستندات Content Studio معتبر نیست.');
    return $root.'/'.$file;
}
function content_studio_order_id():string{return gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));}
function content_studio_order_category_inventory(PDO $pdo):array {
    if(!function_exists('cms_content_category_tables_ready')||!cms_content_category_tables_ready($pdo)||!function_exists('cms_content_category_list'))throw new RuntimeException('جدول دسته‌بندی‌های CMS آماده نیست؛ سفارش مقاله بدون فهرست کامل دسته‌ها ساخته نمی‌شود.');
    $rows=cms_content_category_list($pdo);
    if(!is_array($rows)||!array_is_list($rows)||count($rows)>1000)throw new RuntimeException('فهرست کامل دسته‌بندی‌ها قابل تأیید نیست؛ سفارش مقاله متوقف شد.');
    $items=[];$seen=[];
    foreach($rows as $row){
        if(!is_array($row))throw new RuntimeException('یکی از دسته‌بندی‌های CMS ساختار معتبر ندارد.');
        $id=filter_var($row['id']??null,FILTER_VALIDATE_INT);
        $name=is_string($row['name']??null)?trim($row['name']):'';
        $slug=is_string($row['slug']??null)?trim($row['slug']):'';
        $description=is_string($row['description']??null)?trim($row['description']):'';
        if($id===false||$id<1||isset($seen[$id])||$name===''||content_studio_text_length($name)>300||$slug===''||content_studio_text_length($slug)>500||content_studio_text_length($description)>2000)throw new RuntimeException('شناسه، نام، نشانی یا توضیح یکی از دسته‌بندی‌ها معتبر نیست.');
        $seen[$id]=true;
        $items[]=['id'=>$id,'name'=>$name,'slug'=>$slug,'description'=>$description];
    }
    return ['schema_version'=>1,'source'=>'content_categories','complete'=>true,'count'=>count($items),'items'=>$items];
}


function content_studio_order_internal_link_opportunities(array $contentItems,array $seoAnalysis,bool $inventoryTruncated=false):array {
    $rows=is_array($seoAnalysis['page_query_rows']??null)&&array_is_list($seoAnalysis['page_query_rows'])?$seoAnalysis['page_query_rows']:[];
    $snapshotId=is_string($seoAnalysis['snapshot_id']??null)?$seoAnalysis['snapshot_id']:'';
    $normalizeUrl=static function(mixed $value):?string {
        if(!is_string($value)||trim($value)===''||strlen($value)>2048)return null;
        $parts=parse_url(trim($value));
        if(!is_array($parts)||!is_string($parts['scheme']??null)||!in_array(strtolower($parts['scheme']),['http','https'],true)
            ||!is_string($parts['host']??null)||$parts['host']===''||isset($parts['user'])||isset($parts['pass']))return null;
        $scheme=strtolower($parts['scheme']);
        $host=strtolower(rtrim($parts['host'],'.'));
        $port=isset($parts['port'])&&!($scheme==='https'&&(int)$parts['port']===443)&&!($scheme==='http'&&(int)$parts['port']===80)?':'.(int)$parts['port']:'';
        $path=rawurldecode(is_string($parts['path']??null)?$parts['path']:'/'); 
        if(preg_match('//u',$path)!==1)return null;
        $path='/'.trim($path,'/');
        if($path!=='/')$path=rtrim($path,'/');
        return $host.$port.$path;
    };
    $inventory=[];
    foreach($contentItems as $item){
        if(!is_array($item)||!in_array($item['content_type']??null,['article','page'],true)
            ||($item['status']??'published')!=='published'||!is_string($item['title']??null)
            ||trim($item['title'])===''||!is_string($item['slug']??null)||trim($item['slug'])===''||!is_string($item['url']??null))continue;
        $key=$normalizeUrl($item['url']);
        if($key===null)continue;
        $inventory[$key]=[
            'content_type'=>$item['content_type'],
            'title'=>trim($item['title']),
            'slug'=>$item['slug'],
            'url'=>$item['url'],
            'supporting_queries'=>[],
            '_impressions'=>0,
            '_clicks'=>0,
        ];
    }
    foreach($rows as $row){
        if(!is_array($row)||!is_string($row['page_url']??null)||!is_string($row['query']??null)||trim($row['query'])==='')continue;
        $key=$normalizeUrl($row['page_url']);
        if($key===null||!isset($inventory[$key]))continue;
        $query=trim($row['query']);
        $clicks=is_numeric($row['clicks']??null)?max(0,(int)$row['clicks']):0;
        $impressions=is_numeric($row['impressions']??null)?max(0,(int)$row['impressions']):0;
        $ctr=is_numeric($row['ctr_percent']??null)?max(0.0,(float)$row['ctr_percent']):0.0;
        $position=is_numeric($row['average_position']??null)?max(0.0,(float)$row['average_position']):0.0;
        $duplicate=false;
        foreach($inventory[$key]['supporting_queries'] as $existing){if(($existing['query']??'')===$query){$duplicate=true;break;}}
        if($duplicate)continue;
        $inventory[$key]['supporting_queries'][]=[
            'query'=>$query,'clicks'=>$clicks,'impressions'=>$impressions,
            'ctr_percent'=>round($ctr,2),'average_position'=>round($position,2),
        ];
        $inventory[$key]['_impressions']+=$impressions;
        $inventory[$key]['_clicks']+=$clicks;
    }
    $items=array_values(array_filter($inventory,static fn(array $item):bool=>$item['supporting_queries']!==[]));
    foreach($items as &$item){
        usort($item['supporting_queries'],static fn(array $a,array $b):int=>($b['impressions']<=>$a['impressions'])?:($b['clicks']<=>$a['clicks']));
        $item['supporting_queries']=array_slice($item['supporting_queries'],0,5);
    }
    unset($item);
    usort($items,static fn(array $a,array $b):int=>($b['_impressions']<=>$a['_impressions'])?:($b['_clicks']<=>$a['_clicks']));
    $items=array_slice($items,0,50);
    foreach($items as &$item){unset($item['_impressions'],$item['_clicks']);}
    unset($item);
    $rowsTruncated=!empty($seoAnalysis['page_query_rows_truncated']);
    $complete=$rows!==[]&&!$inventoryTruncated&&!$rowsTruncated;
    $limitations=[];
    if($rows===[])$limitations[]='گزارش گوگل داده ترکیبی صفحه و عبارت جست‌وجو ندارد؛ لینک داخلی مبتنی بر حدس ساخته نشد.';
    if($inventoryTruncated)$limitations[]='فهرست محتوای منتشرشده CMS محدود یا بریده است؛ پوشش همه مقصدهای ممکن تضمین نمی‌شود.';
    if($rowsTruncated)$limitations[]='ردیف‌های صفحه و عبارت گزارش گوگل بریده شده‌اند؛ تطبیق لینک داخلی کامل نیست.';
    if($rows!==[]&&$items===[])$limitations[]='هیچ URL گزارش‌شده‌ای با URL محتوای منتشرشده CMS تطبیق دقیق نداشت؛ مقصد لینک ساخته نشد.';
    return [
        'schema_version'=>1,
        'source'=>'google_search_console_page_queries_and_cms_published_inventory',
        'available'=>$items!==[],
        'complete'=>$complete,
        'snapshot_id'=>$snapshotId,
        'inventory_item_count'=>count($contentItems),
        'page_query_rows_analyzed'=>(int)($seoAnalysis['page_query_rows_analyzed']??count($rows)),
        'count'=>count($items),
        'items'=>$items,
        'limitations'=>$limitations,
    ];
}


function content_studio_create_order(int $quantity,string $contentType,string $notes,array $translationTargets=[],?string $orderId=null,?int $slotNumber=null,?string $archivePreviousOrderId=null):array {
    if($quantity!==1||$contentType!=='both'||strlen($notes)>4000||preg_match('//u',$notes)!==1)throw new InvalidArgumentException('مشخصات سفارش معتبر نیست.');
    $translationTargets=content_studio_translation_targets_validate($translationTargets);
    $pdo=cms_auth_db();
    $categoryInventory=content_studio_order_category_inventory($pdo);
    $contentIndex=content_studio_site_content_index_seed($pdo);
    $id=$orderId??content_studio_order_id();
    if(!cms_order_chatgpt_id_valid($id))throw new InvalidArgumentException('شناسه سفارش معتبر نیست.');
    $socialPlatforms=content_studio_social_enabled_channels();
    if($socialPlatforms===[])$socialPlatforms=array_keys(content_studio_social_platforms());
    if($slotNumber!==null&&($slotNumber<1||$slotNumber>5))throw new InvalidArgumentException('شماره جایگاه سفارش معتبر نیست.');
    $remoteFilename=$slotNumber!==null?'content-studio-'.$slotNumber.'.json':null;
    $googleReportsContext = cms_seo_report_get_safe();
    if ($archivePreviousOrderId !== null && ($slotNumber === null || !cms_order_chatgpt_id_valid($archivePreviousOrderId))) throw new InvalidArgumentException('شناسه سفارش قبلی برای آرشیو معتبر نیست.');
    $order=[
        'schema_version'=>1,
        'site_id'=>cms_order_chatgpt_site_id(),
        'module'=>'content_studio',
        'order_id'=>$id,
        'request_id'=>$remoteFilename!==null?substr($remoteFilename,0,-5):$id,
        'display_id'=>$remoteFilename!==null?substr($remoteFilename,0,-5):null,
        'remote_order_filename'=>$remoteFilename,
        'status'=>'open',
        'created_at'=>gmdate(DATE_ATOM),
        'quantity'=>$quantity,
        'content_type'=>$contentType,
        'translation_targets'=>$translationTargets,
        'social_platforms'=>$socialPlatforms,
        'social_policy'=>['instruction'=>'نقش تو دبیر شبکه‌های اجتماعی و تیترنویس ژورنالیستی برند آکام‌پک است. برای هر مقاله فقط یک تیتر مستقل، ژورنالیستی، دقیق و مکث‌آفرین بساز؛ عنوان مقاله یا عنوان سئو را کپی یا خلاصه نکن. تیتر باید از مسئله واقعی مخاطب و محتوای مقاله بیرون بیاید و با زاویه‌های متنوعی مانند پرسش حرفه‌ای، هشدار مستند، موقعیت ملموس کسب‌وکار، نکته کمتر دیده‌شده، مقایسه واقعی یا خبر/فایده کاربردی نوشته شود؛ قالب‌ها را در سفارش‌های متوالی تکرار نکن. حداکثر ۱۲۰ نویسه؛ ایموجی مرتبط و کم‌تعداد فقط در صورت تناسب و حداکثر یک مورد، نه اجباری. هیچ کپشن، CTA، متن توضیحی یا نسخه جداگانه برای شبکه‌ها تولید نکن. تنها خروجی اجتماعی افزون بر social_title، یک شیء مشترک social با دقیقاً چهار هشتگ مشخص و مرتبط در hashtags است. CMS متن انتشار را می‌سازد: تیتر ژورنالیستی، سپس «مشاهده در سایت:» و پیوند کامل همان مقاله؛ فقط اینستاگرام چهار هشتگ را زیر پیوند می‌گیرد و تلگرام، بله، ایتا و روبیکا فقط تیتر و پیوند را دریافت می‌کنند. هشتگ‌ها را بدون # یا با # به‌صورت چهار رشته مستقل برگردان؛ CMS آن‌ها را یکدست می‌کند. از هشتگ عمومی، بی‌ربط یا تکرار همیشگی نام برند دوری کن. لینک را نساز؛ CMS آن را از نامک نهایی مقاله و مسیر canonical می‌سازد و مسیر فارسی را فقط یک بار UTF-8 percent-encode می‌کند. متن باید مستند به مقاله و واقعیت‌های برند باشد؛ درباره کشش، مقاومت، ضخامت، صرفه‌جویی، ایمنی، تماس غذایی، قیمت، تخفیف، استاندارد، ظرفیت تولید یا صادرات عدد و ادعای تأییدنشده نساز. فوریت جعلی، وعده اغراق‌آمیز و کلیک‌بیت ممنوع است.'],

        'social_duplicate_index_file'=>content_studio_registry_remote_path(),
        'writing_rules_file'=>content_studio_order_reference_path('WRITING_RULES.md'),
        'production_workflow_file'=>content_studio_order_reference_path('PRODUCTION_WORKFLOW.md'),
        'duplicate_index_file'=>cms_order_chatgpt_remote_directory('content_studio','shared').'/topic-index.json',
        'content_inventory_file'=>cms_order_chatgpt_remote_directory('content_studio','shared').'/content-index.json',
        'content_registry_file'=>content_studio_registry_remote_path(),
        'registry_policy'=>['instruction'=>'content_registry_file فقط وقتی معتبر است که initialized=true باشد؛ اگر false یا غایب است، تولید را متوقف کن. اگر social_posts_truncated=true است، بخشی از سابقه در متن قابل مشاهده مدل نیست؛ این محدودیت را در seo_audit اعلام کن و بدان که importer کپشن‌ها را با آرشیو کامل محلی تطبیق می‌دهد. اگر articles_truncated=true است، برای بررسی موضوع از topic-index کامل استفاده کن. اگر content_inventory_truncated=true است، لینک داخلی نساز.'],
        'duplicate_policy'=>[
            'exact'=>'reject identical normalized title, slug or full-content hash',
            'similarity'=>'review and reject topic-token Jaccard similarity >= 0.72',
            'instruction'=>'موضوع و نیت جست‌وجو را با duplicate_index_file و سابقه مقاله‌ها مقایسه کن؛ نتایج وب و صفحات واقعی مرتبط را نیز بررسی کن تا زاویه رقبا و خلأ محتوایی روشن شود؛ متن، ساختار و مثال رقبا را کپی یا بازنویسی سطحی نکن؛ مقاله باید پاسخ و ارزش افزوده متمایز داشته باشد.'
        ],
        'feedback_index_file'=>cms_order_chatgpt_remote_directory('content_studio','shared').'/feedback-index.json',
        'google_reports_context'=>$googleReportsContext,
        'available_categories'=>$categoryInventory,
        'internal_link_opportunities'=>content_studio_order_internal_link_opportunities(
            is_array($contentIndex['items']??null)?$contentIndex['items']:[],
            is_array($googleReportsContext['seo_keyword_analysis']??null)?$googleReportsContext['seo_keyword_analysis']:[],
            !empty($contentIndex['truncated'])
        ),
        'editorial_policy'=>['instruction'=>'writing_rules_file و production_workflow_file مرجع واحد قواعد نگارش و روند اجرا هستند؛ تحقیق وب و سئوی پایه از جمله focus_keyword، related_keywords، seo_title، meta_description و slug باید در مرحله مقاله‌نویسی تا حد امکان تکمیل شود. seo_audit وضعیت واقعی تحقیق، تمایز، کلیدواژه، متادیتا و موارد ناقص/نیازمند بازبینی را ثبت کند؛ ماژول سئو بعداً موارد ناقص را نهایی می‌کند؛ امتیاز SEO یا رتبه تضمینی نساز.'],
        'notes'=>trim($notes),
        'delivery_file'=>$remoteFilename!==null?cms_order_chatgpt_remote_directory('content_studio','deliveries').'/'.$remoteFilename:cms_order_chatgpt_remote_directory('content_studio','deliveries').'/'.$id.'.json',
        'expected_delivery_path'=>$remoteFilename!==null?cms_order_chatgpt_remote_directory('content_studio','deliveries').'/'.$remoteFilename:cms_order_chatgpt_remote_directory('content_studio','deliveries').'/'.$id.'.json',
        'status_path'=>$remoteFilename!==null?cms_order_chatgpt_remote_directory('content_studio','status').'/'.$remoteFilename:cms_order_chatgpt_remote_directory('content_studio','status').'/'.$id.'.json',
        'order_path'=>$remoteFilename!==null?cms_order_chatgpt_remote_directory('content_studio','orders').'/'.$remoteFilename:cms_order_chatgpt_remote_directory('content_studio','orders').'/'.$id.'.json',
        'contract'=>'content-studio-delivery-v1'
    ];
    if ($archivePreviousOrderId !== null) {
        $order['_kaveh_archive_previous_order_id'] = $archivePreviousOrderId;
        $order['_kaveh_archive_previous_slot'] = $slotNumber;
    }
    $googleReportsInstruction='ابتدا google_reports_context و فیلد seo_keyword_analysis را کامل بخوان. seo_keyword_analysis از تمام ردیف‌های عبارت‌های جست‌وجوی موجود در جدیدترین snapshot ساخته شده است؛ همه keywords را بررسی کن، فقط چند ردیف اول را نخوان و فهرست را به نمونه محدود نکن. سقف دریافت فعلی برای queries و page_queries برابر ۱۰۰۰ ردیف است؛ اگر query_rows_truncated یا page_query_rows_truncated فعال بود، محدودیت پوشش را در seo_audit ثبت کن. ارتباط معنایی تک‌تک عبارت‌ها را با محصولات، خدمات و هدف واقعی سایت بررسی کن؛ عبارت نامرتبط یا مبهم را از فهرست حذف نکن، اما آن را موضوع مقاله یا کلیدواژه هدف قرار نده و برای بازبینی ارتباط در seo_audit مشخص کن. reports[0] و snapshot_id آن جدیدترین گزارش و تنها مبنای اصلی تصمیم‌گیری است؛ چهار گزارش بعدی فقط برای مقایسه روندها هستند. تاریخ گزارش، بازه آماری و snapshot_id را در هر پیشنهاد مرتبط ذکر کن. کلیدواژه‌های دارای نمایش بدون کلیک، نرخ کلیک پایین نسبت به موقعیت، فرصت بهبود جایگاه و عبارت‌های دارای عملکرد خوب را جداگانه ارزیابی کن؛ اعداد clicks، impressions، ctr_percent و average_position را عیناً و بدون تبدیل ساختگی استفاده کن. اگر query_rows_truncated یا page_query_rows_truncated برابر true است، سقف دریافت و ناقص‌بودن پوشش را در seo_audit اعلام کن و هرگز فهرست را کاملِ کل جست‌وجوهای گوگل معرفی نکن. اولویت‌های ارائه‌شده غربال‌گری داخلی‌اند، نه حجم جست‌وجو یا قصد جست‌وجو. برای انتخاب موضوع مقاله، شکاف محتوایی، صفحات قوی، ضعف تعامل، مسیرهای کاربر و فرصت‌های لینک‌سازی داخلی فقط از شواهد موجود استفاده کن؛ نبود داده و محدودیت‌ها را صریح اعلام کن و علت یا نتیجه نساز. اگر available=false است، صریحاً اعلام کن که گزارش معتبر در دسترس نیست و هیچ نتیجه‌ای را به گوگل نسبت نده. ';
    $categoryInstruction='فیلد available_categories در همین سفارش، فهرست کامل و مستقیم دسته‌بندی‌های ثبت‌شده در جدول content_categories است. complete باید true باشد و count باید دقیقاً با تعداد items برابر باشد. پیش از انتخاب دسته، تمام items را از ابتدا تا انتها بخوان؛ هیچ دسته‌ای را به‌دلیل طول فهرست، شباهت نام یا توضیح کوتاه نادیده نگیر و فهرست را خلاصه نکن. برای هر گزینه هم name و هم description و slug را بررسی کن و موضوع و هدف جست‌وجوی مقاله را با همه گزینه‌ها بسنج. فقط پس از مقایسه تمام دسته‌ها بهترین دسته اصلی را انتخاب کن؛ category_ids باید شناسه عددی واقعی از available_categories.items باشد، نه نام، slug یا شناسه حدسی. اگر فهرست ناقص، خالی یا complete=false بود، دسته نساز و موضوع را در seo_audit برای بررسی انسانی علامت بزن. همین فهرست در content_inventory_file.categories نیز وجود دارد؛ اختلاف دو منبع را گزارش کن و هیچ‌کدام را حدس نزن. ';
    $internalLinkInstruction='فیلد internal_link_opportunities را کامل بخوان. این فهرست فقط مقصدهایی را دارد که URL آن‌ها با محتوای منتشرشده CMS همان سایت تطبیق دقیق داشته و برای آن‌ها عبارت و داده واقعی Search Console ثبت شده است. پیش از نگارش، موضوع و نیت مقاله را با supporting_queries و عنوان مقصدها مقایسه کن و فقط لینک‌های واقعاً مرتبط را با anchor طبیعی در متن قرار بده؛ لینک‌های نامرتبط را کنار بگذار. URL را دقیقاً همان‌طور که در سفارش آمده استفاده کن و آن را نساز، کوتاه نکن یا تغییر نده. اگر available=false، complete=false یا فهرست خالی است، از content_inventory_file فقط برای یافتن مقصدهای مرتبط دیگر استفاده کن و فقط URLهای دقیق آن را مجاز بدان؛ اگر inventory هم ناقص یا بریده است، لینک داخلی نساز و محدودیت را در seo_audit ثبت کن. لینک داخلی باید در متن مفید و طبیعی باشد، نه صرفاً برای افزایش تعداد لینک. ';
    $instructions=$categoryInstruction.$googleReportsInstruction.$internalLinkInstruction.'ابتدا content_registry_file، duplicate_index_file، content_inventory_file و feedback_index_file را از مسیرهای دقیق سفارش بخوان؛ فایل مفقود یا ناخوانا را فهرست خالی فرض نکن؛ اگر Registry.initialized=true نیست، تحویل ready نده؛ اگر social_posts_truncated=true است، محدودیت سابقه قابل مشاهده را در seo_audit اعلام کن. اگر content_inventory_file.truncated=true است، لینک داخلی نساز؛ category_ids را فقط از شناسه‌های واقعی content_inventory_file.categories انتخاب کن و اگر categories_available=false یا دسته مرتبطی نیست، آرایه خالی بفرست؛ tags نساز. اگر articles_truncated=true است، topic-index را مرجع کامل ضدتکرار موضوع قرار بده. writing_rules_file و production_workflow_file را بخوان و اجرا کن؛ اسناد SOCIAL_CONTENT_STANDARDS.md، SOCIAL_AND_IMAGES.md، TOPICS_AND_TITLES.md و SOCIAL_PUBLISHING_QUICK_REFERENCE.md را نیز از reference_documents سفارش بخوان و در مرحله تیترنویسی و ساخت social_title دقیقاً اعمال کن؛ اگر سندی در دسترس نبود، این محدودیت را در seo_audit ثبت کن و قالب قدیمی کپشن‌محور را به‌کار نبر. پیش از نگارش، نیت جست‌وجو و کلیدواژه اصلی/مرتبط را تعیین کن؛ اگر جست‌وجوی وب در دسترس است، عبارت‌ها را جست‌وجو کن، صفحات واقعی منابع و نتایج مرتبط را بازبینی کن، خلأ محتوایی و زاویه رقبا را بشناس و مقاله‌ای اصیل و متمایز بنویس؛ متن رقبا را کپی یا بازنویسی سطحی نکن. اگر وب در دسترس نبود، صریحاً در seo_audit ثبت کن و تحقیق انجام‌نشده را ادعا نکن. از ابتدا مقاله را سئو‌محور بنویس و focus_keyword، related_keywords، seo_title، meta_description و slug را تا حد امکان تکمیل کن؛ slug باید از عنوان نهایی مقاله مشتق شود، واژه‌های فارسی را حفظ کند و فقط فاصله‌ها/نشانه‌های غیرمجاز را به خط تیره تبدیل کند؛ URL را خودت نساز و encode نکن، CMS از slug نهایی مسیر canonical را می‌سازد و مسیر فارسی را یک‌بار encode می‌کند. کلیدواژه طبیعی باشد و تکرار مصنوعی ممنوع است. ماژول سئو بعداً موارد ناقص را ممیزی و نهایی می‌کند، اما سئوی پایه را عمداً ناقص نگذار. دقیقاً quantity مقاله بساز. برای هر مقاله فقط یک social_title مستقل، دقیق و ژورنالیستی با حداکثر ۱۲۰ نویسه بنویس؛ آن را از عنوان مقاله یا عنوان سئو کپی نکن. زاویه‌های پرسشی، هشدار مستند، موقعیت ملموس مخاطب، نکته کاربردی، مقایسه واقعی و تیتر خبری را متناسب با مقاله بچرخان و از تکرار الگو در سفارش‌های متوالی پرهیز کن؛ ایموجی مرتبط حداکثر یک مورد و فقط در صورت تناسب است. social فقط یک شیء مشترک شامل hashtags با دقیقاً چهار هشتگ مرتبط باشد؛ caption و cta و متن جداگانه برای شبکه‌ها تولید نکن. CMS هنگام انتشار تیتر ژورنالیستی را می‌فرستد و زیر آن «مشاهده در سایت:» و پیوند کامل همان مقاله را قرار می‌دهد؛ فقط اینستاگرام چهار هشتگ را زیر پیوند دریافت می‌کند و تلگرام، بله، ایتا و روبیکا فقط تیتر و پیوند مقاله را دریافت می‌کنند. URL را اختراع یا percent-encode نکن؛ CMS پیوند canonical را از نامک نهایی مقاله می‌سازد و مسیر فارسی را دقیقاً یک‌بار UTF-8 percent-encode می‌کند. تیتر و زاویه سوشال را در سفارش‌های متوالی تکرار نکن؛ منابع واقعی استفاده‌شده را در external_links ثبت کن؛ URL داخلی را فقط عیناً از محتوای منتشرشده content_inventory_file بردار و هیچ لینک یا ادعای factual نساز. خروجی را مطابق قرارداد content-studio-delivery-v1 در delivery_file ثبت کن؛ تا تکمیل همه خروجی‌ها و کنترل کیفیت، status را ready اعلام نکن. وضعیت تحقیق، سئو، محدودیت‌ها و موارد نیازمند بازبینی انسانی را در seo_audit گزارش کن.';
    cms_order_chatgpt_queue_local('content_studio',$id,$order,['title'=>'تولید مقاله و محتوای شبکه‌های اجتماعی','instructions'=>$instructions]);
    return$order;
}


function content_studio_requeue_legacy_failed_order(string $orderId): bool {
    if (!cms_order_chatgpt_id_valid($orderId)) return false;
    $lock = content_studio_batch_lock();
    try {
        $state = content_studio_batch_state_read();
        $position = array_search($orderId, $state['order_ids'] ?? [], true);
        if (!is_int($position) || ($state['status'] ?? '') !== 'active') return false;
        $orderPath = cms_order_chatgpt_local_path('orders', 'content_studio', $orderId);
        if (is_link($orderPath) || !is_file($orderPath)) return false;
        $local = cms_order_chatgpt_json_read($orderPath);
        if (($local['status'] ?? '') !== 'send_failed' || !empty($local['local_outbox'])) return false;
        content_studio_create_order(1, 'both', '', [], $orderId, $position + 1);
        $state['github_published'] = array_values(array_filter($state['github_published'] ?? [], static fn($id) => $id !== $orderId));
        $state['github_failed'] = array_values(array_filter($state['github_failed'] ?? [], static fn($id) => $id !== $orderId));
        content_studio_batch_state_write($state);
        return true;
    } finally {
        content_studio_batch_unlock($lock);
    }
}


function content_studio_update_order_transport(string $orderId, string $transportStatus): bool {
    if (!in_array($transportStatus, ['queued', 'sent', 'send_failed'], true)
        || !cms_order_chatgpt_id_valid($orderId)) return false;
    $lock = content_studio_batch_lock();
    try {
        $state = content_studio_batch_state_read();
        if (!in_array($orderId, $state['order_ids'] ?? [], true)) return false;
        $published = is_array($state['github_published'] ?? null) ? $state['github_published'] : [];
        $failed = is_array($state['github_failed'] ?? null) ? $state['github_failed'] : [];
        $published = array_values(array_filter($published, static fn($id) => $id !== $orderId));
        $failed = array_values(array_filter($failed, static fn($id) => $id !== $orderId));
        if ($transportStatus === 'sent') $published[] = $orderId;
        if ($transportStatus === 'send_failed') $failed[] = $orderId;
        $state['github_published'] = array_values(array_unique($published));
        $state['github_failed'] = array_values(array_unique($failed));
        $state['github_last_transport_at'] = gmdate(DATE_ATOM);
        content_studio_batch_state_write($state);
        return true;
    } finally {
        content_studio_batch_unlock($lock);
    }
}

function content_studio_slot_settings_path():string{return content_studio_storage_root().'/slot-settings.json';}
function content_studio_slot_settings():array {
    $settings=content_studio_json_read(content_studio_slot_settings_path(),['schema'=>1,'capacity'=>5,'publish_time'=>'11:00','timezone'=>'Asia/Tehran']);
    $publishTime=is_string($settings['publish_time']??null)&&preg_match('/\\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\\z/D',$settings['publish_time'])===1
        ? $settings['publish_time'] : '11:00';
    return ['schema'=>1,'capacity'=>5,'publish_time'=>$publishTime,'timezone'=>'Asia/Tehran'];
}
function content_studio_slot_settings_save(array $input):array {
    $publishTime=$input['publish_time']??null;
    if(!is_string($publishTime)||preg_match('/\\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\\z/D',$publishTime)!==1) {
        throw new InvalidArgumentException('ساعت انتشار باید در قالب ۲۴ساعته HH:MM وارد شود.');
    }
    $lock=content_studio_batch_lock();
    try {
        $settings=['schema'=>1,'capacity'=>5,'publish_time'=>$publishTime,'timezone'=>'Asia/Tehran','updated_at'=>gmdate(DATE_ATOM)];
        content_studio_json_write(content_studio_slot_settings_path(),$settings);
        return $settings;
    } finally { content_studio_batch_unlock($lock); }
}
/**
 * Keep exactly five independent one-article production slots available.
 * Delivered articles continue occupying a slot until completion, archive or deletion.
 */
function content_studio_batch_state_path():string{return content_studio_storage_root().'/production-batch.json';}
function content_studio_batch_lock() {
    $path=content_studio_storage_root().'/production-batch.lock';
    if(is_link(dirname($path))||!is_dir(dirname($path))||is_link($path))throw new RuntimeException('مسیر قفل چرخه تولید معتبر نیست.');
    $handle=@fopen($path,'c+b');
    if(!is_resource($handle))throw new RuntimeException('قفل چرخه تولید ایجاد نشد.');
    $opened=@fstat($handle);$entry=@lstat($path);
    if(!is_array($opened)||!is_array($entry)||(($opened['mode']??0)&0170000)!==0100000||(($entry['mode']??0)&0170000)!==0100000||($opened['dev']??null)!==($entry['dev']??null)||($opened['ino']??null)!==($entry['ino']??null)){
        fclose($handle);throw new RuntimeException('هویت قفل چرخه تولید قابل تأیید نیست.');
    }
    if(PHP_OS_FAMILY!=='Windows'&&(!@chmod($path,0600)||((@fileperms($path)?:0)&0777)!==0600)){
        fclose($handle);throw new RuntimeException('مجوز خصوصی قفل چرخه تولید تأیید نشد.');
    }
    clearstatcache(true,$path);$verified=@lstat($path);$handleStat=@fstat($handle);
    if(!is_array($verified)||!is_array($handleStat)||($verified['dev']??null)!==($opened['dev']??null)||($verified['ino']??null)!==($opened['ino']??null)||($handleStat['ino']??null)!==($opened['ino']??null)||(PHP_OS_FAMILY!=='Windows'&&(($verified['mode']??0)&0777)!==0600)){
        fclose($handle);throw new RuntimeException('هویت یا مجوز قفل چرخه تولید پس از تنظیم قابل تأیید نیست.');
    }
    if(!flock($handle,LOCK_EX|LOCK_NB)){fclose($handle);throw new RuntimeException('چرخه تولید دیگری در حال اجراست؛ چند لحظه بعد دوباره تلاش کنید.');}
    return $handle;
}
function content_studio_batch_unlock($handle):void {
    if(is_resource($handle)){@flock($handle,LOCK_UN);fclose($handle);}
}
function content_studio_batch_state_read():array {
    $path=content_studio_batch_state_path();
    if(!file_exists($path)&&!is_link($path))return ['schema_version'=>1,'status'=>'idle','batch_id'=>'','order_ids'=>[],'created_at'=>'','updated_at'=>'','completed_batches'=>[]];
    if(is_link($path)||!is_file($path))throw new RuntimeException('فایل وضعیت چرخه تولید معتبر نیست.');
    $state=content_studio_json_read($path);
    if(($state['schema_version']??null)!==1||!in_array($state['status']??null,['idle','creating','publishing','active','finalizing'],true)||!is_array($state['order_ids']??null)||!array_is_list($state['order_ids'])||count($state['order_ids'])>5)throw new RuntimeException('ساختار وضعیت چرخه تولید معتبر نیست.');
    $seen=[];
    foreach($state['order_ids'] as $id){
        if(!is_string($id)||preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/D',$id)!==1||isset($seen[$id]))throw new RuntimeException('شناسه سفارش در چرخه تولید معتبر یا یکتا نیست.');
        $seen[$id]=true;
    }
    if(!is_array($state['completed_batches']??[] )||!array_is_list($state['completed_batches']??[])||count($state['completed_batches']??[])>50)throw new RuntimeException('تاریخچه چرخه تولید معتبر نیست.');
    if($state['status']!=='idle'){
        if(!is_string($state['batch_id']??null)||preg_match('/\A[a-f0-9]{16}\z/D',$state['batch_id'])!==1||!is_string($state['created_at']??null)||!content_studio_deleted_at_is_valid($state['created_at']))throw new RuntimeException('شناسه یا زمان چرخه فعال معتبر نیست.');
        if(in_array($state['status'],['publishing','active','finalizing'],true)&&count($state['order_ids'])!==5)throw new RuntimeException('چرخه انتشار یا ثبت نهایی باید دقیقاً پنج شناسه سفارش داشته باشد.');
    }
    foreach(['github_published','github_failed'] as $field){
        $values=$state[$field]??[];
        if(!is_array($values)||!array_is_list($values)||count($values)>5)throw new RuntimeException('فهرست وضعیت ارسال GitHub معتبر نیست.');
        $resultIds=[];
        foreach($values as $id){
            if(!is_string($id)||!in_array($id,$state['order_ids'],true)||isset($resultIds[$id]))throw new RuntimeException('شناسه وضعیت GitHub خارج از چرخه جاری یا تکراری است.');
            $resultIds[$id]=true;
        }
    }
    if(count($state['order_ids'])===5&&in_array($state['status'],['publishing','active','finalizing'],true)){
        foreach($state['order_ids'] as $slot=>$orderId){
            if(!is_string($orderId)||!cms_order_chatgpt_id_valid($orderId))continue;
            $localPath=cms_order_chatgpt_local_path('orders','content_studio',$orderId);
            if(is_link($localPath)||!is_file($localPath))continue;
            $local=cms_order_chatgpt_json_read($localPath);
            $filename='content-studio-'.($slot+1).'.json';
            $orderPath=cms_order_chatgpt_remote_directory('content_studio','orders').'/'.$filename;
            $deliveryPath=cms_order_chatgpt_remote_directory('content_studio','deliveries').'/'.$filename;
            if(($local['remote_order_filename']??null)!==$filename||($local['order_path']??null)!==$orderPath||($local['delivery_path']??null)!==$deliveryPath){
                cms_order_chatgpt_update_local_order('content_studio',$orderId,['remote_order_filename'=>$filename,'order_path'=>$orderPath,'delivery_path'=>$deliveryPath]);
            }
            $outboxPath=cms_order_chatgpt_private_root().'/outbox/content_studio/'.$orderId.'.json';
            if(is_link($outboxPath))throw new RuntimeException('فایل صف سفارش قدیمی برای مهاجرت نام معتبر نیست.');
            if(is_file($outboxPath)){
                $package=content_studio_json_read($outboxPath);
                if(($package['module']??null)!=='content_studio'||($package['order_id']??null)!==$orderId)throw new RuntimeException('شناسه فایل صف با سفارش چرخه جاری همخوانی ندارد.');
                $package['display_id']='content-studio-'.($slot+1);$package['remote_order_filename']=$filename;
                $package['order_path']=$orderPath;$package['expected_delivery_path']=$deliveryPath;$package['delivery_file']=$deliveryPath;
                $package['status_path']=cms_order_chatgpt_remote_directory('content_studio','status').'/'.$filename;
                content_studio_json_write($outboxPath,$package);
            }
        }
    }
    return $state;
}
function content_studio_batch_assert_article_mutable(string $file,bool $allowActiveBatch=false):void {
    $path=content_studio_article_path($file);
    if(is_link($path)||!is_file($path))return;
    $article=content_studio_json_read($path);
    $batch=content_studio_batch_state_read();
    if(!$allowActiveBatch&&in_array($batch['status']??'',['active','finalizing'],true)&&in_array((string)($article['order_id']??''),$batch['order_ids']??[],true))throw new RuntimeException('مقاله متعلق به چرخه پنج‌تایی فعال است؛ حذف آن فقط از مسیر «حذف و سفارش مجدد» مجاز است.');
}
function content_studio_batch_state_write(array $state):void {
    $state['schema_version']=1;$state['updated_at']=gmdate(DATE_ATOM);
    content_studio_json_write(content_studio_batch_state_path(),$state);
}
function content_studio_batch_publish_orders(array $state,?array $onlyOrderIds=null):array {
    if(count($state['order_ids']??[])!==5)throw new RuntimeException('برای ثبت پنج سفارش مستقل باید دقیقاً پنج شناسه معتبر وجود داشته باشد.');
    $selectedIds=$onlyOrderIds===null?array_values($state['order_ids']):array_values(array_unique($onlyOrderIds));
    if($selectedIds===[])return ['published'=>[],'failed'=>[],'pending'=>[]];
    foreach($selectedIds as $id)if(!is_string($id)||!in_array($id,$state['order_ids'],true))throw new InvalidArgumentException('شناسه سفارش انتخاب‌شده متعلق به چرخه فعال نیست.');
    $localById=[];
    foreach(cms_order_chatgpt_local_orders('content_studio') as $local){
        $id=$local['order_id']??null;
        if(is_string($id))$localById[$id]=$local;
    }
    $published=[];
    $pending=[];
    foreach($selectedIds as $id){
        $local=$localById[$id]??null;
        if(!is_array($local)||!empty($local['local_outbox'])||!in_array(($local['status']??''),['pending','delivery_received','completed','needs_revision'],true)){
            $pending[]=$id;
        }else{
            $published[]=$id;
        }
    }
    $state['github_published']=array_values(array_unique(array_merge(
        array_values(array_filter(is_array($state['github_published']??null)?$state['github_published']:[],static fn($id)=>!in_array($id,$selectedIds,true))),
        $published
    )));
    $state['github_failed']=array_values(array_filter(
        is_array($state['github_failed']??null)?$state['github_failed']:[],
        static fn($id)=>!in_array($id,$selectedIds,true)
    ));
    $state['github_queued_at']=gmdate(DATE_ATOM);
    content_studio_batch_state_write($state);
    return ['published'=>[],'failed'=>[],'pending'=>$pending,'queued'=>$pending];
}
function content_studio_batch_order_id(array $state,int $slot):string {
    $batchId=$state['batch_id']??null;$createdAt=$state['created_at']??null;
    if(!is_string($batchId)||preg_match('/\A[a-f0-9]{16}\z/D',$batchId)!==1||!is_string($createdAt)||!content_studio_deleted_at_is_valid($createdAt)||$slot<1||$slot>5)throw new InvalidArgumentException('مشخصات شناسه قطعی سفارش چرخه معتبر نیست.');
    try{$created=new DateTimeImmutable($createdAt);}catch(Throwable $e){throw new InvalidArgumentException('زمان شروع چرخه برای ساخت شناسه سفارش معتبر نیست.',0,$e);}
    $prefix=$created->setTimezone(new DateTimeZone('UTC'))->format('Ymd-His');
    return $prefix.'-'.substr(hash('sha256',$batchId.':'.$slot),0,8);
}

function content_studio_batch_archive_previous_cycle_files(array $state):void {
    // GitHub archival is intentionally deferred to the central publisher.
    // Local batch generation must never perform remote requests.
}
function content_studio_batch_generate_locked(array $state):array {
    $history=is_array($state['completed_batches']??null)?$state['completed_batches']:[];
    $previousBatch=$history!==[]?$history[count($history)-1]:[];
    $previousOrderIds=is_array($previousBatch['order_ids']??null)?array_values($previousBatch['order_ids']):[];
    if($previousOrderIds!==[]&&count($previousOrderIds)!==5)throw new RuntimeException('شناسه‌های چرخه قبلی برای آرشیو امن کامل نیستند.');
    foreach($previousOrderIds as $previousId)if(!is_string($previousId)||!cms_order_chatgpt_id_valid($previousId))throw new RuntimeException('شناسه یکی از سفارش‌های چرخه قبلی برای آرشیو معتبر نیست.');
    $state['status']='creating';
    $state['batch_id']=$state['batch_id']?:bin2hex(random_bytes(8));
    $state['created_at']=$state['created_at']?:gmdate(DATE_ATOM);
    $state['order_ids']=is_array($state['order_ids']??null)?array_values($state['order_ids']):[];
    content_studio_batch_state_write($state);
    while(count($state['order_ids'])<5){
        $slot=count($state['order_ids'])+1;
        $state['order_ids'][]=content_studio_batch_order_id($state,$slot);
        content_studio_batch_state_write($state);
    }
    $localById=[];
    foreach(cms_order_chatgpt_local_orders('content_studio') as $local){
        $id=$local['order_id']??null;
        if(is_string($id))$localById[$id]=$local;
    }
    foreach($state['order_ids'] as $slot=>$id){
        $previousId=$previousOrderIds[$slot]??null;
        if(!isset($localById[$id])) {
            content_studio_create_order(1,'both','',[],$id,$slot+1,is_string($previousId)?$previousId:null);
        } elseif(is_string($previousId)) {
            // Recover a prior interrupted generation if the local order exists
            // but its deferred archive metadata was not yet persisted.
            $outboxPath=cms_order_chatgpt_private_root().'/outbox/content_studio/'.$id.'.json';
            if(!is_link($outboxPath)&&is_file($outboxPath)){
                $package=cms_order_chatgpt_json_read($outboxPath);
                if(empty($package['_kaveh_archive_previous_order_id'])){
                    $package['_kaveh_archive_previous_order_id']=$previousId;
                    $package['_kaveh_archive_previous_slot']=$slot+1;
                    cms_order_chatgpt_json_write($outboxPath,$package);
                }
            }
        }
    }
    $state['status']='publishing';
    content_studio_batch_state_write($state);
    $result=content_studio_batch_publish_orders($state);
    $state=content_studio_batch_state_read();
    $state['status']='active';
    content_studio_batch_state_write($state);
    return ['state'=>$state,'github'=>$result];
}
function content_studio_batch_start():array {
    $lock=content_studio_batch_lock();
    try{
        $state=content_studio_batch_state_read();
        if(($state['status']??'idle')==='active'){
            $localIds=[];foreach(cms_order_chatgpt_local_orders('content_studio') as $local){$id=$local['order_id']??null;if(is_string($id))$localIds[$id]=true;}
            $missing=false;
            foreach($state['order_ids'] as $slot=>$id){if(isset($localIds[$id]))continue;content_studio_create_order(1,'both','',[],$id,$slot+1);$missing=true;}
            if(($state['github_failed']??[])!==[]||$missing)return ['state'=>$state,'github'=>content_studio_batch_publish_orders($state),'already_started'=>true];
            return ['state'=>$state,'github'=>['published'=>[],'failed'=>[]],'already_started'=>true];
        }
        if(!in_array($state['status'],['idle','creating','publishing'],true))throw new RuntimeException('چرخه فعلی هنوز نهایی نشده است.');
        if(($state['status']??'idle')==='idle'){
            $legacyArticles=array_values(array_filter(content_studio_articles(),static fn(array $a):bool=>empty($a['state']['completed_at'])&&empty($a['feedback']['archived'])&&empty($a['feedback']['deleted'])));
            $legacyOrders=array_values(array_filter(cms_order_chatgpt_local_orders('content_studio'),static fn(array $o):bool=>!in_array(($o['status']??''),['cancelled','rejected','completed','superseded'],true)));
            if($legacyArticles!==[]||$legacyOrders!==[]){
                $ids=[];
                foreach($legacyArticles as $article){$id=$article['order_id']??null;if(is_string($id)&&preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/D',$id)===1)$ids[$id]=true;}
                foreach($legacyOrders as $order){$id=$order['order_id']??null;if(is_string($id)&&preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/D',$id)===1)$ids[$id]=true;}
                if(count($ids)!==5)throw new RuntimeException('سفارش‌های قدیمی استودیو محتوا شناسایی شدند؛ برای جلوگیری از حذف یا سفارش تکراری، ابتدا باید چرخه قدیمی تعیین تکلیف شود.');
                $state['order_ids']=array_keys($ids);$state['batch_id']=bin2hex(random_bytes(8));$state['created_at']=gmdate(DATE_ATOM);$state['status']='active';
                content_studio_batch_state_write($state);
                $github=content_studio_batch_publish_orders($state);
                return ['state'=>content_studio_batch_state_read(),'github'=>$github,'adopted_legacy'=>true];
            }
            $state['order_ids']=[];$state['batch_id']=bin2hex(random_bytes(8));$state['created_at']=gmdate(DATE_ATOM);
        }
        return content_studio_batch_generate_locked($state);
    }finally{content_studio_batch_unlock($lock);}
}
/**
 * Replace one active production slot without reusing its previous order identity.
 * Previous GitHub packages are archived before the readable slot filename is reused.
 */
function content_studio_batch_replace_slot(int $slot,?string $articleFile=null):array {
    if($slot<1||$slot>5)throw new InvalidArgumentException('شماره جایگاه باید بین ۱ تا ۵ باشد.');
    $batchLock=content_studio_batch_lock();$queueLock=null;$orderLock=null;
    try{
        $queueLock=content_studio_queue_control_lock();
        $state=content_studio_batch_state_read();
        if(($state['status']??'')!=='active'||count($state['order_ids']??[])!==5)throw new RuntimeException('فقط جایگاه‌های چرخه فعال پنج‌تایی قابل جایگزینی هستند.');
        $oldId=$state['order_ids'][$slot-1];
        $orderPath=cms_order_chatgpt_local_path('orders','content_studio',$oldId);
        if(is_link($orderPath)||!is_file($orderPath))throw new RuntimeException('سفارش فعلی این جایگاه پیدا نشد.');
        $local=cms_order_chatgpt_json_read($orderPath);
        if(in_array(($local['status']??''),['cancelled','rejected'],true))throw new RuntimeException('سفارش لغوشده یا ردشده قابل جایگزینی نیست.');
        if($articleFile!==null&&$articleFile!==''){
            $articlePath=content_studio_article_path($articleFile);
            if(is_link($articlePath)||!is_file($articlePath))throw new InvalidArgumentException('مقاله این جایگاه پیدا نشد.');
            $article=content_studio_json_read($articlePath);
            if(($article['order_id']??null)!==$oldId)throw new InvalidArgumentException('مقاله انتخاب‌شده متعلق به سفارش این جایگاه نیست.');
            $articleState=is_array($article['state']??null)?$article['state']:[];
            if(is_array($articleState['cms_draft']??null)||trim((string)($articleState['website_schedule_at']??''))!==''||trim((string)($articleState['social_schedule_at']??''))!=='')throw new InvalidArgumentException('این مقاله پیش‌نویس یا زمان‌بندی انتشار دارد؛ ابتدا وضعیت انتشار آن را تعیین تکلیف کنید.');
            $base=substr($articleFile,0,-5);
            foreach(['website','social'] as $type){$queuePath=content_studio_storage_root().'/queue/'.$base.'-'.$type.'.json';if(@lstat($queuePath)!==false)throw new InvalidArgumentException('این مقاله سابقه صف انتشار دارد؛ ابتدا وضعیت صف را تعیین تکلیف کنید.');}
        }else{
            foreach(content_studio_articles() as $candidate){
                if(($candidate['order_id']??null)===$oldId&&empty($candidate['feedback']['deleted'])&&empty($candidate['feedback']['archived']))throw new InvalidArgumentException('برای جایگزینی این جایگاه، شناسه مقاله را نیز ارسال کنید.');
            }
        }
        $orderLock=cms_order_chatgpt_open_submit_lock(cms_order_chatgpt_private_root().'/locks/content_studio-'.$oldId.'.lock');
        if(!flock($orderLock,LOCK_EX|LOCK_NB))throw new RuntimeException('این سفارش هم‌اکنون در حال همگام‌سازی است؛ کمی بعد دوباره تلاش کنید.');
        $fresh=cms_order_chatgpt_json_read($orderPath);
        if(in_array(($fresh['status']??''),['cancelled','rejected','superseded'],true))throw new RuntimeException('وضعیت سفارش تغییر کرده و جایگزینی آن ایمن نیست.');
        $filename='content-studio-'.$slot.'.json';
        // Remote identity checks and archival are deferred to the central GitHub
        // publisher; slot replacement itself must remain local-only.
        if($articleFile!==null&&$articleFile!=='')content_studio_article_delete($articleFile,true,true);
        if(($fresh['status']??'')!=='superseded'){
            cms_order_chatgpt_update_local_order_unlocked('content_studio',$oldId,['status'=>'superseded','status_note'=>'این سفارش با درخواست مدیر حذف و با شناسه جدید جایگزین شد.','superseded_at'=>gmdate(DATE_ATOM)],true);
        }
        $known=[];foreach(cms_order_chatgpt_local_orders('content_studio') as $item){$id=$item['order_id']??null;if(is_string($id))$known[$id]=true;}
        $newId='';
        for($attempt=0;$attempt<10;$attempt++){$candidate=gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));if(!isset($known[$candidate])){$newId=$candidate;break;}}
        if($newId==='')throw new RuntimeException('ساخت شناسه مستقل برای سفارش جایگزین ممکن نشد.');
        $state['order_ids'][$slot-1]=$newId;
        $state['github_published']=array_values(array_filter($state['github_published']??[],static fn($id)=>$id!==$oldId));
        $state['github_failed']=array_values(array_unique(array_merge(array_values(array_filter($state['github_failed']??[],static fn($id)=>$id!==$oldId)),[$newId])));
        content_studio_batch_state_write($state);
        content_studio_create_order(1,'both','',[],$newId,$slot,$oldId);
        $state=content_studio_batch_state_read();
        $github=content_studio_batch_publish_orders($state,[$newId]);
        $state=content_studio_batch_state_read();$state['status']='active';content_studio_batch_state_write($state);
        return ['slot'=>$slot,'old_order_id'=>$oldId,'new_order_id'=>$newId,'github'=>$github];
    }finally{
        if(is_resource($orderLock)){flock($orderLock,LOCK_UN);fclose($orderLock);}
        if(is_resource($queueLock))content_studio_queue_control_unlock($queueLock);
        content_studio_batch_unlock($batchLock);
    }
}

function content_studio_batch_orders_published(array $state):bool {
    if(count($state['order_ids']??[])!==5)return false;
    $byId=[];
    foreach(cms_order_chatgpt_local_orders('content_studio') as $local){
        $id=$local['order_id']??null;
        if(is_string($id))$byId[$id]=$local;
    }
    foreach($state['order_ids'] as $id){
        $local=$byId[$id]??null;
        if(!is_array($local)||!empty($local['local_outbox'])||!in_array(($local['status']??''),['pending','delivery_received','completed','needs_revision'],true))return false;
    }
    return true;
}
function content_studio_batch_finalize(int $actorId):array {
    $lock=content_studio_batch_lock();
    try{
        $state=content_studio_batch_state_read();
        if(!in_array($state['status']??'',['active','finalizing'],true)||count($state['order_ids']??[])!==5)throw new RuntimeException('چرخه فعال پنج‌تایی برای ثبت نهایی وجود ندارد.');
        if(($state['github_failed']??[])!==[]||!content_studio_batch_orders_published($state))throw new RuntimeException('تا ثبت موفق هر پنج سفارش در GitHub، ثبت نهایی مجاز نیست؛ ابتدا ارسال سفارش‌های باقی‌مانده را تکمیل کنید.');
        $articles=array_values(array_filter(content_studio_articles(),static fn(array $a):bool=>in_array((string)($a['order_id']??''),$state['order_ids'],true)&&empty($a['feedback']['archived'])&&empty($a['feedback']['deleted'])));
        $articleOrders=[];
        foreach($articles as $article){
            $orderId=$article['order_id']??null;
            if(!is_string($orderId)||isset($articleOrders[$orderId]))throw new RuntimeException('برای هر سفارش باید دقیقاً یک مقاله تحویل‌شده وجود داشته باشد.');
            $articleOrders[$orderId]=true;
            $file=$article['_file']??null;
            if(!is_string($file)||!is_array($article['state']['website_image']??null)||!is_array($article['state']['social_image']??null))throw new RuntimeException('برای هر پنج مقاله باید تصویر وب‌سایت و تصویر سوشال بارگذاری شده باشد.');
        }
        if(count($articles)!==5||count($articleOrders)!==5||array_diff($state['order_ids'],array_keys($articleOrders))!==[])throw new RuntimeException('تا تحویل دقیقاً یک مقاله برای هر پنج سفارش از ChatGPT، ثبت نهایی امکان‌پذیر نیست؛ دریافت‌شده: '.count($articles).' از ۵.');
        $state['status']='finalizing';content_studio_batch_state_write($state);
        $completed=[];
        foreach($articles as $article){
            $file=(string)$article['_file'];
            $result=content_studio_complete_article(cms_auth_db(),$actorId,$file);
            $completed[]=$result;
        }
        $latest=content_studio_batch_state_read();
        $history=is_array($latest['completed_batches']??null)?$latest['completed_batches']:[];
        $history[]=['batch_id'=>$latest['batch_id'],'order_ids'=>$latest['order_ids'],'completed_at'=>gmdate(DATE_ATOM)];
        $latest=['schema_version'=>1,'status'=>'creating','batch_id'=>bin2hex(random_bytes(8)),'order_ids'=>[],'created_at'=>gmdate(DATE_ATOM),'completed_batches'=>array_slice($history,-50)];
        content_studio_batch_state_write($latest);
        $generated=content_studio_batch_generate_locked($latest);
        return ['completed'=>$completed,'replacement_orders'=>$generated['state']['order_ids'],'github'=>$generated['github'],'state'=>$generated['state']];
    }finally{content_studio_batch_unlock($lock);}
}

function content_studio_deleted_at_is_valid(mixed $value):bool {
    if(!is_string($value)||strlen($value)!==25)return false;
    $date=DateTimeImmutable::createFromFormat('!'.DATE_ATOM,$value);
    $errors=DateTimeImmutable::getLastErrors();
    return $date instanceof DateTimeImmutable&&($errors===false||(($errors['warning_count']??1)===0&&($errors['error_count']??1)===0))&&$date->format(DATE_ATOM)===$value;
}
function content_studio_deleted_article_records():array {
    $records=[];$paths=glob(content_studio_storage_root().'/deleted-articles/*.json');
    if(!is_array($paths))throw new RuntimeException('فهرست نشانگرهای حذف مقاله قابل خواندن نیست؛ محاسبه ظرفیت متوقف شد.');
    foreach($paths as$path){
        $stat=@lstat($path);
        if(!is_array($stat)||(($stat['mode']??0)&0170000)!==0100000||is_link($path))throw new RuntimeException('یکی از نشانگرهای حذف مقاله فایل عادی و معتبر نیست؛ محاسبه ظرفیت متوقف شد.');
        $deleted=content_studio_json_read($path);$file=basename($path);
        if(($deleted['schema_version']??null)!==1||($deleted['article_file']??null)!==$file||preg_match('/\\A([0-9]{8}-[0-9]{6}-[a-f0-9]{8})-([0-9]{3})\\.json\\z/D',$file,$match)!==1||!is_string($deleted['order_id']??null)||$deleted['order_id']!==$match[1]||!is_int($deleted['article_number']??null)||(int)$match[2]!==$deleted['article_number']||!content_studio_deleted_at_is_valid($deleted['deleted_at']??null))throw new RuntimeException('محتوای یکی از نشانگرهای حذف مقاله با نام فایل سازگار نیست؛ محاسبه ظرفیت متوقف شد.');
        $records[]=['order_id'=>$deleted['order_id'],'state'=>[],'feedback'=>['deleted'=>true],'_file'=>$file];
    }
    return $records;
}
function content_studio_slot_order_plan(array $articles,array $orders,int $capacity=5):array {
    if($capacity!==5)throw new InvalidArgumentException('ظرفیت جایگاه‌های استودیو محتوا ثابت و برابر پنج است.');
    $articleOrders=[];$activeArticles=0;
    foreach($articles as $article){
        if(!is_array($article))continue;
        $id=(string)($article['order_id']??'');if($id!=='')$articleOrders[$id]=true;
        if(empty($article['state']['completed_at'])&&empty($article['feedback']['archived'])&&empty($article['feedback']['deleted']))$activeArticles++;
    }
    usort($orders,static function(array $a,array $b):int{
        $date=strcmp((string)($b['created_at']??''),(string)($a['created_at']??''));
        return $date!==0?$date:strcmp((string)($b['order_id']??''),(string)($a['order_id']??''));
    });
    $available=max(0,$capacity-$activeArticles);$activeOrderIds=[];$supersededOrderIds=[];
    foreach($orders as $order){
        if(!is_array($order))continue;
        $id=(string)($order['order_id']??'');
        if($id===''||isset($articleOrders[$id])||in_array((string)($order['status']??''),['cancelled','rejected','completed','superseded'],true))continue;
        $quantity=max(1,min(100,(int)($order['quantity']??1)));
        // A production slot is always one independent article order. Legacy bulk
        // orders cannot be partially counted: retire the whole order and replace it.
        if($quantity!==1||$available<1){$supersededOrderIds[]=$id;continue;}
        $activeOrderIds[]=$id;$available--;
    }
    return ['active_articles'=>$activeArticles,'active_order_ids'=>$activeOrderIds,'superseded_order_ids'=>$supersededOrderIds,'missing'=>$available];
}
function content_studio_ensure_open_slots():array {
    $settings=content_studio_slot_settings();$capacity=(int)$settings['capacity'];
    $lockPath=content_studio_storage_root().'/slot-generation.lock';
    if(is_link(dirname($lockPath))||!is_dir(dirname($lockPath))||is_link($lockPath))throw new RuntimeException('مسیر قفل ساخت سفارش‌های جایگاه معتبر نیست.');
    $before=@lstat($lockPath);if($before!==false&&(($before['mode']??0)&0170000)!==0100000)throw new RuntimeException('نوع فایل قفل ساخت سفارش‌های جایگاه معتبر نیست.');
    $lock=@fopen($lockPath,'c+b');if(!$lock)throw new RuntimeException('قفل ساخت سفارش‌های جایگاه ایجاد نشد.');
    try{$opened=@fstat($lock);$after=@lstat($lockPath);if(!is_array($opened)||(($opened['mode']??0)&0170000)!==0100000||!is_array($after)||(($after['mode']??0)&0170000)!==0100000||($opened['dev']??null)!==($after['dev']??null)||($opened['ino']??null)!==($after['ino']??null))throw new RuntimeException('هویت فایل قفل ساخت سفارش‌های جایگاه قابل تأیید نیست.');if(PHP_OS_FAMILY!=='Windows'){if(!@chmod($lockPath,0600))throw new RuntimeException('تنظیم مجوز خصوصی قفل ساخت سفارش‌های جایگاه ناموفق بود.');clearstatcache(true,$lockPath);$mode=@fstat($lock);$verifiedPath=@lstat($lockPath);if(!is_array($mode)||!is_array($verifiedPath)||($mode['dev']??null)!==($opened['dev']??null)||($mode['ino']??null)!==($opened['ino']??null)||($verifiedPath['dev']??null)!==($opened['dev']??null)||($verifiedPath['ino']??null)!==($opened['ino']??null)||(($mode['mode']??0)&0777)!==0600)throw new RuntimeException('مجوز خصوصی قفل ساخت سفارش‌های جایگاه قابل تأیید نیست.');}}catch(Throwable $e){fclose($lock);throw $e;}
    if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return ['capacity'=>$capacity,'active'=>null,'created'=>[],'locked'=>true];}
    $created=[];
    try{
        $articles=content_studio_articles();
        $slotRecords=array_merge($articles,content_studio_deleted_article_records());
        $localOrders=cms_order_chatgpt_local_orders('content_studio');
        $plan=content_studio_slot_order_plan($slotRecords,$localOrders,$capacity);
        $active=[];
        foreach($articles as $article){
            if(empty($article['state']['completed_at'])&&empty($article['feedback']['archived'])&&empty($article['feedback']['deleted']))$active['article:'.(string)($article['_file']??'')]=true;
        }
        foreach($plan['active_order_ids'] as $id)$active['order:'.$id]=true;
        // Keep only five independent article slots. Superseded local orders are
        // retained for audit but removed from the publishable outbox.
        foreach($plan['superseded_order_ids'] as $id){
            cms_order_chatgpt_update_local_order('content_studio',$id,[
                'status'=>'superseded',
                'status_note'=>'این سفارش اضافه یا چندمقاله‌ای بود و برای حفظ ظرفیت ثابت پنج‌تایی از چرخه فعال خارج شد.'
            ]);
            $outbox=cms_order_chatgpt_private_root().'/outbox/content_studio/'.$id.'.json';
            if(is_file($outbox)&&!is_link($outbox))@unlink($outbox);
        }
        for($i=0;$i<$plan['missing'];$i++){
            $order=content_studio_create_order(1,'both','');
            $created[]=$order['order_id'];$active['order:'.$order['order_id']]=true;
        }
        return ['capacity'=>$capacity,'active'=>count($active),'created'=>$created,'locked'=>false];
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function content_studio_external_link_is_valid(string $url):bool {
    if($url===''||strlen($url)>2048||trim($url)!==$url||preg_match('/[\\x00-\\x20\\x7f\\\\\\\\]/',$url)===1||preg_match('//u',$url)!==1||preg_match('/%(?![a-f0-9]{2})/i',$url)===1)return false;
    $parts=parse_url($url);
    if(!is_array($parts)||!in_array(strtolower((string)($parts['scheme']??'')),['http','https'],true)||!is_string($parts['host']??null)||$parts['host']===''||isset($parts['user'])||isset($parts['pass']))return false;
    if(isset($parts['port'])&&(!is_int($parts['port'])||$parts['port']<1||$parts['port']>65535))return false;
    $host=(string)$parts['host'];$hostForValidation=trim($host,'[]');
    if(filter_var($hostForValidation,FILTER_VALIDATE_IP)===false){
        $asciiHost=$hostForValidation;
        if(preg_match('/[^\\x00-\\x7f]/',$asciiHost)===1){
            if(!function_exists('idn_to_ascii'))return false;
            $flags=defined('IDNA_DEFAULT')?IDNA_DEFAULT:0;$variant=defined('INTL_IDNA_VARIANT_UTS46')?INTL_IDNA_VARIANT_UTS46:0;
            $converted=idn_to_ascii($asciiHost,$flags,$variant);if(!is_string($converted)||$converted==='')return false;$asciiHost=$converted;
        }
        if(preg_match('/\\A(?=.{1,253}\\z)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\\.?\\z/iD',$asciiHost)!==1)return false;
    }
    $authority=filter_var($hostForValidation,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)!==false?'['.$hostForValidation.']':$asciiHost??$hostForValidation;
    $normalized=strtolower((string)$parts['scheme']).'://'.$authority.(isset($parts['port'])?':'.$parts['port']:'');
    foreach(['path','query','fragment']as$component){
        if(!array_key_exists($component,$parts))continue;
        $value=(string)$parts[$component];
        $encoded=preg_replace_callback('/[^\\x00-\\x7f]/u',static fn(array $match):string=>rawurlencode($match[0]),$value);
        if(!is_string($encoded))return false;
        $normalized.=($component==='path'?'':($component==='query'?'?':'#')).$encoded;
    }
    return filter_var($normalized,FILTER_VALIDATE_URL)!==false;
}
function content_studio_import_delivery_unlocked(array $delivery,string $orderId):void {
    if(!cms_order_chatgpt_remote_record_belongs_to_site($delivery))throw new RuntimeException('مالکیت بسته تحویل با سایت جاری تطبیق ندارد؛ ورود مقاله متوقف شد.');
    if(($delivery['schema_version']??null)!==1||($delivery['module']??null)!=='content_studio'||($delivery['contract']??'')!=='content-studio-delivery-v1'||($delivery['status']??'')!=='ready'||($delivery['order_id']??'')!==$orderId||!is_array($delivery['articles']??null)||!array_is_list($delivery['articles'])||count($delivery['articles'])<1||count($delivery['articles'])>100)throw new InvalidArgumentException('بسته تحویل با قرارداد ماژول سازگار نیست.');
    $localOrderPath=cms_order_chatgpt_local_path('orders','content_studio',$orderId);
    $localOrder=cms_order_chatgpt_json_read($localOrderPath);
    if(!cms_order_chatgpt_remote_record_belongs_to_site($localOrder))throw new RuntimeException('مالکیت سفارش محلی با سایت جاری تطبیق ندارد؛ ورود مقاله متوقف شد.');
    if(!content_studio_order_accepts_delivery($localOrder))throw new RuntimeException('سفارش بسته شده یا از چرخه فعال خارج شده است و تحویل آن قابل ورود نیست.');
    $orderPath=cms_order_chatgpt_remote_order_path('content_studio','orders',$orderId,$localOrder);$deliveryPath=cms_order_chatgpt_remote_order_path('content_studio','deliveries',$orderId,$localOrder);
    $order= cms_order_chatgpt_github_read_if_exists($orderPath);$archivedOrder=false;
    if($order===null){
        $archivePath=cms_order_chatgpt_remote_directory('content_studio','shared').'/archive-'.$orderId.'.json';
        $order=cms_order_chatgpt_github_read_if_exists($archivePath);$archivedOrder=true;
    }
    if(!is_array($order))throw new RuntimeException('سفارش متناظر در پوشه سفارش‌های فعال یا بایگانی GitHub پیدا نشد.');
    if(!cms_order_chatgpt_remote_record_belongs_to_site($order))throw new RuntimeException('مالکیت سفارش GitHub با سایت جاری تطبیق ندارد؛ ورود مقاله متوقف شد.');
    if($archivedOrder&&($order['queue_status']??null)!=='completed')throw new RuntimeException('سفارش بایگانی‌شده وضعیت تکمیل معتبر ندارد.');
     $registeredOrderId=$order['internal_order_id']??$order['order_id']??null;
    if(($order['module']??null)!=='content_studio'||$registeredOrderId!==$orderId||($order['contract']??null)!=='content-studio-delivery-v1'||($order['delivery_file']??null)!==$deliveryPath||(int)($order['quantity']??0)!==count($delivery['articles']))throw new InvalidArgumentException('هویت، قرارداد یا تعداد مقاله‌های تحویل با سفارش ثبت‌شده مطابقت ندارد.');
    $defaultTargets=array_key_exists('translation_targets',$order)?$order['translation_targets']:[];
    if(!is_array($defaultTargets))throw new InvalidArgumentException('فهرست زبان‌های ترجمه سفارش معتبر نیست.');
    $defaultTargets=content_studio_translation_targets_validate($defaultTargets);
    $pdo=cms_auth_db();
    // The caller already owns the topic-index lock; do not reacquire it here.
    // The final upsert below publishes the complete index atomically.
    $index=content_studio_topic_index_seed_cms_unlocked($pdo);
    $localContentIndex=content_studio_site_content_index_seed($pdo);
    content_studio_site_content_index_publish($localContentIndex);
    $known=$index['items'];$incoming=[];$articles=[];
    $registry=content_studio_registry_build($index,$localContentIndex);
    content_studio_registry_publish($registry);
    if(empty($registry['initialized']))throw new RuntimeException('Registry هنوز از داده واقعی CMS مقداردهی نشده است؛ تحویل مقاله متوقف شد.');
    $knownSocial=[];
    foreach(content_studio_articles()as$knownArticle){
        $knownFile=(string)($knownArticle['_file']??'');
        if($knownFile===''||str_starts_with($knownFile,$orderId.'-'))continue;
        $knownSocialData=is_array($knownArticle['social']??null)?$knownArticle['social']:[];
        foreach($knownSocialData as$knownPlatform=>$knownEntry){
            if(!is_string($knownPlatform)||!isset(content_studio_social_platforms()[$knownPlatform]))continue;
            $knownCaption=is_string($knownEntry)?trim($knownEntry):(is_array($knownEntry)?trim((string)($knownEntry['caption']??$knownEntry['text']??$knownEntry['content']??'')):'');
            if($knownCaption==='')$knownCaption=trim((string)($knownArticle['social_title']??''));
            if($knownCaption==='')continue;
            $normalizedKnownCaption=content_studio_registry_normalize($knownCaption);
            $knownTokens=array_values(array_unique(array_filter(preg_split('/\s+/u',$normalizedKnownCaption)?:[],static fn($token)=>content_studio_text_length($token)>1)));
            $knownSocial[]=['platform'=>$knownPlatform,'caption'=>$knownCaption,'caption_hash'=>hash('sha256',$normalizedKnownCaption),'tokens'=>$knownTokens,'article_title'=>(string)($knownArticle['title']??''),'article_file'=>$knownFile];
        }
    }
    $incomingSocial=[];
    $requestedPlatforms=$order['social_platforms']??null;
    if(!is_array($requestedPlatforms)||!array_is_list($requestedPlatforms)||$requestedPlatforms===[])throw new InvalidArgumentException('فهرست شبکه‌های درخواستی سفارش معتبر نیست.');
    foreach($requestedPlatforms as$platform)if(!is_string($platform)||!isset(content_studio_social_platforms()[$platform]))throw new InvalidArgumentException('شبکه درخواستی سفارش معتبر نیست.');
    if(count(array_unique($requestedPlatforms))!==count($requestedPlatforms))throw new InvalidArgumentException('فهرست شبکه‌های درخواستی سفارش دارای مورد تکراری است.');
    foreach($delivery['articles']as$i=>$a){
        $allowedArticleKeys=['title','social_title','slug','excerpt','seo_title','meta_description','focus_keyword','related_keywords','translation_targets','category_ids','sections','internal_links','external_links','social','seo_audit','readability'];
        if(!is_array($a)||array_is_list($a)||array_diff(array_keys($a),$allowedArticleKeys)!==[]||!is_string($a['title']??null)||trim($a['title'])===''||content_studio_text_length($a['title'])>360||!is_string($a['slug']??null)||!cms_content_slug_is_valid($a['slug'])||strtolower($a['slug'])!==$a['slug']||!is_array($a['sections']??null)||!array_is_list($a['sections'])||count($a['sections'])<1||count($a['sections'])>50||!is_array($a['social']??null)||array_is_list($a['social'])||$a['social']===[])throw new InvalidArgumentException('ساختار یکی از مقاله‌ها معتبر نیست.');
        if(!is_string($a['social_title']??null)||trim($a['social_title'])===''||content_studio_text_length($a['social_title'])>120)throw new InvalidArgumentException('تیتر ژورنالیستی سوشال الزامی است و باید حداکثر ۱۲۰ نویسه باشد.');
        foreach($a['sections']as$s){
            if(!is_array($s)||array_is_list($s)||array_diff(array_keys($s),['level','heading','body'])!==[]||!is_string($s['body']??null)||trim($s['body'])===''||content_studio_text_length($s['body'])>20000||!is_string($s['heading']??null)||trim($s['heading'])===''||content_studio_text_length($s['heading'])>500||isset($s['level'])&&!in_array($s['level'],[2,3],true))throw new InvalidArgumentException('ساختار بخش‌های مقاله معتبر نیست.');
        }
        $relatedKeywords=array_key_exists('related_keywords',$a)?$a['related_keywords']:[];$a['related_keywords']=content_studio_delivery_string_list_validate($relatedKeywords,30,300,'فهرست کلیدواژه‌های مرتبط');
        $categoryIds=array_key_exists('category_ids',$a)?$a['category_ids']:[];$a['category_ids']=content_studio_delivery_category_ids_validate($categoryIds,$pdo);
        foreach(['excerpt'=>5000,'seo_title'=>500,'meta_description'=>1000,'focus_keyword'=>300]as$field=>$maxLength)if(array_key_exists($field,$a)&&(!is_string($a[$field])||content_studio_text_length($a[$field])>$maxLength))throw new InvalidArgumentException('فیلد '.$field.' معتبر نیست.');
        if(array_key_exists('seo_audit',$a)){
            $audit=$a['seo_audit'];$allowedAudit=['readability_notes','keyword_placement','internal_link_review','external_source_review','metadata_review','image_alt_review','final_quality_notes'];
            if(!is_array($audit)||array_is_list($audit)||array_diff(array_keys($audit),$allowedAudit)!==[])throw new InvalidArgumentException('ساختار ممیزی سئو معتبر نیست.');
            foreach(['readability_notes','final_quality_notes']as$field)if(array_key_exists($field,$audit))$audit[$field]=content_studio_delivery_string_list_validate($audit[$field],30,1000,'یادداشت‌های ممیزی سئو');
            foreach(array_diff($allowedAudit,['readability_notes','final_quality_notes'])as$field)if(array_key_exists($field,$audit)&&(!is_string($audit[$field])||content_studio_text_length($audit[$field])>2000))throw new InvalidArgumentException('یادداشت متنی ممیزی سئو معتبر نیست.');
            $a['seo_audit']=$audit;
        }
        if(array_key_exists('readability',$a)){
            $readability=$a['readability'];$allowedReadability=['paragraph_quality','sentence_variety','transition_flow'];
            if(!is_array($readability)||array_is_list($readability)||array_diff(array_keys($readability),$allowedReadability)!==[])throw new InvalidArgumentException('ساختار گزارش خوانایی معتبر نیست.');
            foreach($readability as$value)if(!is_string($value)||content_studio_text_length($value)>2000)throw new InvalidArgumentException('گزارش خوانایی معتبر نیست.');
        }
        foreach(['internal_links','external_links']as$linkType){
            $links=array_key_exists($linkType,$a)?$a[$linkType]:[];
            if($linkType==='internal_links'&&!empty($registry['content_inventory_truncated'])&&$links!==[])throw new InvalidArgumentException('فهرست URLهای سایت ناقص است؛ برای این سفارش پیوند داخلی اضافه نکنید.');
            if(!is_array($links)||!array_is_list($links)||count($links)>30)throw new InvalidArgumentException('فهرست پیوندهای مقاله معتبر نیست.');
            foreach($links as$link){
                if(!is_array($link)||array_is_list($link)||array_diff(array_keys($link),['url','anchor','reason'])!==[]||!is_string($link['url']??null)||strlen($link['url'])>2048||!is_string($link['anchor']??null)||trim($link['anchor'])===''||content_studio_text_length($link['anchor'])>300||array_key_exists('reason',$link)&&(!is_string($link['reason'])||content_studio_text_length($link['reason'])>1000))throw new InvalidArgumentException('ساختار یکی از پیوندهای مقاله معتبر نیست.');
                if($linkType==='internal_links')content_studio_internal_link_target($link['url']);
                else{if(!content_studio_external_link_is_valid($link['url']))throw new InvalidArgumentException('پیوند خارجی باید HTTP/HTTPS معتبر باشد.');}
            }
        }
        // New deliveries use one shared social payload; expand it before validating legacy per-platform keys.
        // New deliveries carry only four shared hashtags; legacy caption payloads remain readable.
        if(array_key_exists('hashtags',$a['social'])&&!array_key_exists('caption',$a['social'])&&!array_key_exists('cta',$a['social'])){
            $sharedHashtags=content_studio_delivery_string_list_validate($a['social']['hashtags'],4,80,'چهار هشتگ سوشال');
            if(count($sharedHashtags)!==4)throw new InvalidArgumentException('برای محتوای سوشال دقیقاً چهار هشتگ مرتبط لازم است.');
            $a['social']=array_fill_keys($requestedPlatforms,['hashtags'=>$sharedHashtags]);
        }elseif(array_key_exists('caption',$a['social'])||array_key_exists('hashtags',$a['social'])||array_key_exists('cta',$a['social'])){
            $sharedSocial=$a['social'];
            if(!is_string($sharedSocial['caption']??null)||trim($sharedSocial['caption'])===''||content_studio_text_length($sharedSocial['caption'])>120)throw new InvalidArgumentException('کپشن قدیمی مشترک سوشال معتبر نیست.');
            $sharedHashtags=content_studio_delivery_string_list_validate($sharedSocial['hashtags']??[],4,80,'چهار هشتگ سوشال');
            if(count($sharedHashtags)!==4)throw new InvalidArgumentException('برای محتوای سوشال دقیقاً چهار هشتگ مرتبط لازم است.');
            $sharedSocial['hashtags']=$sharedHashtags;
            $a['social']=array_fill_keys($requestedPlatforms,$sharedSocial);
        }
        foreach(array_keys($a['social'])as$providedPlatform)if(!is_string($providedPlatform)||!in_array($providedPlatform,$requestedPlatforms,true))throw new InvalidArgumentException('برای شبکه‌ای خارج از سفارش، محتوای اجتماعی ارسال شده است.');
        foreach($requestedPlatforms as$platform){
            $entry=$a['social'][$platform]??null;
            if(!is_array($entry)||array_is_list($entry)||array_diff(array_keys($entry),['caption','hashtags','cta'])!==[])throw new InvalidArgumentException('ساختار محتوای سوشال شبکه '.$platform.' معتبر نیست.');
            if(array_key_exists('caption',$entry)){
                if(!is_string($entry['caption'])||trim($entry['caption'])===''||content_studio_text_length($entry['caption'])>($platform==='instagram'?2200:1024))throw new InvalidArgumentException('کپشن قدیمی شبکه '.$platform.' معتبر نیست.');
                $caption=trim($entry['caption']);
            }else{
                $caption=trim((string)($a['social_title']??''));
                if($caption===''||content_studio_text_length($caption)>120)throw new InvalidArgumentException('تیتر ژورنالیستی سوشال معتبر نیست.');
            }
            if(array_key_exists('hashtags',$entry)){
                $entry['hashtags']=content_studio_delivery_string_list_validate($entry['hashtags'],4,80,'چهار هشتگ سوشال');
                if(count($entry['hashtags'])!==4)throw new InvalidArgumentException('برای محتوای سوشال دقیقاً چهار هشتگ مرتبط لازم است.');
            }
            if(array_key_exists('cta',$entry)&&(!is_string($entry['cta'])||content_studio_text_length($entry['cta'])>300))throw new InvalidArgumentException('دعوت به اقدام قدیمی شبکه '.$platform.' معتبر نیست.');
            if($platform==='instagram'&&!array_key_exists('caption',$entry)&&!isset($entry['hashtags']))throw new InvalidArgumentException('چهار هشتگ مرتبط برای اینستاگرام الزامی است.');
            $a['social'][$platform]=$entry;
            $normalizedCaption=content_studio_registry_normalize($caption);$captionHash=hash('sha256',$normalizedCaption);
            $captionTokens=array_values(array_unique(array_filter(preg_split('/\s+/u',$normalizedCaption)?:[],static fn($token)=>content_studio_text_length($token)>1)));
            foreach(array_merge($knownSocial,$incomingSocial)as$oldSocial){
                if(($oldSocial['platform']??null)!==$platform)continue;
                $oldHash=(string)($oldSocial['caption_hash']??hash('sha256',content_studio_registry_normalize((string)($oldSocial['caption']??''))));
                $oldTokens=is_array($oldSocial['tokens']??null)?$oldSocial['tokens']:array_values(array_unique(array_filter(preg_split('/\s+/u',content_studio_registry_normalize((string)($oldSocial['caption']??'')))?:[],static fn($token)=>content_studio_text_length($token)>1)));
                $intersection=count(array_intersect($captionTokens,$oldTokens));$union=count(array_unique(array_merge($captionTokens,$oldTokens)));
                $similarity=$union>0?$intersection/$union:0.0;
                if(hash_equals($oldHash,$captionHash)||($intersection>=5&&$similarity>=0.90)){
                    $report=['article_number'=>$i+1,'title'=>(string)$a['title'],'platform'=>$platform,'match_type'=>hash_equals($oldHash,$captionHash)?'exact_social_caption':'similar_social_caption','similarity'=>hash_equals($oldHash,$captionHash)?1.0:round($similarity,3),'matched_title'=>(string)($oldSocial['article_title']??''),'matched_file'=>(string)($oldSocial['article_file']??''),'checked_at'=>gmdate(DATE_ATOM)];
                    $order['status']='open';$order['revision_note']='تیتر ژورنالیستی سوشال تکراری یا بسیار مشابه شناسایی شد؛ تیتر و زاویه را به‌طور معنادار تغییر بده.';$order['duplicate_report']=$report;$order['updated_at']=gmdate(DATE_ATOM);
                    content_studio_github_file_write($orderPath,$order,'content-studio: reject duplicate social delivery '.$orderId,$orderEntry['sha']);
                    $deliveryPath=cms_order_chatgpt_remote_order_path('content_studio','deliveries',$orderId,$localOrder);
                    try{$de=content_studio_github_file_read($deliveryPath);$dd=$de['data'];$dd['status']='duplicate_rejected';$dd['duplicate_report']=$report;content_studio_github_file_write($deliveryPath,$dd,'content-studio: flag duplicate social delivery '.$orderId,$de['sha']);}catch(Throwable $e){error_log('Content Studio duplicate social delivery flag sync failed: '.get_class($e));throw new RuntimeException('سفارش به دلیل کپشن تکراری رد شد، اما ثبت وضعیت فایل تحویل در GitHub کامل نشد؛ همگام‌سازی باید دوباره بررسی شود.',0,$e);}
                    throw new ContentStudioDuplicateDeliveryException('تیتر سوشال تکراری یا بسیار مشابه در شبکه '.$platform.' شناسایی شد.');
                }
            }
            $incomingSocial[]=['platform'=>$platform,'caption'=>$caption,'caption_hash'=>$captionHash,'article_title'=>(string)$a['title'],'article_file'=>$orderId.'-'.str_pad((string)($i+1),3,'0',STR_PAD_LEFT).'.json'];
        }
        $targets=array_key_exists('translation_targets',$a)?$a['translation_targets']:$defaultTargets;
        if(!is_array($targets))throw new InvalidArgumentException('فهرست زبان‌های ترجمه مقاله معتبر نیست.');
        $targets=content_studio_translation_targets_validate($targets);
        $sig=content_studio_topic_signature($a);$sig['order_id']=$orderId;$sig['article_number']=$i+1;
        $comparisons=array_merge(array_values(array_filter($known,static fn(array $item):bool=>(string)($item['order_id']??'')!==$orderId)),$incoming);
        foreach($comparisons as$old){
            $match=content_studio_topic_match($sig,$old);
            if($match!==null){
                $report=['article_number'=>$i+1,'title'=>$a['title'],'matched_title'=>(string)($old['title']??''),'matched_order_id'=>(string)($old['order_id']??''),'matched_file'=>(string)($old['article_file']??''),'match_type'=>$match['kind'],'similarity'=>$match['score'],'checked_at'=>gmdate(DATE_ATOM)];
                $order['status']='open';$order['revision_note']='خروجی قبلی به دلیل محتوای تکراری رد شد؛ گزارش duplicate_report را بررسی و موضوع را به‌طور معنادار تغییر بده.';$order['duplicate_report']=$report;$order['updated_at']=gmdate(DATE_ATOM);
                content_studio_github_file_write($orderPath,$order,'content-studio: reject duplicate delivery '.$orderId,$orderEntry['sha']);
                $deliveryPath=cms_order_chatgpt_remote_order_path('content_studio','deliveries',$orderId,$localOrder);
                try{$de=content_studio_github_file_read($deliveryPath);$dd=$de['data'];$dd['status']='duplicate_rejected';$dd['duplicate_report']=$report;content_studio_github_file_write($deliveryPath,$dd,'content-studio: flag duplicate delivery '.$orderId,$de['sha']);}catch(Throwable $e){error_log('Content Studio duplicate delivery flag sync failed: '.get_class($e));throw new RuntimeException('سفارش به‌عنوان تکراری رد شد، اما ثبت وضعیت فایل تحویل در GitHub کامل نشد؛ همگام‌سازی باید دوباره بررسی شود.',0,$e);}
                throw new ContentStudioDuplicateDeliveryException('مقاله تکراری یا بسیار مشابه شناسایی شد؛ سفارش رد شد. عنوان مشابه: '.(string)($old['title']??'نامشخص').' ('.$match['kind'].').');
            }
        }
        $a['site_id']=cms_order_chatgpt_site_id();
        $a['translation_targets']=$targets;$a['state']=['website_image'=>null,'social_image'=>null,'cms_draft'=>null,'website_schedule_at'=>'','social_schedule_at'=>''];$a['order_id']=$orderId;$a['article_number']=$i+1;$a['received_at']=gmdate(DATE_ATOM);
        $name=$orderId.'-'.str_pad((string)($i+1),3,'0',STR_PAD_LEFT).'.json';$a['_article_file']=$name;
        $sig['article_file']=$name;$sig['indexed_at']=gmdate(DATE_ATOM);$incoming[]=$sig;$articles[]=$a;
    }
    foreach($articles as$a){
        $articleFile=(string)$a['_article_file'];$path=content_studio_storage_root().'/articles/'.$articleFile;unset($a['_article_file']);
        if(content_studio_article_is_deleted($articleFile))throw new RuntimeException('مقاله تحویل‌شده قبلاً حذف شده و برای جلوگیری از بازگشت ناخواسته، ورود مجدد آن متوقف شد.');
        if(file_exists($path)){
            $existingArticle=content_studio_json_read($path);
            if(!cms_order_chatgpt_remote_record_belongs_to_site($existingArticle))throw new RuntimeException('فایل مقاله موجود فاقد مالکیت معتبر سایت جاری است؛ جایگزینی یا استفاده مجدد متوقف شد.');
            $existingSignature=content_studio_topic_signature($existingArticle);$expectedSignature=content_studio_topic_signature($a);
            foreach(['title','slug','focus_keyword','content_hash']as$field)if(($existingSignature[$field]??null)!==($expectedSignature[$field]??null))throw new RuntimeException('فایل مقاله موجود با محتوای تحویل فعلی یکسان نیست؛ ورود مجدد به بررسی نیاز دارد.');
        }else content_studio_json_write($path,$a);
        content_studio_feedback_sync_article($a,$articleFile);
    }
    $updatedTopicIndex=content_studio_topic_index_upsert_unlocked($incoming);
    $latestContentIndex=content_studio_json_read(content_studio_site_content_index_path(),['schema'=>1,'site_url'=>'','items'=>[]]);
    $updatedRegistry=content_studio_registry_build($updatedTopicIndex,$latestContentIndex);
    content_studio_registry_publish($updatedRegistry);
}
function content_studio_import_delivery(array $delivery,string $orderId):void {
    // Match the global article-mutation lock order: queue control first, then topic index.
    $queueLock=content_studio_queue_control_lock();
    try{
        $topicLock=content_studio_topic_index_lock();
        try{content_studio_import_delivery_unlocked($delivery,$orderId);}
        finally{content_studio_topic_index_unlock($topicLock);}
    }finally{content_studio_queue_control_unlock($queueLock);}
}
function content_studio_legacy_delivery_is_current(array $delivery,string $orderId):bool {
    if(($delivery['schema_version']??null)!==1||($delivery['module']??null)!=='content_studio'||($delivery['contract']??'')!=='content-studio-delivery-v1'||($delivery['status']??'')!=='ready'||($delivery['order_id']??null)!==$orderId||!is_array($delivery['articles']??null)||!array_is_list($delivery['articles'])||count($delivery['articles'])!==1)return false;
    foreach($delivery['articles']as$article){
        if(!is_array($article)||array_is_list($article)||array_key_exists('categories',$article)||array_key_exists('tags',$article)||!is_array($article['sections']??null)||!array_is_list($article['sections'])||!is_array($article['social']??null)||array_is_list($article['social']))return false;
        $categoryIds=array_key_exists('category_ids',$article)?$article['category_ids']:[];
        if(!is_array($categoryIds)||!array_is_list($categoryIds))return false;
        $seenCategoryIds=[];foreach($categoryIds as$id){if(!is_int($id)||$id<1||in_array($id,$seenCategoryIds,true))return false;$seenCategoryIds[]=$id;}
    }
    return true;
}
function content_studio_migrate_legacy_orders():array {
    // The historical .kaveh workspace is repository-global and has no trustworthy
    // site ownership. Never enumerate or import its orders/deliveries into a site.
    return ['migrated'=>0,'registered'=>0,'legacy_deliveries'=>0];
}
function content_studio_order_accepts_delivery(array $order):bool {
    return !in_array((string)($order['status']??''),['completed','cancelled','rejected','superseded'],true);
}
function content_studio_sync_unlocked():array {
    content_studio_migrate_legacy_orders();
    // A verified archive is the producer's durable signal that ChatGPT finished this order.
    // Mirror that state locally even though the active file has left orders/.
    foreach(cms_order_chatgpt_local_orders('content_studio') as $localOrder){
        $localId=$localOrder['order_id']??null;
        if(!is_string($localId)||!cms_order_chatgpt_id_valid($localId)||in_array(($localOrder['status']??''),['completed','superseded','cancelled','rejected'],true))continue;
        try{
            $archivePath=cms_order_chatgpt_remote_directory('content_studio','shared').'/archive-'.$localId.'.json';
            $archivedOrder=cms_order_chatgpt_github_read_if_exists($archivePath);
            if(!is_array($archivedOrder))continue;
            $archivedId=$archivedOrder['internal_order_id']??$archivedOrder['order_id']??null;
            $expectedDelivery=cms_order_chatgpt_remote_directory('content_studio','deliveries').'/'.(string)($localOrder['remote_order_filename']??'');
            if(($archivedOrder['module']??null)!=='content_studio'||$archivedId!==$localId
                ||($archivedOrder['contract']??null)!=='content-studio-delivery-v1'
                ||($archivedOrder['queue_status']??null)!=='completed'
                ||($archivedOrder['delivery_file']??null)!==$expectedDelivery
                ||!is_string($localOrder['remote_order_filename']??null)
                ||preg_match('/\\Acontent-studio-[1-5]\\.json\\z/D',$localOrder['remote_order_filename'])!==1){
                throw new RuntimeException('فایل آرشیو سفارش با شناسه و مسیر تحویل محلی مطابقت ندارد.');
            }
            if(($localOrder['queue_status']??null)!=='completed'){
                cms_order_chatgpt_update_local_order('content_studio',$localId,['queue_status'=>'completed','remote_order_archived'=>true,'remote_order_archived_at'=>(string)($archivedOrder['completed_at']??gmdate(DATE_ATOM))]);
            }
        }catch(Throwable $archiveSyncError){
            error_log('Content Studio completed-order archive reconciliation deferred for '.$localId.': '.get_class($archiveSyncError).' / '.$archiveSyncError->getMessage());
        }
    }
    // Reconcile active five-slot IDs to readable remote filenames before mapping GitHub status/delivery files.
    $batchState=content_studio_batch_state_read();
    $orders=[];
    foreach(content_studio_github_directory(cms_order_chatgpt_remote_directory('content_studio','orders'))as$file){
        $name=(string)($file['name']??'');$path=(string)($file['path']??'');
        $legacyName=preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\.json\\z/D',$name)===1;
        $slotName=preg_match('/\\Acontent-studio-[1-5]\\.json\\z/D',$name)===1;
        if((!$legacyName&&!$slotName)||$path!==cms_order_chatgpt_remote_directory('content_studio','orders').'/'.$name)continue;
        try{
            $order=content_studio_github_file_read($path)['data'];
            $orderId=$order['internal_order_id']??$order['order_id']??null;
            $nameMatches=$legacyName&&$orderId===substr($name,0,-5)||$slotName&&($order['remote_order_filename']??null)===$name;
            if(($order['module']??'')!=='content_studio'||!is_string($orderId)||!cms_order_chatgpt_id_valid($orderId)||!$nameMatches)continue;
            $queueStatus=$order['queue_status']??null;
            if(is_string($queueStatus)&&in_array($queueStatus,['pending','processing','needs_revision','failed','completed'],true)){
                $localOrderPath=cms_order_chatgpt_local_path('orders','content_studio',$orderId);
                if(is_file($localOrderPath)&&!is_link($localOrderPath)){
                    $localOrder=cms_order_chatgpt_json_read($localOrderPath);
                    if(($localOrder['module']??'')==='content_studio'&&($localOrder['order_id']??null)===$orderId&&!in_array(($localOrder['status']??''),['completed','superseded','cancelled','rejected'],true)&&($localOrder['queue_status']??null)!==$queueStatus){
                        cms_order_chatgpt_update_local_order('content_studio',$orderId,['queue_status'=>$queueStatus]);
                    }
                }
            }
            $orders[]=$order;
        }catch(Throwable $readError){
            error_log('Content Studio remote order reconciliation skipped '.substr($name,0,120).': '.get_class($readError).' / '.$readError->getMessage());
        }
    }
    usort($orders,static fn(array$a,array$b):int=>strcmp((string)($b['created_at']??''),(string)($a['created_at']??'')));
    $sync=cms_order_chatgpt_sync_module('content_studio');
    $imported=[];$ignored=$sync['ignored']??[];$failures=[];$deferred=[];
    foreach(cms_order_chatgpt_local_orders('content_studio')as$localOrder){
        $id=(string)($localOrder['order_id']??'');
        if(($localOrder['status']??'')==='returned')continue;
        $delivery=null;
        if(!content_studio_order_accepts_delivery($localOrder))continue;
        $localDeliveryPath=cms_order_chatgpt_local_path('deliveries','content_studio',$id);
        $remoteOrderPath=cms_order_chatgpt_remote_order_path('content_studio','orders',$id,$localOrder);
        $remoteDeliveryPath=cms_order_chatgpt_remote_order_path('content_studio','deliveries',$id,$localOrder);
        $remoteStatusPath=cms_order_chatgpt_remote_order_path('content_studio','status',$id,$localOrder);
        if(($localOrder['status']??'')!=='delivery_received'&&!is_file($localDeliveryPath))continue;
        if(($localOrder['status']??'')==='needs_revision'&&is_file($localDeliveryPath)){
            try{if((cms_order_chatgpt_local_delivery('content_studio',$id)['status']??'')==='duplicate_rejected')continue;}catch(Throwable $readDeliveryError){}
        }
        try{
            $delivery=cms_order_chatgpt_local_delivery('content_studio',$id);
            $expected=is_array($delivery['articles']??null)?count($delivery['articles']):0;
            content_studio_import_delivery($delivery,$id);
            content_studio_topic_index_publish(content_studio_topic_index_read());
            $orderData=cms_order_chatgpt_github_read_if_exists($remoteOrderPath);
            if(is_array($orderData)){
                if(($orderData['status']??'')!=='received'){
                    $orderEntry=content_studio_github_file_read($remoteOrderPath);
                    $orderData=$orderEntry['data'];$orderData['status']='received';$orderData['received_at']=gmdate(DATE_ATOM);
                    content_studio_github_file_write($remoteOrderPath,$orderData,'content-studio: mark received '.$id,$orderEntry['sha']);
                }
            }else{
                $archivePath=cms_order_chatgpt_remote_directory('content_studio','shared').'/archive-'.$id.'.json';
                $archivedOrder=cms_order_chatgpt_github_read_if_exists($archivePath);
                $archivedId=is_array($archivedOrder)?($archivedOrder['internal_order_id']??$archivedOrder['order_id']??null):null;
                if(!is_array($archivedOrder)||($archivedOrder['module']??null)!=='content_studio'||$archivedId!==$id
                    ||($archivedOrder['queue_status']??null)!=='completed'||($archivedOrder['delivery_file']??null)!==$remoteDeliveryPath){
                    throw new RuntimeException('سفارش فعال یا نسخه بایگانی‌شده پس از ورود مقاله قابل تأیید نیست.');
                }
            }
            cms_order_chatgpt_mark_completed('content_studio',$id,['article_count'=>$expected]);
            $imported[]=$id;
        }catch(Throwable $importError){
            $note=substr($importError->getMessage(),0,1500);
            $failures[]=['order_id'=>$id,'type'=>get_class($importError),'message'=>$note];
            $duplicateRejected=$importError instanceof ContentStudioDuplicateDeliveryException;
            if($duplicateRejected&&isset($delivery)&&is_array($delivery)){
                $delivery['status']='duplicate_rejected';$delivery['revision_note']=$note;
                try{
                    cms_order_chatgpt_json_write(cms_order_chatgpt_local_path('deliveries','content_studio',$id),$delivery);
                    cms_order_chatgpt_github_write($remoteDeliveryPath,$delivery,'Reject duplicate Content Studio delivery '.$id);
                }catch(Throwable $deliveryRevisionError){
                    error_log('Content Studio duplicate delivery rejection sync failed: '.get_class($deliveryRevisionError));
                }
            }else{
                error_log('Content Studio delivery import deferred: '.get_class($importError).' / '.$note);
            }
            if($duplicateRejected){
                try{
                    cms_order_chatgpt_update_local_order('content_studio',$id,['status'=>'needs_revision','status_note'=>$note]);
                    cms_order_chatgpt_github_write($remoteStatusPath,['schema_version'=>1,'module'=>'content_studio','site_id'=>cms_order_chatgpt_site_id(),'order_id'=>$id,'status'=>'needs_revision','updated_at'=>gmdate(DATE_ATOM),'note'=>$note],'Request revision for duplicate Content Studio order '.$id);
                }catch(Throwable $statusError){
                    error_log('Content Studio duplicate order status sync failed: '.get_class($statusError));
                }
            }
            if($duplicateRejected)$ignored[]=$id;else$deferred[]=$id;
        }
    }
    $localOrdersAfterSync=cms_order_chatgpt_local_orders('content_studio');$localStatusCounts=[];foreach($localOrdersAfterSync as$localOrderAfterSync){$localStatus=(string)($localOrderAfterSync['status']??'unknown');$localStatusCounts[$localStatus]=($localStatusCounts[$localStatus]??0)+1;}
    return['orders'=>$orders,'imported'=>$imported,'downloaded_deliveries'=>$sync['deliveries']??[],'statuses'=>$sync['statuses']??[],'ignored_statuses'=>$sync['ignored_statuses']??[],'ignored'=>$ignored,'deferred'=>$deferred,'failures'=>$failures,'sync_errors'=>$sync['errors']??[],'local_order_count'=>count($localOrdersAfterSync),'local_order_statuses'=>$localStatusCounts,'remote_order_count'=>count($orders),'batch_status'=>(string)($batchState['status']??'idle')];
}
function content_studio_sync():array {
    $lockPath=content_studio_storage_root().'/delivery-sync.lock';
    if(is_link(dirname($lockPath))||!is_dir(dirname($lockPath))||is_link($lockPath))throw new RuntimeException('مسیر قفل همگام‌سازی تحویل‌ها معتبر نیست.');
    $before=@lstat($lockPath);if($before!==false&&(($before['mode']??0)&0170000)!==0100000)throw new RuntimeException('نوع فایل قفل همگام‌سازی تحویل‌ها معتبر نیست.');
    $lock=@fopen($lockPath,'c+b');
    if(!$lock)throw new RuntimeException('قفل همگام‌سازی تحویل‌ها ساخته نشد.');
    try{$opened=@fstat($lock);$after=@lstat($lockPath);if(!is_array($opened)||(($opened['mode']??0)&0170000)!==0100000||!is_array($after)||(($after['mode']??0)&0170000)!==0100000||($opened['dev']??null)!==($after['dev']??null)||($opened['ino']??null)!==($after['ino']??null))throw new RuntimeException('هویت فایل قفل همگام‌سازی تحویل‌ها قابل تأیید نیست.');if(PHP_OS_FAMILY!=='Windows'){if(!@chmod($lockPath,0600))throw new RuntimeException('تنظیم مجوز خصوصی قفل همگام‌سازی تحویل‌ها ناموفق بود.');clearstatcache(true,$lockPath);$mode=@fstat($lock);$verifiedPath=@lstat($lockPath);if(!is_array($mode)||!is_array($verifiedPath)||($mode['dev']??null)!==($opened['dev']??null)||($mode['ino']??null)!==($opened['ino']??null)||($verifiedPath['dev']??null)!==($opened['dev']??null)||($verifiedPath['ino']??null)!==($opened['ino']??null)||(($mode['mode']??0)&0777)!==0600)throw new RuntimeException('مجوز خصوصی قفل همگام‌سازی تحویل‌ها قابل تأیید نیست.');}}catch(Throwable $e){fclose($lock);throw $e;}
    if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);throw new RuntimeException('همگام‌سازی تحویل‌های استودیو محتوا در حال اجراست؛ کمی بعد دوباره تلاش کنید.');}
    try{return content_studio_sync_unlocked();}
    finally{flock($lock,LOCK_UN);fclose($lock);}
}
function content_studio_deleted_article_path(string $file):string {
    if(preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}\\.json\\z/D',$file)!==1)throw new InvalidArgumentException('شناسه مقاله معتبر نیست.');
    return content_studio_storage_root().'/deleted-articles/'.$file;
}
function content_studio_article_is_deleted(string $file):bool {
    $path=content_studio_deleted_article_path($file);$stat=@lstat($path);if($stat===false)return false;if(is_link($path)||(($stat['mode']??0)&0170000)!==0100000)throw new RuntimeException('نشانگر حذف مقاله باید یک فایل عادی و بدون symlink باشد.');
    $tombstone=content_studio_json_read($path);$match=[];
    if(($tombstone['schema_version']??null)!==1||($tombstone['article_file']??null)!==$file||preg_match('/\A([0-9]{8}-[0-9]{6}-[a-f0-9]{8})-([0-9]{3})\.json\z/D',$file,$match)!==1||($tombstone['order_id']??null)!==$match[1]||($tombstone['article_number']??null)!==(int)$match[2]||!content_studio_deleted_at_is_valid($tombstone['deleted_at']??null))throw new RuntimeException('نشانگر حذف مقاله با هویت فایل معتبر تطبیق ندارد.');
    return true;
}
function content_studio_article_path(string $file):string {
    if(preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}\.json\z/D',$file)!==1)throw new InvalidArgumentException('شناسه مقاله معتبر نیست.');
    return content_studio_storage_root().'/articles/'.$file;
}
function content_studio_articles():array {
    $items=[];$paths=glob(content_studio_storage_root().'/articles/*.json');
    if(!is_array($paths))throw new RuntimeException('فهرست فایل‌های مقاله قابل خواندن نیست؛ محاسبه ظرفیت متوقف شد.');
    foreach($paths as$p){
        $stat=@lstat($p);
        if(!is_array($stat)||(($stat['mode']??0)&0170000)!==0100000||is_link($p))throw new RuntimeException('یکی از فایل‌های مقاله فایل عادی و معتبر نیست؛ محاسبه ظرفیت متوقف شد.');
        $file=basename($p);$match=[];
        if(preg_match('/\A([0-9]{8}-[0-9]{6}-[a-f0-9]{8})-([0-9]{3})\.json\z/D',$file,$match)!==1)throw new RuntimeException('نام یکی از فایل‌های مقاله معتبر نیست؛ محاسبه ظرفیت متوقف شد.');
        $a=content_studio_json_read($p);
        if(!is_array($a)||array_is_list($a)||!is_string($a['order_id']??null)||$a['order_id']!==$match[1]||!is_int($a['article_number']??null)||$a['article_number']!==(int)$match[2]||isset($a['state'])&&!is_array($a['state'])||isset($a['feedback'])&&!is_array($a['feedback']))throw new RuntimeException('محتوای یکی از فایل‌های مقاله با شناسه فایل سازگار نیست؛ محاسبه ظرفیت متوقف شد.');
        $a['_file']=$file;$items[]=$a;
    }
    usort($items,static fn(array$a,array$b):int=>strcmp((string)($b['received_at']??''),(string)($a['received_at']??'')));return$items;
}
function content_studio_feedback_index_path():string{return content_studio_storage_root().'/feedback-index.json';}
function content_studio_feedback_index_validate(array $index):array {
    if(($index['schema']??null)!==1||!is_array($index['items']??null)||!array_is_list($index['items'])||count($index['items'])>100000)throw new RuntimeException('ساختار فهرست بازخورد مقالات معتبر نیست؛ همگام‌سازی متوقف شد.');
    $seen=[];
    if(!content_studio_deleted_at_is_valid($index['updated_at']??null))throw new RuntimeException('زمان به‌روزرسانی فهرست بازخورد معتبر نیست.');
    foreach($index['items'] as $item){
        if(!is_array($item)||array_is_list($item))throw new RuntimeException('رکورد فهرست بازخورد معتبر نیست؛ همگام‌سازی متوقف شد.');
        $file=$item['article_file']??null;
        if(!is_string($file)||preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}\\.json\\z/D',$file)!==1||isset($seen[$file]))throw new RuntimeException('شناسه مقاله در فهرست بازخورد نامعتبر یا تکراری است.');
        $seen[$file]=true;
        foreach(['order_id','title','slug','rating','note','updated_at'] as $key)if(!is_string($item[$key]??null))throw new RuntimeException('فیلد متنی رکورد بازخورد معتبر نیست.');
        $fileMatch=[];if(preg_match('/\\A([0-9]{8}-[0-9]{6}-[a-f0-9]{8})-[0-9]{3}\\.json\\z/D',$file,$fileMatch)!==1||$item['order_id']!==$fileMatch[1]||!in_array($item['rating'],['unrated','like','dislike'],true)||content_studio_text_length($item['title'])>360||strlen($item['note'])>1200||!content_studio_deleted_at_is_valid($item['updated_at']))throw new RuntimeException('مقادیر، شناسه سفارش یا زمان رکورد بازخورد معتبر نیست.');
        if(!is_bool($item['archived']??null)||!is_bool($item['deleted']??null)||!is_array($item['history']??null)||!array_is_list($item['history'])||count($item['history'])>12)throw new RuntimeException('وضعیت یا سابقه رکورد بازخورد معتبر نیست.');
        foreach($item['history'] as $event){
            if(!is_array($event)||array_is_list($event)||!in_array($event['action']??null,['like','dislike','edit_title','archive','restore','delete'],true)||!content_studio_deleted_at_is_valid($event['at']??null))throw new RuntimeException('رویداد سابقه بازخورد معتبر نیست.');
            if(isset($event['note'])&&(!is_string($event['note'])||strlen($event['note'])>1200))throw new RuntimeException('توضیح رویداد بازخورد معتبر نیست.');
            if(isset($event['title'])&&(!is_string($event['title'])||content_studio_text_length($event['title'])>360))throw new RuntimeException('عنوان رویداد بازخورد معتبر نیست.');
        }
    }
    return $index;
}
function content_studio_feedback_index_read():array {
    return content_studio_feedback_index_validate(content_studio_json_read(content_studio_feedback_index_path(),['schema'=>1,'updated_at'=>gmdate(DATE_ATOM),'items'=>[]]));
}
function content_studio_feedback_index_seed_unlocked():array {
    $index=content_studio_feedback_index_read();$byFile=[];
    foreach($index['items'] as $entry)$byFile[(string)$entry['article_file']]=$entry;
    foreach(content_studio_articles() as $article){
        $file=(string)($article['_file']??'');
        if(preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}\\.json\\z/D',$file)!==1)throw new RuntimeException('شناسه مقاله برای بازسازی فهرست بازخورد معتبر نیست.');
        $feedback=is_array($article['feedback']??null)?$article['feedback']:[];
        $history=$feedback['history']??[];if(!is_array($history)||!array_is_list($history))throw new RuntimeException('سابقه بازخورد مقاله برای بازسازی فهرست معتبر نیست.');
        $byFile[$file]=[
            'article_file'=>$file,
            'order_id'=>(string)($article['order_id']??''),
            'title'=>(string)($article['title']??''),
            'slug'=>(string)($article['slug']??''),
            'rating'=>(string)($feedback['rating']??'unrated'),
            'archived'=>(bool)($feedback['archived']??false),
            'deleted'=>(bool)($feedback['deleted']??false),
            'note'=>(string)($feedback['note']??''),
            'updated_at'=>(string)($feedback['updated_at']??$article['received_at']??gmdate(DATE_ATOM)),
            'history'=>array_slice($history,-12),
        ];
    }
    $index['schema']=1;$index['updated_at']=gmdate(DATE_ATOM);$index['items']=array_values($byFile);
    $index=content_studio_feedback_index_validate($index);
    content_studio_json_write(content_studio_feedback_index_path(),$index);
    return$index;
}
function content_studio_feedback_index_sync_state_path():string{return content_studio_storage_root().'/feedback-index-sync.json';}
function content_studio_feedback_index_sync_state_clear():void {
    $path=content_studio_feedback_index_sync_state_path();$stat=@lstat($path);
    if($stat===false)return;
    if((($stat['mode']??0)&0170000)!==0100000||is_link($path))throw new RuntimeException('فایل وضعیت همگام‌سازی بازخورد معتبر نیست.');
    if(!@unlink($path))throw new RuntimeException('وضعیت همگام‌سازی بازخورد پس از انتشار پاک نشد.');
    clearstatcache(true,$path);if(@lstat($path)!==false)throw new RuntimeException('پاک‌شدن وضعیت همگام‌سازی بازخورد تأیید نشد.');
}
function content_studio_feedback_index_publish(array $index):void {
    $index=content_studio_feedback_index_validate($index);
    $index['site_id']=cms_order_chatgpt_site_id();
    $itemsJson=json_encode($index['items'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    content_studio_json_write(content_studio_feedback_index_sync_state_path(),['schema'=>1,'status'=>'pending','items_hash'=>hash('sha256',$itemsJson),'updated_at'=>gmdate(DATE_ATOM)]);
    $path=cms_order_chatgpt_remote_directory('content_studio','shared').'/feedback-index.json';
    try{
        $current=content_studio_github_file_read($path);
        content_studio_shared_index_assert_site_owner($current['data'],'فهرست بازخورد GitHub');
        if(json_encode($current['data']['items']??[],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)===$itemsJson){content_studio_feedback_index_sync_state_clear();return;}
        content_studio_github_file_write($path,$index,'content-studio: publish editorial feedback index',$current['sha']);
    }catch(RuntimeException $e){
        if(!str_contains($e->getMessage(),'پیدا نشد'))throw $e;
        content_studio_github_file_write($path,$index,'content-studio: create editorial feedback index');
    }
    content_studio_feedback_index_sync_state_clear();
}
function content_studio_feedback_index_recover_pending():bool {
    $lock=content_studio_feedback_index_lock();
    try{
        $markerPath=content_studio_feedback_index_sync_state_path();$stat=@lstat($markerPath);
        if($stat===false)return false;
        if(is_link($markerPath)||(($stat['mode']??0)&0170000)!==0100000)throw new RuntimeException('نشانگر همگام‌سازی بازخورد معتبر نیست.');
        $marker=content_studio_json_read($markerPath);
        if(($marker['schema']??null)!==1||($marker['status']??null)!=='pending'||!is_string($marker['items_hash']??null)||preg_match('/\\A[a-f0-9]{64}\\z/D',$marker['items_hash'])!==1||!content_studio_deleted_at_is_valid($marker['updated_at']??null))throw new RuntimeException('ساختار نشانگر همگام‌سازی بازخورد معتبر نیست.');
        $index=content_studio_feedback_index_read();
        $itemsJson=json_encode($index['items'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $localHash=hash('sha256',$itemsJson);
        if(!hash_equals($marker['items_hash'],$localHash)){
            error_log('[Content Studio] Pending feedback sync marker differs from local index; publishing latest validated local index.');
        }
        content_studio_feedback_index_publish($index);
        return true;
    }finally{content_studio_feedback_index_unlock($lock);}
}
function content_studio_feedback_index_lock() {
    $dir=content_studio_storage_root();$path=$dir.'/feedback-index.lock';
    if(is_link($dir)||!is_dir($dir)||is_link($path))throw new RuntimeException('مسیر قفل بازخورد مقاله معتبر نیست.');
    $before=@lstat($path);if($before!==false&&(($before['mode']??0)&0170000)!==0100000)throw new RuntimeException('نوع فایل قفل بازخورد مقاله معتبر نیست.');
    $handle=@fopen($path,'c+b');if(!is_resource($handle))throw new RuntimeException('قفل بازخورد مقاله ایجاد نشد.');
    try{
        $opened=@fstat($handle);$after=@lstat($path);
        if(!is_array($opened)||(($opened['mode']??0)&0170000)!==0100000||!is_array($after)||(($after['mode']??0)&0170000)!==0100000||($opened['dev']??null)!==($after['dev']??null)||($opened['ino']??null)!==($after['ino']??null))throw new RuntimeException('هویت فایل قفل بازخورد مقاله قابل تأیید نیست.');
        if(PHP_OS_FAMILY!=='Windows'){
            if(!@chmod($path,0600))throw new RuntimeException('مجوز خصوصی قفل بازخورد مقاله تنظیم نشد.');
            clearstatcache(true,$path);$mode=@fstat($handle);$verified=@lstat($path);
            if(!is_array($mode)||!is_array($verified)||($mode['dev']??null)!==($opened['dev']??null)||($mode['ino']??null)!==($opened['ino']??null)||($verified['dev']??null)!==($opened['dev']??null)||($verified['ino']??null)!==($opened['ino']??null)||(($mode['mode']??0)&0777)!==0600)throw new RuntimeException('مجوز خصوصی قفل بازخورد مقاله قابل تأیید نیست.');
        }
        if(!flock($handle,LOCK_EX|LOCK_NB))throw new RuntimeException('فهرست بازخورد مقاله در حال به‌روزرسانی است؛ دوباره تلاش کنید.');
        return $handle;
    }catch(Throwable $e){fclose($handle);throw $e;}
}
function content_studio_feedback_index_unlock($handle):void {
    if(is_resource($handle)){flock($handle,LOCK_UN);fclose($handle);}
}
function content_studio_feedback_sync_article(array $article,string $file):void {
    $lock=content_studio_feedback_index_lock();
    try{
        $latest=content_studio_json_read(content_studio_article_path($file));
        $article=$latest;
        $index=content_studio_feedback_index_read();$items=$index['items'];
        $entry=['article_file'=>$file,'order_id'=>(string)($article['order_id']??''),'title'=>(string)($article['title']??''),'slug'=>(string)($article['slug']??''),'rating'=>(string)($article['feedback']['rating']??'unrated'),'archived'=>(bool)($article['feedback']['archived']??false),'deleted'=>(bool)($article['feedback']['deleted']??false),'note'=>(string)($article['feedback']['note']??''),'updated_at'=>(string)($article['feedback']['updated_at']??$article['received_at']??gmdate(DATE_ATOM)),'history'=>array_slice(is_array($article['feedback']['history']??null)?$article['feedback']['history']:[],-12)];
        $found=false;foreach($items as$i=>$item){if(is_array($item)&&($item['article_file']??'')===$file){$items[$i]=$entry;$found=true;break;}}
        if(!$found)$items[]=$entry;
        $index['schema']=1;$index['updated_at']=gmdate(DATE_ATOM);$index['items']=array_values($items);$index=content_studio_feedback_index_validate($index);
        content_studio_json_write(content_studio_feedback_index_path(),$index);content_studio_feedback_index_publish($index);
    }finally{content_studio_feedback_index_unlock($lock);}
}
function content_studio_article_feedback_action(string $file,string $action,string $note='',string $title=''):array {
    if(!in_array($action,['like','dislike','edit_title','archive','restore'],true))throw new InvalidArgumentException('عملیات بازخورد معتبر نیست.');
    if(strlen($note)>1200||preg_match('//u',$note)!==1)throw new InvalidArgumentException('توضیح بازخورد معتبر نیست.');
    $lock=content_studio_queue_control_lock();
    try{
    if(content_studio_article_is_deleted($file))throw new InvalidArgumentException('این مقاله از بانک حذف شده است.');
    if($action==='archive')content_studio_batch_assert_article_mutable($file);
    $path=content_studio_article_path($file);$article=content_studio_json_read($path);$feedback=is_array($article['feedback']??null)?$article['feedback']:['rating'=>'unrated','archived'=>false,'note'=>'','history'=>[]];
    if($action==='edit_title'){
        $state=is_array($article['state']??null)?$article['state']:[];$base=substr($file,0,-5);$hasQueue=false;
        foreach(['website','social']as$type){$queuePath=content_studio_storage_root().'/queue/'.$base.'-'.$type.'.json';$queueStat=@lstat($queuePath);if($queueStat===false)continue;if(is_link($queuePath)||(($queueStat['mode']??0)&0170000)!==0100000)throw new RuntimeException('فایل صف مقاله باید فایل عادی و بدون symlink باشد؛ ویرایش عنوان متوقف شد.');try{$queue=content_studio_json_read($queuePath);if(($queue['status']??'')!=='cancelled')$hasQueue=true;}catch(Throwable $e){$hasQueue=true;}}
        if($hasQueue||is_array($state['cms_draft']??null)||trim((string)($state['website_schedule_at']??''))!==''||trim((string)($state['social_schedule_at']??''))!=='')throw new InvalidArgumentException('پس از ساخت پیش‌نویس یا زمان‌بندی، عنوان را از مسیر ویرایش همان محتوا تغییر دهید تا نسخه‌ها از هم جدا نشوند.');
        $title=trim($title);if($title===''||content_studio_text_length($title)>360||preg_match('//u',$title)!==1)throw new InvalidArgumentException('عنوان باید بین ۱ تا ۳۶۰ نویسه باشد.');
        $article['title']=$title;
    }elseif($action==='archive'){
        $state=is_array($article['state']??null)?$article['state']:[];$draft=$state['cms_draft']??null;if(is_array($draft)&&($draft['status']??'')==='draft')throw new InvalidArgumentException('این مقاله پیش‌نویس فعال در CMS دارد؛ ابتدا آن را وارد صف انتشار کنید یا وضعیت پیش‌نویس را در CMS تعیین تکلیف کنید.');
        $base=substr($file,0,-5);foreach(['website','social']as$type){$queuePath=content_studio_storage_root().'/queue/'.$base.'-'.$type.'.json';$queueStat=@lstat($queuePath);if($queueStat===false)continue;if(is_link($queuePath)||(($queueStat['mode']??0)&0170000)!==0100000)throw new RuntimeException('فایل صف مقاله باید فایل عادی و بدون symlink باشد؛ بایگانی متوقف شد.');$queue=content_studio_json_read($queuePath);if(in_array(($queue['status']??''),['queued','processing','failed','partial_failed','needs_review'],true))throw new InvalidArgumentException('ابتدا صف فعال یا ناموفق این مقاله را لغو یا تعیین تکلیف کنید؛ سپس مقاله را بایگانی کنید.');}
        $feedback['archived']=true;
    }elseif($action==='like'||$action==='dislike'){$feedback['rating']=$action;}
    elseif($action==='restore'){$feedback['archived']=false;}
    if($note!=='')$feedback['note']=$note;
    $event=['action'=>$action,'at'=>gmdate(DATE_ATOM)];if($note!=='')$event['note']=$note;if($action==='edit_title')$event['title']=$title;
    $history=is_array($feedback['history']??null)?$feedback['history']:[];$history[]=$event;$feedback['history']=array_slice($history,-50);$feedback['updated_at']=$event['at'];
    $article['feedback']=$feedback;content_studio_json_write($path,$article);
    $sig=content_studio_topic_signature($article);$sig['order_id']=(string)($article['order_id']??'');$sig['article_file']=$file;$sig['indexed_at']=gmdate(DATE_ATOM);
    if($sig['title']!=='')content_studio_topic_index_upsert([$sig]);
    content_studio_feedback_sync_article($article,$file);
    }finally{content_studio_queue_control_unlock($lock);}
    return $article;
}
function content_studio_article_delete(string $file,bool $allowActiveBatch=false,bool $queueLockHeld=false):array {
    $lock=$queueLockHeld?null:content_studio_queue_control_lock();
    try{
    content_studio_batch_assert_article_mutable($file,$allowActiveBatch);
    $path=content_studio_article_path($file);$sourceStat=@lstat($path);$tombstonePath=content_studio_deleted_article_path($file);
    if($sourceStat===false){
        $tombstoneStat=@lstat($tombstonePath);
        if(!is_array($tombstoneStat)||(($tombstoneStat['mode']??0)&0170000)!==0100000||is_link($tombstonePath))throw new RuntimeException('فایل مقاله وجود ندارد و نشانگر حذف معتبر برای بازیابی عملیات پیدا نشد.');
        $existingTombstone=content_studio_json_read($tombstonePath);$fileMatch=[];
        if(($existingTombstone['schema_version']??null)!==1||($existingTombstone['article_file']??null)!==$file||preg_match('/\\A([0-9]{8}-[0-9]{6}-[a-f0-9]{8})-([0-9]{3})\\.json\\z/D',$file,$fileMatch)!==1||($existingTombstone['order_id']??null)!==$fileMatch[1]||($existingTombstone['article_number']??null)!==(int)$fileMatch[2]||!content_studio_deleted_at_is_valid($existingTombstone['deleted_at']??null))throw new RuntimeException('نشانگر حذف با نام و هویت مقاله تطبیق ندارد؛ بازیابی حذف متوقف شد.');
        content_studio_topic_index_remove($file);
        return ['article_file'=>$file,'title'=>(string)($existingTombstone['title']??''),'deleted'=>true];
    }
    if(!is_array($sourceStat)||(($sourceStat['mode']??0)&0170000)!==0100000||is_link($path))throw new RuntimeException('فایل مقاله برای حذف باید فایل عادی و بدون symlink باشد.');
    $article=content_studio_json_read($path);
    $state=is_array($article['state']??null)?$article['state']:[];
    if(is_array($state['cms_draft']??null)||trim((string)($state['website_schedule_at']??''))!==''||trim((string)($state['social_schedule_at']??''))!=='')throw new InvalidArgumentException('مقاله دارای پیش‌نویس یا زمان‌بندی است؛ ابتدا وضعیت آن را در CMS و صف‌ها تعیین تکلیف کنید.');
    $base=substr($file,0,-5);
    foreach(['website','social']as$type){$queuePath=content_studio_storage_root().'/queue/'.$base.'-'.$type.'.json';$queueStat=@lstat($queuePath);if($queueStat!==false)throw new InvalidArgumentException('برای جلوگیری از حذف سابقه انتشار، ابتدا وضعیت صف مقاله را تعیین تکلیف کنید.');}
    $tombstonePath=content_studio_deleted_article_path($file);$tombstoneStat=@lstat($tombstonePath);
    if($tombstoneStat!==false){
        if(!is_array($tombstoneStat)||(($tombstoneStat['mode']??0)&0170000)!==0100000||is_link($tombstonePath))throw new RuntimeException('نشانگر حذف مقاله باید فایل عادی و بدون symlink باشد.');
        $existingTombstone=content_studio_json_read($tombstonePath);
        if(($existingTombstone['schema_version']??null)!==1||($existingTombstone['article_file']??null)!==$file||($existingTombstone['order_id']??null)!==(string)($article['order_id']??'')||($existingTombstone['article_number']??null)!==(int)($article['article_number']??0)||!content_studio_deleted_at_is_valid($existingTombstone['deleted_at']??null))throw new RuntimeException('نشانگر حذف موجود با مقاله تطبیق ندارد؛ حذف مجدد متوقف شد.');
    }
    if($tombstoneStat===false){
        $feedback=is_array($article['feedback']??null)?$article['feedback']:[];
        $history=is_array($feedback['history']??null)?$feedback['history']:[];
        $history[]=['action'=>'delete','at'=>gmdate(DATE_ATOM)];
        $article['feedback']=$feedback+['rating'=>'unrated','note'=>'','history'=>[]];
        $article['feedback']['archived']=true;$article['feedback']['deleted']=true;$article['feedback']['history']=array_slice($history,-50);$article['feedback']['updated_at']=gmdate(DATE_ATOM);
        $tombstone=['schema_version'=>1,'article_file'=>$file,'order_id'=>(string)($article['order_id']??''),'article_number'=>(int)($article['article_number']??0),'title'=>(string)($article['title']??''),'slug'=>(string)($article['slug']??''),'deleted_at'=>gmdate(DATE_ATOM)];
        content_studio_json_write($tombstonePath,$tombstone);
    }else{
        $article['feedback']['archived']=true;$article['feedback']['deleted']=true;$article['feedback']['updated_at']=gmdate(DATE_ATOM);
    }
    content_studio_json_write($path,$article);
    content_studio_feedback_sync_article($article,$file);
    if(is_link($path)||!is_file($path)||!@unlink($path))throw new RuntimeException('ثبت حذف مقاله کامل نشد؛ عملیات را دوباره بررسی کنید.');
    content_studio_topic_index_remove($file);
    return ['article_file'=>$file,'title'=>(string)($article['title']??''),'deleted'=>true];
    }finally{if(!$queueLockHeld)content_studio_queue_control_unlock($lock);}
}
function content_studio_queue_retry_datetime_is_valid(mixed $value):bool {
    if(!is_string($value)||strlen($value)!==25)return false;
    $date=DateTimeImmutable::createFromFormat('!'.DATE_ATOM,$value);$errors=DateTimeImmutable::getLastErrors();
    return $date instanceof DateTimeImmutable&&($errors===false||(($errors['warning_count']??1)===0&&($errors['error_count']??1)===0))&&$date->format(DATE_ATOM)===$value&&$date->format('P')==='+03:30';
}

function content_studio_daily_schedule_local_datetime(string $schedule): DateTimeImmutable {
    if(preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-][0-9]{2}:[0-9]{2})\z/D',$schedule)!==1){
        throw new InvalidArgumentException('زمان صف باید تاریخ ISO 8601 همراه با منطقه زمانی معتبر باشد.');
    }
    try{$date=new DateTimeImmutable($schedule);$errors=DateTimeImmutable::getLastErrors();}catch(Throwable $exception){
        throw new InvalidArgumentException('زمان صف معتبر نیست.',0,$exception);
    }
    if(is_array($errors)&&($errors['warning_count']>0||$errors['error_count']>0)){
        throw new InvalidArgumentException('تاریخ یا منطقه زمانی صف معتبر نیست.');
    }
    $normalizedInput=str_ends_with($schedule,'Z')?substr($schedule,0,-1).'+00:00':$schedule;
    if($date->format('Y-m-d\\TH:i:sP')!==$normalizedInput){
        throw new InvalidArgumentException('تاریخ یا اختلاف ساعت صف معتبر و دقیق نیست.');
    }
    $local=$date->setTimezone(new DateTimeZone('Asia/Tehran'));
    if($local->format('H:i:s')!=='11:00:00'){
        throw new InvalidArgumentException('زمان انتشار محتوای روزانه باید دقیقاً ساعت ۱۱:۰۰ به وقت تهران باشد.');
    }
    return $local;
}
function content_studio_complete_article(PDO $pdo,int $actorId,string $file):array {
    $destinationConfig=content_studio_social_destination_config();
    if($destinationConfig['url']===''||$destinationConfig['token']==='')throw new RuntimeException('اتصال مرکز عملیات به سایت مقصد تنظیم نشده است.');
    $websiteLock=content_studio_queue_control_lock();
    try{
    if(content_studio_article_is_deleted($file))throw new InvalidArgumentException('مقاله حذف‌شده قابل تکمیل نیست.');
    $article=content_studio_json_read(content_studio_article_path($file));
    content_studio_assert_article_media_site_ownership($pdo,$article);
    if(!empty($article['feedback']['archived']))throw new InvalidArgumentException('مقاله بایگانی‌شده قابل تکمیل نیست؛ ابتدا آن را به بانک فعال بازگردانید.');
    if(!is_array($article['state']['website_image']??null)||!is_array($article['state']['social_image']??null))throw new InvalidArgumentException('برای تکمیل، تصویر وب‌سایت و تصویر شبکه اجتماعی را بارگذاری کنید.');
    if(content_studio_social_enabled_channels()===[])throw new InvalidArgumentException('ابتدا اتصال مرکز عملیات به سایت آنلاین را در تنظیمات اتصالات تکمیل و حداقل یک شبکه مجاز انتخاب کن.');
    content_studio_create_cms_draft_unlocked($pdo,$actorId,$article,$file);
        if(content_studio_article_is_deleted($file))throw new InvalidArgumentException('مقاله حذف‌شده قابل تکمیل نیست.');
        $path=content_studio_article_path($file);$article=content_studio_json_read($path);
        content_studio_assert_article_media_site_ownership($pdo,$article);
        if(!empty($article['feedback']['archived']))throw new InvalidArgumentException('مقاله بایگانی‌شده قابل تکمیل نیست؛ ابتدا آن را به بانک فعال بازگردانید.');
        $state=$article['state']??[];
        if(!is_array($state['website_image']??null)||!is_array($state['social_image']??null)||!is_array($state['cms_draft']??null))throw new RuntimeException('اطلاعات تصاویر یا پیش‌نویس مقاله کامل نیست.');
        $channels=content_studio_social_enabled_channels();if($channels===[])throw new InvalidArgumentException('ابتدا اتصال مرکز عملیات به سایت آنلاین را در تنظیمات اتصالات تکمیل و آزمایش کن.');
        $websiteName=str_replace('.json','',$file).'-website.json';
        $websitePath=content_studio_storage_root().'/queue/'.$websiteName;
        foreach([$websitePath] as $queuePath){
            if(is_link($queuePath)||(file_exists($queuePath)&&!is_file($queuePath)))throw new RuntimeException('مسیر یکی از صف‌های انتشار معتبر یا امن نیست.');
        }
        $existingWebsite=is_file($websitePath)?content_studio_json_read($websitePath):null;
        if(is_array($existingWebsite))content_studio_assert_queue_article_consistency($existingWebsite,$article,$file,'website');
        $remoteState=is_array($state['social_destination_queue']??null)?$state['social_destination_queue']:[];
        $existingSocial=$remoteState!==[]?['article_file'=>$file,'queue_type'=>'social','schedule_policy'=>'daily_content','schedule_at'=>(string)($remoteState['schedule_at']??''),'status'=>(string)($remoteState['status']??'queued'),'retry_count'=>0]:null;
        if(!is_array($existingWebsite)&&($state['cms_draft']['status']??'draft')!=='draft')throw new InvalidArgumentException('پیش‌نویس این مقاله قبلاً منتشر شده و صف وب‌سایت فعالی برای تکمیل ندارد.');
$schedule='';$socialSchedule='';$hasManualRetry=false;
        foreach([$existingWebsite,$existingSocial] as $existing){
            if(!is_array($existing)||($existing['status']??'')==='cancelled')continue;
            if(($existing['article_file']??'')!==$file||($existing['schedule_policy']??'')!=='daily_content')throw new RuntimeException('یک صف قبلی با این مقاله وجود دارد که با چرخه انتشار روزانه سازگار نیست.');
            if(!in_array(($existing['status']??''),['queued','processing','published','sent','failed','partial_failed','needs_review','cancelled'],true))throw new RuntimeException('وضعیت صف قبلی اجازه تکمیل مجدد را نمی‌دهد.');
            $candidate=$existing['schedule_at']??null;
            $retryCount=$existing['retry_count']??0;
            if(!is_int($retryCount)||$retryCount<0||$retryCount>3)throw new RuntimeException('شمارنده تلاش مجدد صف قبلی معتبر نیست.');
            if($retryCount>0){
                if(!is_string($existing['manual_retry_at']??null)||!content_studio_deleted_at_is_valid($existing['manual_retry_at'])||!content_studio_queue_retry_datetime_is_valid($candidate))throw new RuntimeException('زمان تلاش مجدد صف قبلی معتبر نیست.');
                $hasManualRetry=true;continue;
            }
            if(isset($existing['manual_retry_at'])||!is_string($candidate))throw new RuntimeException('زمان صف قبلی با شمارنده تلاش مجدد سازگار نیست.');
            if(($existing['queue_type']??'')==='social'){
                if(($existingSocial['retry_count']??0)===0&&($existingSocial['schedule_at']??'')!==$schedule)$socialSchedule=(string)$existingSocial['schedule_at'];
                else $socialSchedule=$candidate;
                continue;
            }
            content_studio_daily_schedule_local_datetime($candidate);
            if($schedule!==''&&$schedule!==$candidate)throw new RuntimeException('زمان صف وب‌سایت با برنامه اصلی آن یکسان نیست؛ نیاز به بررسی دستی دارد.');
            $schedule=$candidate;
        }
        if($hasManualRetry){
            if(!is_array($existingWebsite)||!is_array($existingSocial))throw new RuntimeException('پس از تلاش مجدد، هر دو صف وب‌سایت و شبکه اجتماعی باید موجود باشند؛ تکمیل مجدد متوقف شد.');
            $originalSchedule=$state['completion_schedule_at']??null;
            if(!is_string($originalSchedule))throw new RuntimeException('زمان برنامه اصلی مقاله برای تکمیل مجدد موجود نیست.');
            content_studio_daily_schedule_local_datetime($originalSchedule);
            $schedule=$originalSchedule;
        }
        $slotSettings=content_studio_slot_settings();$timeParts=array_map('intval',explode(':',(string)$slotSettings['publish_time']));
        $zone=new DateTimeZone((string)$slotSettings['timezone']);
        if($schedule===''){
            $now=new DateTimeImmutable('now',$zone);$candidate=$now->setTime($timeParts[0],$timeParts[1]);
            if($candidate<=$now)$candidate=$candidate->modify('+1 day');
            foreach(content_studio_queue_items() as $queued){
                if(!in_array(($queued['queue_type']??''),['website','social'],true)||!in_array(($queued['status']??''),['queued','processing','needs_review','failed','partial_failed'],true))continue;
                if(($queued['retry_count']??0)>0)continue;
                try{$at=content_studio_daily_schedule_local_datetime((string)$queued['schedule_at']);}catch(Throwable $e){throw new RuntimeException('زمان یکی از صف‌های روزانه برای محاسبه نوبت بعدی معتبر نیست.',0,$e);}
                if($at>=$candidate)$candidate=$at->modify('+1 day')->setTime($timeParts[0],$timeParts[1]);
            }
            $schedule=$candidate->format(DATE_ATOM);
        }
        if($socialSchedule==='')$socialSchedule=$schedule;
        $date=content_studio_daily_schedule_local_datetime($schedule);$localDate=$date->format('Y-m-d\TH:i');
        $base=['schema_version'=>1,'article_file'=>$file,'title'=>(string)$article['title'],'schedule_at'=>$schedule,'timezone'=>$zone->getName(),'schedule_policy'=>'daily_content','status'=>'queued','updated_at'=>gmdate(DATE_ATOM)];
        if(!is_file($websitePath)||(($existingWebsite['status']??'')==='cancelled')){
            content_studio_json_write($websitePath,$base+['queue_type'=>'website','channels'=>[],'social_content'=>[],'image'=>$state['website_image'],'cms_draft'=>$state['cms_draft']]);
        }elseif(($existingWebsite['retry_count']??0)===0&&($existingWebsite['schedule_at']??'')!==$schedule)throw new RuntimeException('زمان صف وب‌سایت با زمان انتشار مشترک مطابقت ندارد.');
        $socialQueueBase=$base;$socialQueueBase['schedule_at']=$socialSchedule;
        $remoteResult=content_studio_social_destination_deliver($pdo,$article,$file,$socialQueueBase+['queue_type'=>'social','channels'=>$channels,'social_content'=>$article['social']??[],'image'=>$state['social_image']]);
        $confirmedSocialSchedule=$remoteResult['schedule_at']!==''?$remoteResult['schedule_at']:$socialSchedule;
        $article['state']['social_destination_queue']=['queue_file'=>$remoteResult['queue_file'],'status'=>$remoteResult['status'],'schedule_at'=>$confirmedSocialSchedule,'source_hash'=>$remoteResult['source_hash']??'','destination_url'=>$destinationConfig['url'],'delivered_at'=>gmdate(DATE_ATOM)];
        $article['state']['website_schedule_at']=$localDate;$article['state']['social_schedule_at']=$confirmedSocialSchedule;
        $article['state']['completion_schedule_at']=$schedule;
        content_studio_json_write($path,$article);
    }finally{content_studio_queue_control_unlock($websiteLock);}
    return ['article_file'=>$file,'schedule_at'=>$schedule,'replacement_orders'=>[]];
}
function content_studio_queue_items():array {
    $items=[];$paths=glob(content_studio_storage_root().'/queue/*.json');
    if(!is_array($paths))throw new RuntimeException('فهرست فایل‌های صف انتشار قابل خواندن نیست؛ زمان‌بندی متوقف شد.');
    foreach($paths as$p){
        $name=basename($p);$queueFileStat=@lstat($p);
        if(!is_array($queueFileStat)||(($queueFileStat['mode']??0)&0170000)!==0100000||is_link($p)){error_log('Content Studio ignored symbolic link in queue directory: '.$name);throw new RuntimeException('یکی از ورودی‌های صف فایل عادی و امن نیست؛ پردازش صف متوقف شد: '.$name);}
        $match=[];
        if(preg_match('/\A([0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3})-(social|website)\.json\z/D',$name,$match)!==1){error_log('Content Studio found malformed queue JSON filename and left it untouched: '.$name);throw new RuntimeException('نام یکی از فایل‌های صف معتبر نیست؛ پردازش صف متوقف شد: '.$name);}
        if($match[2]==='social')continue; // Social queue is owned and read by core.
        try{
            try{$item=content_studio_json_read($p);}catch(JsonException $error){throw $error;}catch(Throwable $error){error_log('Content Studio could not safely read queue file; left it untouched: '.$name);throw $error;}
            if(!is_array($item)||array_is_list($item)||($item['schema_version']??null)!==1||($item['article_file']??null)!==$match[1].'.json'||($item['queue_type']??null)!==$match[2])throw new RuntimeException('نسخه ساختار، شناسه مقاله یا نوع صف معتبر نیست: '.$name);
            if(($item['schedule_policy']??null)!=='daily_content'||($item['timezone']??null)!=='Asia/Tehran'||!is_string($item['schedule_at']??null))throw new RuntimeException('سیاست، منطقه زمانی یا زمان انتشار صف معتبر نیست: '.$name);
            $retryCount=$item['retry_count']??0;
            if(!is_int($retryCount)||$retryCount<0||$retryCount>3)throw new RuntimeException('شمارنده تلاش مجدد صف معتبر نیست: '.$name);
            if($retryCount===0){
                if(isset($item['manual_retry_at']))throw new RuntimeException('نشانگر تلاش مجدد دستی با شمارنده صف سازگار نیست: '.$name);
                content_studio_daily_schedule_local_datetime($item['schedule_at']);
            }else{
                $retryAt=$item['manual_retry_at']??null;
                if(!is_string($retryAt)||!content_studio_deleted_at_is_valid($retryAt)||!content_studio_queue_retry_datetime_is_valid($item['schedule_at']))throw new RuntimeException('زمان تلاش مجدد دستی صف معتبر نیست: '.$name);
            }
            if(!is_string($item['status']??null)||!in_array($item['status'],['queued','processing','published','sent','failed','partial_failed','needs_review','cancelled'],true))throw new RuntimeException('وضعیت صف انتشار معتبر نیست: '.$name);
            $item['_file']=$name;$items[]=$item;
        }catch(JsonException $error){
            clearstatcache(true,$p);$beforeQuarantine=@lstat($p);
            if(!is_array($beforeQuarantine)||(($beforeQuarantine['mode']??0)&0170000)!==0100000||($beforeQuarantine['dev']??null)!==($queueFileStat['dev']??null)||($beforeQuarantine['ino']??null)!==($queueFileStat['ino']??null))throw new RuntimeException('هویت فایل صف پیش از قرنطینه تغییر کرده است؛ پردازش صف متوقف شد: '.$name,0,$error);
            $quarantine=$p.'.invalid-'.bin2hex(random_bytes(12));
            if(file_exists($quarantine)||is_link($quarantine)||!@rename($p,$quarantine))throw new RuntimeException('فایل صف خراب است و انتقال امن آن به قرنطینه ناموفق بود: '.$name,0,$error);
            clearstatcache(true,$quarantine);$quarantineStat=@lstat($quarantine);
            if(!is_array($quarantineStat)||(($quarantineStat['mode']??0)&0170000)!==0100000||($quarantineStat['dev']??null)!==($queueFileStat['dev']??null)||($quarantineStat['ino']??null)!==($queueFileStat['ino']??null))throw new RuntimeException('هویت فایل منتقل‌شده به قرنطینه قابل تأیید نیست: '.$name);
            if(PHP_OS_FAMILY!=='Windows'&&!@chmod($quarantine,0600))throw new RuntimeException('مجوز فایل قرنطینه امن نشد؛ پردازش صف متوقف شد: '.$name);
            clearstatcache(true,$quarantine);$verifiedQuarantine=@lstat($quarantine);
            if(!is_array($verifiedQuarantine)||($verifiedQuarantine['dev']??null)!==($queueFileStat['dev']??null)||($verifiedQuarantine['ino']??null)!==($queueFileStat['ino']??null)||(PHP_OS_FAMILY!=='Windows'&&(($verifiedQuarantine['mode']??0)&0777)!==0600))throw new RuntimeException('هویت یا مجوز فایل قرنطینه پس از تغییر قابل تأیید نیست: '.$name);
            error_log('Content Studio quarantined malformed queue file; queue planning stopped for manual review: '.$name);
            throw new RuntimeException('یکی از فایل‌های صف خراب بود و به قرنطینه منتقل شد؛ برای جلوگیری از زمان‌بندی اشتباه، برنامه‌ریزی صف تا بررسی دستی متوقف شد: '.$name,0,$error);
        }
    }
    usort($items,static function(array $a,array $b):int {
        $aTime=(new DateTimeImmutable((string)$a['schedule_at']))->getTimestamp();
        $bTime=(new DateTimeImmutable((string)$b['schedule_at']))->getTimestamp();
        $timeOrder=$aTime<=>$bTime;
        return $timeOrder!==0?$timeOrder:strcmp((string)($a['_file']??''),(string)($b['_file']??''));
    });
    return$items;
}
function content_studio_assert_queue_article_consistency(array $queue,array $article,string $articleFile,string $queueType):void {
    if(($queue['article_file']??null)!==$articleFile||($queue['queue_type']??null)!==$queueType)throw new RuntimeException('هویت مقاله یا نوع صف با رکورد صف مطابقت ندارد.');
    $queueDraft=is_array($queue['cms_draft']??null)?$queue['cms_draft']:[];
    $articleDraft=is_array($article['state']['cms_draft']??null)?$article['state']['cms_draft']:[];
    if(($queueDraft['public_id']??null)!==($articleDraft['public_id']??null)||!is_string($queueDraft['source_hash']??null)||!is_string($articleDraft['source_hash']??null)||!hash_equals($articleDraft['source_hash'],$queueDraft['source_hash'])||($queueDraft['content_type']??null)!=='article'||($articleDraft['content_type']??null)!=='article')throw new RuntimeException('مرجع پیش‌نویس صف با مقاله متعلق به سایت جاری مطابقت ندارد.');
}
function content_studio_queue_control_lock() {
    $path=content_studio_storage_root().'/queue/.queue-worker.lock';
    if(is_link(dirname($path))||!is_dir(dirname($path))||is_link($path))throw new RuntimeException('مسیر قفل صف انتشار معتبر نیست.');
    $before=@lstat($path);
    if($before!==false&&(($before['mode']??0)&0170000)!==0100000)throw new RuntimeException('نوع فایل قفل صف انتشار معتبر نیست.');
    $handle=@fopen($path,'c+b');
    if(!$handle)throw new RuntimeException('دسترسی به قفل صف انتشار ممکن نیست.');
    try{
        $opened=@fstat($handle);$after=@lstat($path);
        if(!is_array($opened)||(($opened['mode']??0)&0170000)!==0100000||!is_array($after)||(($after['mode']??0)&0170000)!==0100000||($opened['dev']??null)!==($after['dev']??null)||($opened['ino']??null)!==($after['ino']??null))throw new RuntimeException('هویت فایل قفل صف انتشار قابل تأیید نیست.');
        if(PHP_OS_FAMILY!=='Windows'){
            if(!@chmod($path,0600))throw new RuntimeException('تنظیم مجوز خصوصی قفل صف انتشار ناموفق بود.');
            clearstatcache(true,$path);$mode=@fstat($handle);$verifiedPath=@lstat($path);
            if(!is_array($mode)||!is_array($verifiedPath)||($mode['dev']??null)!==($opened['dev']??null)||($mode['ino']??null)!==($opened['ino']??null)||($verifiedPath['dev']??null)!==($opened['dev']??null)||($verifiedPath['ino']??null)!==($opened['ino']??null)||(($mode['mode']??0)&0777)!==0600)throw new RuntimeException('مجوز خصوصی قفل صف انتشار قابل تأیید نیست.');
        }
        if(!flock($handle,LOCK_EX|LOCK_NB))throw new RuntimeException('Worker در حال پردازش صف است؛ چند لحظه بعد دوباره تلاش کنید.');
        return $handle;
    }catch(Throwable $e){fclose($handle);throw $e;}
}
function content_studio_queue_control_unlock($handle):void {
    if(is_resource($handle)){flock($handle,LOCK_UN);fclose($handle);}
}
function content_studio_queue_website_retry(PDO $pdo,string $queueFile):array {
    $lock=content_studio_queue_control_lock();
    try{
        if(preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}-website\\.json\\z/D',$queueFile)!==1)throw new InvalidArgumentException('شناسه صف وب‌سایت معتبر نیست.');
        $path=content_studio_storage_root().'/queue/'.$queueFile;
        if(is_link($path)||!is_file($path))throw new InvalidArgumentException('مورد صف پیدا نشد.');
        $item=content_studio_json_read($path);
        if(($item['queue_type']??'')!=='website'||!in_array(($item['status']??''),['failed','needs_review'],true))throw new InvalidArgumentException('فقط انتشار ناموفق یا نیازمند بررسی قابل بازیابی است.');
        $retryCount=$item['retry_count']??0;
        if(!is_int($retryCount)||$retryCount<0)throw new RuntimeException('شمارنده تلاش بازیابی صف وب‌سایت معتبر نیست.');
        if($retryCount>=3)throw new RuntimeException('حداکثر سه تلاش بازیابی برای این انتشار انجام شده است.');
        $articleFile=(string)($item['article_file']??'');
        $expectedArticleFile=substr($queueFile,0,-strlen('-website.json')).'.json';
        if($articleFile!==$expectedArticleFile||preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}\\.json\\z/D',$articleFile)!==1||content_studio_article_is_deleted($articleFile))throw new RuntimeException('مقاله مبدأ معتبر نیست یا حذف شده است.');
        $articlePath=content_studio_article_path($articleFile);
        if(is_link($articlePath)||!is_file($articlePath))throw new RuntimeException('فایل مقاله مبدأ پیدا نشد.');
        $article=content_studio_json_read($articlePath);
        content_studio_assert_queue_article_consistency($item,$article,$articleFile,'website');
        if(!empty($article['feedback']['archived']))throw new RuntimeException('مقاله بایگانی شده و قابل بازیابی خودکار نیست.');
        $draft=is_array($item['cms_draft']??null)?$item['cms_draft']:[];
        $publicId=(string)($draft['public_id']??'');
        $sourceHash=(string)($draft['source_hash']??'');
        $contentType=$draft['content_type']??null;
        if($publicId===''||!is_string($contentType)||$contentType!=='article'||preg_match('/\\A[a-f0-9]{64}\\z/D',$sourceHash)!==1)throw new RuntimeException('مرجع پیش‌نویس صف معتبر نیست.');
        $articleDraft=is_array($article['state']['cms_draft']??null)?$article['state']['cms_draft']:[];
        if(($articleDraft['public_id']??'')!==$publicId||!is_string($articleDraft['content_type']??null)||$articleDraft['content_type']!=='article'||!hash_equals($sourceHash,(string)($articleDraft['source_hash']??'')))throw new RuntimeException('مرجع پیش‌نویس مقاله و صف با یکدیگر مطابقت ندارند.');
        if(!function_exists('cms_content_repository_find'))throw new RuntimeException('مخزن محتوا برای بررسی وضعیت انتشار در دسترس نیست.');
        $content=cms_content_repository_find($pdo,$publicId);
        if(!is_array($content)||($content['content_type']??'')!=='article'||!hash_equals($sourceHash,(string)($content['source_hash']??''))||!content_studio_draft_source_matches(is_array($content['source_document']['content']??null)?$content['source_document']['content']:[],$article,$articleFile))throw new RuntimeException('نسخه یا هویت مبدأ محتوای CMS با مقاله و صف انتشار یکسان نیست؛ بازیابی خودکار متوقف شد.');
        if(($content['status']??'')==='published'){
            $result=['status'=>'published','queue_type'=>'website','public_id'=>$publicId,'published_at'=>(string)($content['published_at']??gmdate(DATE_ATOM)),'source_hash'=>$sourceHash,'reconciled_at'=>gmdate(DATE_ATOM)];
            $item['status']='published';$item['results']=$result;$item['completed_at']=$result['reconciled_at'];$item['reconciled_after_uncertain_result']=true;
            $article['state']['website_publish']=$result;
            if(is_array($article['state']['cms_draft']??null)){$article['state']['cms_draft']['status']='published';$article['state']['cms_draft']['published_at']=$result['published_at'];}
            content_studio_json_write($articlePath,$article);
            content_studio_json_write($path,$item);
            return ['file'=>$queueFile,'status'=>'published','reconciled'=>true,'retry_count'=>$retryCount];
        }
        if(($content['status']??'')!=='draft')throw new RuntimeException('وضعیت فعلی محتوا اجازه انتشار مجدد امن نمی‌دهد.');
        $history=is_array($item['retry_history']??null)?$item['retry_history']:[];
        $history[]=['at'=>gmdate(DATE_ATOM),'status'=>(string)$item['status'],'last_error'=>(string)($item['last_error']??'')];
        $item['retry_history']=array_slice($history,-5);
        $zone=new DateTimeZone('Asia/Tehran');
        $item['retry_count']=$retryCount+1;$item['status']='queued';
        $item['schedule_at']=(new DateTimeImmutable('now',$zone))->modify('+2 minutes')->format(DATE_ATOM);
        unset($item['started_at'],$item['completed_at'],$item['last_error'],$item['review_required_at']);
        $item['manual_retry_at']=gmdate(DATE_ATOM);
        content_studio_json_write($path,$item);
        return ['file'=>$queueFile,'status'=>'queued','reconciled'=>false,'retry_count'=>$item['retry_count'],'schedule_at'=>$item['schedule_at']];
    }finally{content_studio_queue_control_unlock($lock);}
}

function content_studio_queue_cancel(string $queueFile):array {
    $lock=content_studio_queue_control_lock();
    try{
        if(preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}-website\\.json\\z/D',$queueFile)!==1)throw new InvalidArgumentException('شناسه صف وب‌سایت معتبر نیست.');
        $path=content_studio_storage_root().'/queue/'.$queueFile;
        if(is_link($path)||!is_file($path))throw new InvalidArgumentException('مورد صف پیدا نشد.');
        $item=content_studio_json_read($path);
        if(($item['status']??'')!=='queued')throw new InvalidArgumentException('فقط موردی که هنوز پردازش نشده است قابل لغو است.');
        $type=(string)($item['queue_type']??'');
        $suffix='-website.json';
        if($type!=='website'||!str_ends_with($queueFile,$suffix))throw new InvalidArgumentException('نوع صف با شناسه فایل آن مطابقت ندارد.');
        $articleFile=(string)($item['article_file']??'');
        $expectedArticleFile=substr($queueFile,0,-strlen($suffix)).'.json';
        if($articleFile!==$expectedArticleFile)throw new RuntimeException('شناسه مقاله با نام فایل صف مطابقت ندارد؛ لغو متوقف شد.');
        $articlePath=content_studio_article_path($articleFile);
        if(is_link($articlePath)||(file_exists($articlePath)&&!is_file($articlePath)))throw new RuntimeException('مسیر مقاله مرتبط با صف معتبر نیست.');
        $articleExists=is_file($articlePath);
        $article=null;
        if($articleExists){
            $article=content_studio_json_read($articlePath);
            if(!is_array($article['state']??null))throw new RuntimeException('وضعیت مقاله مرتبط با صف معتبر نیست.');
            content_studio_assert_queue_article_consistency($item,$article,$articleFile,'website');
        }
        $originalItem=$item;
        $originalArticle=$article;
        $item['status']='cancelled';
        $item['cancelled_at']=gmdate(DATE_ATOM);
        $item['updated_at']=$item['cancelled_at'];
        try{
            content_studio_json_write($path,$item);
        }catch(Throwable $e){
            try{content_studio_json_write($path,$originalItem);}
            catch(Throwable $rollbackError){throw new RuntimeException('ثبت لغو صف ناموفق بود و بازگردانی وضعیت اولیه صف تأیید نشد؛ پردازش این مورد نیازمند بررسی دستی است.',0,$rollbackError);}
            throw $e;
        }
        if($articleExists){
            $article['state'][$type.'_schedule_at']='';
            try{
                content_studio_json_write($articlePath,$article);
            }catch(Throwable $e){
                $rollbackErrors=[];
                try{content_studio_json_write($articlePath,$originalArticle);}catch(Throwable $rollbackError){$rollbackErrors[]=$rollbackError;}
                try{content_studio_json_write($path,$originalItem);}catch(Throwable $rollbackError){$rollbackErrors[]=$rollbackError;}
                if($rollbackErrors!==[])throw new RuntimeException('لغو صف با خطا روبه‌رو شد و بازگردانی کامل مقاله و صف تأیید نشد؛ انتشار متوقف می‌ماند و بررسی دستی لازم است.',0,$rollbackErrors[0]);
                throw $e;
            }
        }
        return ['file'=>$queueFile,'title'=>(string)($item['title']??''),'cancelled'=>true];
    }finally{content_studio_queue_control_unlock($lock);}
}

function content_studio_internal_link_target(string $url):array {
    if($url===''||preg_match('/[\\x00-\\x20\\\\]/',$url))throw new InvalidArgumentException('پیوند داخلی معتبر نیست.');
    $parts=parse_url($url);if(!is_array($parts))throw new InvalidArgumentException('ساختار پیوند داخلی معتبر نیست.');
    if(isset($parts['query'])||isset($parts['fragment']))throw new InvalidArgumentException('پیوند داخلی نباید پارامتر پرس‌وجو یا بخش لنگر داشته باشد.');
    $scheme=strtolower((string)($parts['scheme']??''));$host=strtolower((string)($parts['host']??''));$path=(string)($parts['path']??'');
    if($host!==''){
        $site=parse_url((string)(content_studio_config()['site_url']??''));$siteHost=strtolower((string)($site['host']??''));
        if(!filter_var($url,FILTER_VALIDATE_URL)||$scheme!=='https'||(int)($parts['port']??443)!==443||$siteHost===''||$host!==$siteHost||isset($parts['user'])||isset($parts['pass']))throw new InvalidArgumentException('پیوند داخلی مطلق باید از دامنه HTTPS ثبت‌شده همین سایت باشد.');
    }elseif($scheme!==''||isset($parts['user'])||isset($parts['pass'])||!str_starts_with($path,'/')||str_starts_with($path,'//'))throw new InvalidArgumentException('پیوند داخلی باید مسیر نسبی ریشه‌ای امن یا URL دامنه همین سایت باشد.');
    $base=rtrim((string)(defined('CMS_BASE_PATH')?CMS_BASE_PATH:''),'/');
    if($base!==''){if(!str_starts_with($path,$base.'/'))throw new InvalidArgumentException('مسیر پیوند داخلی خارج از مسیر نصب سایت است.');$path=substr($path,strlen($base));}
    $segments=explode('/',trim($path,'/'));if(count($segments)!==2||!in_array($segments[0],['article','page'],true))throw new InvalidArgumentException('پیوند داخلی باید به مسیر یک مقاله یا برگه عمومی اشاره کند.');
    $slug=rawurldecode($segments[1]);if(!cms_content_slug_is_valid($slug))throw new InvalidArgumentException('شناسه محتوای پیوند داخلی معتبر نیست.');
    return ['content_type'=>$segments[0],'slug'=>$slug,'path'=>$path];
}
function content_studio_article_source_hash(array $article):string {
    $state=is_array($article['state']??null)?$article['state']:[];
    $image=is_array($state['website_image']??null)?$state['website_image']:[];
    $source=[
        'title'=>(string)($article['title']??''),
        'slug'=>(string)($article['slug']??''),
        'excerpt'=>(string)($article['excerpt']??''),
        'seo_title'=>(string)($article['seo_title']??''),
        'meta_description'=>(string)($article['meta_description']??''),
        'focus_keyword'=>(string)($article['focus_keyword']??''),
        'related_keywords'=>is_array($article['related_keywords']??null)?$article['related_keywords']:[],
        'translation_targets'=>is_array($article['translation_targets']??null)?$article['translation_targets']:[],
        'category_ids'=>is_array($article['category_ids']??null)?$article['category_ids']:[],
        'sections'=>is_array($article['sections']??null)?$article['sections']:[],
        'internal_links'=>is_array($article['internal_links']??null)?$article['internal_links']:[],
        'external_links'=>is_array($article['external_links']??null)?$article['external_links']:[],
        'social'=>is_array($article['social']??null)?$article['social']:[],
        'website_image'=>['public_id'=>(string)($image['public_id']??''),'alt_text'=>(string)($image['alt_text']??'')],
    ];
    return hash('sha256',json_encode($source,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
}
function content_studio_draft_source_matches(array $content,array $article,string $file):bool {
    $marker=$content['content_studio_source']??null;
    $storedHash=is_array($marker)?($marker['article_hash']??null):null;
    return is_array($marker)
        &&($marker['module']??'')==='content_studio'
        &&($marker['article_file']??'')===$file
        &&($marker['order_id']??'')===(string)($article['order_id']??'')
        &&is_string($storedHash)
        &&preg_match('/\\A[a-f0-9]{64}\\z/D',$storedHash)===1
        &&hash_equals(content_studio_article_source_hash($article),$storedHash);
}
function content_studio_create_cms_draft_unlocked(PDO $pdo,int $actorId,array $article,string $file):array {
    if(content_studio_article_is_deleted($file))throw new InvalidArgumentException('مقاله حذف‌شده قابل تبدیل به پیش‌نویس نیست.');
    $article=content_studio_json_read(content_studio_article_path($file));
    if(!empty($article['feedback']['archived']))throw new InvalidArgumentException('مقاله بایگانی‌شده قابل تبدیل به پیش‌نویس نیست؛ ابتدا آن را بازگردانید.');
    $state=$article['state']??[];if(!is_array($state['website_image']??null))throw new InvalidArgumentException('ابتدا تصویر مخصوص وب‌سایت را بارگذاری کنید.');
    if(is_array($state['cms_draft']??null)){
        $storedDraft=$state['cms_draft'];$storedPublicId=$storedDraft['public_id']??null;$storedHash=$storedDraft['source_hash']??null;
        if(!is_string($storedPublicId)||$storedPublicId===''||!is_string($storedHash)||preg_match('/\\A[a-f0-9]{64}\\z/D',$storedHash)!==1||($storedDraft['content_type']??null)!=='article')throw new RuntimeException('مرجع پیش‌نویس ثبت‌شده در مقاله معتبر نیست.');
        $storedRecord=cms_content_repository_find($pdo,$storedPublicId);
        if(!is_array($storedRecord)||($storedRecord['content_type']??'')!=='article'||!is_string($storedRecord['source_hash']??null)||!hash_equals($storedHash,$storedRecord['source_hash'])||!content_studio_draft_source_matches($storedRecord['source_document']['content']??[],$article,$file))throw new RuntimeException('پیش‌نویس ثبت‌شده با محتوای فعلی مقاله مطابقت ندارد؛ از ساخت یا استفاده مجدد خودکار جلوگیری شد.');
        return ['id'=>(int)$storedRecord['id'],'public_id'=>(string)$storedRecord['public_id'],'content_type'=>'article','slug'=>(string)$storedRecord['slug'],'title'=>(string)$storedRecord['title'],'status'=>(string)$storedRecord['status'],'source_hash'=>(string)$storedRecord['source_hash'],'revision'=>(int)($storedRecord['source_document']['revision']??1)];
    }
    // Recover a draft committed by the database if persisting its reference to the
    // private article JSON failed after the SQL transaction completed.
    $existingStatement=$pdo->prepare("SELECT public_id FROM content_items WHERE content_type = 'article' AND slug = :slug LIMIT 1");
    $existingStatement->execute(['slug'=>(string)($article['slug']??'')]);
    $existingId=$existingStatement->fetchColumn();
    if(is_string($existingId)&&$existingId!==''){
        $existingDraft=cms_content_repository_find($pdo,$existingId);
        if(is_array($existingDraft)&&content_studio_draft_source_matches($existingDraft['source_document']['content']??[],$article,$file)){
            $article['state']['cms_draft']=['public_id'=>$existingDraft['public_id'],'source_hash'=>$existingDraft['source_hash'],'actor_id'=>(int)$existingDraft['author_id'],'content_type'=>'article','created_at'=>(string)($existingDraft['created_at']??gmdate(DATE_ATOM)),'status'=>(string)$existingDraft['status']];
            content_studio_json_write(content_studio_article_path($file),$article);
            return ['id'=>(int)$existingDraft['id'],'public_id'=>(string)$existingDraft['public_id'],'content_type'=>'article','slug'=>(string)$existingDraft['slug'],'title'=>(string)$existingDraft['title'],'status'=>(string)$existingDraft['status'],'source_hash'=>(string)$existingDraft['source_hash'],'revision'=>(int)($existingDraft['source_document']['revision']??1)];
        }
        throw new RuntimeException('برای این نامک یک محتوا از قبل وجود دارد؛ مالکیت پیش‌نویس با مقاله استودیو قابل تأیید نیست.');
    }
    $img=$state['website_image'];$imgId=(string)($img['public_id']??'');if(!function_exists('cms_media_public_id_is_valid')||!cms_media_public_id_is_valid($imgId))throw new InvalidArgumentException('تصویر وب‌سایت معتبر نیست.');
    $html='';foreach(($article['sections']??[])as$s){$h=trim((string)($s['heading']??''));$b=trim((string)($s['body']??''));$level=(int)($s['level']??2);if(!in_array($level,[2,3],true))$level=2;if($h!=='')$html.='<h'.$level.'>'.htmlspecialchars($h,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</h'.$level.'>';if($b!==''){foreach(preg_split('/\n\s*\n/u',$b)?:[$b]as$paragraph){$paragraph=trim($paragraph);if($paragraph!=='')$html.='<p>'.nl2br(htmlspecialchars($paragraph,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')).'</p>';}}}
    $links=[];
    foreach(['internal_links'=>'پیوندهای داخلی','external_links'=>'منابع و پیوندهای خارجی']as$key=>$heading){
        $list=$article[$key]??[];if(!is_array($list)||!array_is_list($list))continue;
        $items='';foreach($list as$link){if(!is_array($link))continue;$url=trim((string)($link['url']??''));$anchor=trim((string)($link['anchor']??''));if($url===''||$anchor==='')continue;
            $parts=parse_url($url);$scheme=strtolower((string)($parts['scheme']??''));$host=strtolower((string)($parts['host']??''));
            if(strlen($anchor)>300||preg_match('/[\\x00-\\x20\\\\]/',$url))throw new InvalidArgumentException('یکی از پیوندهای مقاله معتبر نیست.');
            if($key==='internal_links'){
                $target=content_studio_internal_link_target($url);
                $existing=cms_content_repository_find_published_by_slug($pdo,$target['content_type'],$target['slug']);
                if(!is_array($existing))throw new InvalidArgumentException('پیوند داخلی به مقاله یا برگه منتشرشده موجود اشاره نمی‌کند.');
            }elseif(!filter_var($url,FILTER_VALIDATE_URL)||!in_array($scheme,['https','http'],true)||$host===''||isset($parts['user'])||isset($parts['pass']))throw new InvalidArgumentException('پیوند خارجی باید نشانی معتبر HTTP/HTTPS داشته باشد.');
            $items.='<li><a href="'.htmlspecialchars($url,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">'.htmlspecialchars($anchor,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</a></li>';
        }
        if($items!=='')$links.='<h2>'.htmlspecialchars($heading,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</h2><ul>'.$items.'</ul>';
    }
    $html.=$links;
    if($html==='')throw new InvalidArgumentException('متن کامل مقاله خالی است.');
    if(strlen($html)>1048576)throw new InvalidArgumentException('حجم HTML مقاله از حد مجاز بیشتر است.');
    $imageUrl=rtrim(CMS_BASE_PATH,'/').'/media.php?id='.rawurlencode($imgId);$imageAlt=(string)($img['alt_text']??$article['title']);
    $sections=[['type'=>'image_text','image_url'=>$imageUrl,'image_alt'=>$imageAlt,'image_position'=>'right','palette'=>'light'],['type'=>'html','html'=>$html]];
    $title=(string)$article['title'];$meta=['content_type'=>'article','title'=>$title,'slug'=>(string)$article['slug'],'excerpt'=>is_string($article['excerpt']??null)?$article['excerpt']:'','seo_keyword'=>is_string($article['focus_keyword']??null)?$article['focus_keyword']:'','seo_title'=>is_string($article['seo_title']??null)?$article['seo_title']:'','seo_description'=>is_string($article['meta_description']??null)?$article['meta_description']:'','category_ids'=>is_array($article['category_ids']??null)?$article['category_ids']:[]];
    $content=['title'=>$title,'sections'=>$sections,'translation_targets'=>is_array($article['translation_targets']??null)?$article['translation_targets']:[],'related_keywords'=>is_array($article['related_keywords']??null)?$article['related_keywords']:[],'featured_image'=>['id'=>$imgId,'url'=>$imageUrl,'alt_text'=>$imageAlt],'category_ids'=>is_array($article['category_ids']??null)?$article['category_ids']:[],'internal_links'=>is_array($article['internal_links']??null)?$article['internal_links']:[],'external_links'=>is_array($article['external_links']??null)?$article['external_links']:[],'social'=>is_array($article['social']??null)?$article['social']:[],'content_studio_source'=>['module'=>'content_studio','article_file'=>$file,'order_id'=>(string)($article['order_id']??''),'article_hash'=>content_studio_article_source_hash($article)]];
    $created=cms_content_repository_create_draft($pdo,$actorId,$meta,$content);
    $article['state']['cms_draft']=['public_id'=>$created['public_id'],'source_hash'=>$created['source_hash'],'actor_id'=>$actorId,'content_type'=>'article','created_at'=>gmdate(DATE_ATOM),'status'=>'draft'];content_studio_json_write(content_studio_article_path($file),$article);return$created;
}

function content_studio_create_cms_draft(PDO $pdo,int $actorId,array $article,string $file):array {
    $lock=content_studio_queue_control_lock();
    try{return content_studio_create_cms_draft_unlocked($pdo,$actorId,$article,$file);}
    finally{content_studio_queue_control_unlock($lock);}
}