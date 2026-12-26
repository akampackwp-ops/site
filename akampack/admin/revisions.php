<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/content_revisions.php';
require_once dirname(__DIR__) . '/app/menu_repository.php';
require_once dirname(__DIR__) . '/app/settings_repository.php';
require_once dirname(__DIR__) . '/app/media_repository.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET','POST'], true)) {
    header('Allow: GET, POST'); http_response_code(405); exit('روش درخواست مجاز نیست.');
}
$type = $method === 'GET' ? ($_GET['type'] ?? '') : ($_POST['type'] ?? '');
$key = $method === 'GET' ? ($_GET['key'] ?? '') : ($_POST['key'] ?? '');
if (!is_string($type) || !in_array($type, ['page','article','menu','footer'], true)
    || !is_string($key) || $key === '' || strlen($key) > 190) {
    http_response_code(400); header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok'=>false,'message'=>'شناسه تاریخچه معتبر نیست.'], JSON_UNESCAPED_UNICODE); exit;
}
$actor = cms_require_permission(in_array($type, ['menu','footer'], true) ? 'menus.manage' : 'content.manage');
if ($method === 'GET') {
    try {
        $items = cms_content_revisions_list($type, $key);
        header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store, private');
        echo json_encode(['ok'=>true,'items'=>$items], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); exit;
    } catch (Throwable $exception) {
        error_log('CMS revision history read failed: ' . get_class($exception));
        http_response_code(500); header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok'=>false,'message'=>'خواندن تاریخچه ممکن نشد.'], JSON_UNESCAPED_UNICODE); exit;
    }
}
if (!cms_csrf_valid($_POST['csrf'] ?? null) || !is_string($_POST['revision_id'] ?? null)) {
    http_response_code(403); header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok'=>false,'message'=>'درخواست یا نشست امنیتی معتبر نیست.'], JSON_UNESCAPED_UNICODE); exit;
}
$revisionId = $_POST['revision_id'];
$pdo = cms_auth_db();
try {
    $snapshot = cms_content_revisions_get($type, $key, $revisionId);
    if (!is_array($snapshot)) throw new InvalidArgumentException('نسخه انتخاب‌شده پیدا نشد.');
    if ($type === 'page' || $type === 'article') {
        $current = cms_content_repository_find($pdo, $key);
        if (!is_array($current) || ($current['content_type'] ?? null) !== $type) throw new InvalidArgumentException('محتوای مقصد پیدا نشد.');
        $currentSnapshot = [
            'title'=>(string)$current['title'],'slug'=>(string)$current['slug'],'excerpt'=>(string)($current['excerpt']??''),
            'seo_keyword'=>(string)($current['seo_keyword']??''),'seo_title'=>(string)($current['seo_title']??''),
            'seo_description'=>(string)($current['seo_description']??''),'robots'=>$current['robots']??null,
            'category_ids'=>$type === 'article' ? cms_content_category_ids_for_item($pdo,(int)$current['id']) : [],
            'document'=>$current['source_document']['content'],'status'=>(string)$current['status'],
            'published_at'=>(string)($current['published_at']??''),
        ];
        $metadata = [
            'content_type'=>$type,'title'=>$snapshot['title']??'','slug'=>$snapshot['slug']??'',
            'excerpt'=>$snapshot['excerpt']??'','seo_keyword'=>$snapshot['seo_keyword']??'',
            'seo_title'=>$snapshot['seo_title']??'','seo_description'=>$snapshot['seo_description']??'',
            'robots'=>$snapshot['robots']??null,'category_ids'=>$snapshot['category_ids']??[],
        ];
        if (!is_array($snapshot['document']??null)) throw new InvalidArgumentException('ساختار نسخه ذخیره‌شده معتبر نیست.');
        cms_content_repository_update($pdo,(int)$actor['id'],$key,(string)$current['source_hash'],$metadata,$snapshot['document'],
            in_array($snapshot['status']??null,['draft','published'],true)?$snapshot['status']:$current['status'],
            is_string($snapshot['published_at']??null)?$snapshot['published_at']:'');
        cms_content_revisions_push($type,$key,$currentSnapshot);
    } elseif ($type === 'footer') {
        $currentQuery = $pdo->query('SELECT footer_html' . (cms_settings_repository_navigation_appearance_ready($pdo) ? ', footer_menu_slug' : '') . ' FROM site_settings WHERE id = 1');
        $current = $currentQuery->fetch(PDO::FETCH_ASSOC) ?: [];
        $currentSnapshot = ['html'=>(string)($current['footer_html']??''),'footer_menu_slug'=>(string)($current['footer_menu_slug']??'')];
        $html = $snapshot['html'] ?? null; $slug = $snapshot['footer_menu_slug'] ?? '';
        if (!is_string($html) || strlen($html)>524288 || !is_string($slug)) throw new InvalidArgumentException('نسخه فوتر معتبر نیست.');
        $ready = cms_settings_repository_navigation_appearance_ready($pdo);
        if (!$ready && $slug !== '') throw new InvalidArgumentException('ساختار انتخاب منوی فوتر در این نصب فعال نیست.');
        if ($slug !== '' && cms_menu_repository_find_published_by_slug($pdo,$slug)===null) throw new InvalidArgumentException('منوی نسخه انتخاب‌شده دیگر منتشرشده نیست.');
        $pdo->beginTransaction();
        if (!cms_authorization_lock_permission($pdo,(int)$actor['id'],'menus.manage')) throw new RuntimeException('Permission was revoked.');
        cms_media_repository_lock_content_references($pdo,['next_source'=>['footer_html'=>$html]]);
        if ($ready) {
            $save=$pdo->prepare('UPDATE site_settings SET footer_html=:html, footer_menu_slug=:slug WHERE id=1');
            $save->execute(['html'=>$html,'slug'=>$slug!==''?$slug:null]);
        } else {
            $save=$pdo->prepare('UPDATE site_settings SET footer_html=:html WHERE id=1');
            $save->execute(['html'=>$html]);
        }
        $pdo->commit();
        if (function_exists('cms_multilingual_queue_shared_refresh')) {
            try { cms_multilingual_queue_shared_refresh($pdo); }
            catch (Throwable $queueException) { error_log('Multilingual footer revision refresh queue failed.'); }
        }
        cms_content_revisions_push('footer','site',$currentSnapshot);
    } else {
        $menuId = filter_var($key,FILTER_VALIDATE_INT);
        if (!is_int($menuId) || $menuId<1) throw new InvalidArgumentException('شناسه منو معتبر نیست.');
        $current = cms_menu_repository_find($pdo,$menuId);
        if (!is_array($current)) throw new InvalidArgumentException('منوی مقصد پیدا نشد.');
        $currentSnapshot = $current;
        if (!is_string($snapshot['name']??null) || !is_string($snapshot['slug']??null)
            || !is_string($snapshot['custom_html']??null) || !is_array($snapshot['items']??null)) {
            throw new InvalidArgumentException('نسخه منو معتبر نیست.');
        }
        $pdo->beginTransaction();
        if (!cms_authorization_lock_permission($pdo,(int)$actor['id'],'menus.manage')) throw new RuntimeException('Permission was revoked.');
        $lock=$pdo->prepare('SELECT id FROM site_menus WHERE id=:id FOR UPDATE'); $lock->execute(['id'=>$menuId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('منوی مقصد پیدا نشد.');
        $appearanceReady=cms_menu_repository_appearance_ready($pdo);
        $duplicate=$pdo->prepare('SELECT id FROM site_menus WHERE slug=:slug AND id<>:id LIMIT 1');
        $duplicate->execute(['slug'=>$snapshot['slug'],'id'=>$menuId]);
        if ($duplicate->fetchColumn()!==false) throw new InvalidArgumentException('شناسه منوی نسخه قبلی اکنون در منوی دیگری استفاده شده است.');
        if ($appearanceReady) {
            $update=$pdo->prepare('UPDATE site_menus SET name=:name,slug=:slug,status=:status,custom_html=:html,template_key=:template,overlay_enabled=:overlay,sticky_enabled=:sticky WHERE id=:id');
            $update->execute(['name'=>$snapshot['name'],'slug'=>$snapshot['slug'],'status'=>in_array($snapshot['status']??null,['draft','published'],true)?$snapshot['status']:'draft',
                'html'=>$snapshot['custom_html'],'template'=>(string)($snapshot['template_key']??'classic'),
                'overlay'=>(int)($snapshot['overlay_enabled']??0),'sticky'=>(int)($snapshot['sticky_enabled']??0),'id'=>$menuId]);
        } else {
            $update=$pdo->prepare('UPDATE site_menus SET name=:name,slug=:slug,status=:status,custom_html=:html WHERE id=:id');
            $update->execute(['name'=>$snapshot['name'],'slug'=>$snapshot['slug'],'status'=>in_array($snapshot['status']??null,['draft','published'],true)?$snapshot['status']:'draft','html'=>$snapshot['custom_html'],'id'=>$menuId]);
        }
        $pdo->prepare('DELETE FROM site_menu_items WHERE menu_id=:id')->execute(['id'=>$menuId]);
        $pending=$snapshot['items']; $refs=[];
        for($depth=0;$depth<4 && $pending!==[];$depth++){
            $next=[];
            foreach($pending as $item){
                if(!is_array($item) || !isset($item['id'],$item['title'])) throw new InvalidArgumentException('پیوند نسخه منو معتبر نیست.');
                $oldParent=$item['parent_id']??null;
                if($oldParent!==null && !isset($refs[(string)$oldParent])){$next[]=$item;continue;}
                $parent=$oldParent===null?null:$refs[(string)$oldParent];
                $kind=in_array($item['link_type']??null,['static','dynamic'],true)?$item['link_type']:'static';
                $url=cms_menu_url_validate((string)($item['url']??'/'));
                $insert=$pdo->prepare('INSERT INTO site_menu_items (menu_id,parent_id,title,link_type,content_id,url,target,status,sort_order) VALUES (:menu,:parent,:title,:kind,:content,:url,:target,:status,:sort)');
                $insert->execute(['menu'=>$menuId,'parent'=>$parent,'title'=>cms_menu_name_validate($item['title']),'kind'=>$kind,
                    'content'=>$kind==='dynamic'?(int)($item['content_id']??0):null,'url'=>$url,
                    'target'=>in_array($item['target']??null,['_self','_blank'],true)?$item['target']:'_self',
                    'status'=>in_array($item['status']??null,['active','disabled'],true)?$item['status']:'active','sort'=>(int)($item['sort_order']??0)]);
                $refs[(string)$item['id']]=(int)$pdo->lastInsertId();
            }
            $pending=$next;
        }
        if($pending!==[]) throw new InvalidArgumentException('ساختار والدهای پیوندهای نسخه منو معتبر نیست.');
        cms_media_repository_lock_content_references($pdo,['next_source'=>['custom_html'=>$snapshot['custom_html']]]);
        $pdo->commit();
        cms_content_revisions_push('menu',$key,$currentSnapshot);
        cms_menu_repository_notify_multilingual($pdo);
    }
    cms_security_audit_log('content_revision_restored', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, $type . ':' . $key);
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store, private');
    echo json_encode(['ok'=>true,'message'=>'نسخه قبلی با موفقیت بازگردانی شد.'],JSON_UNESCAPED_UNICODE); exit;
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('CMS revision restore failed: '.get_class($exception).': '.$exception->getMessage());
    http_response_code($exception instanceof InvalidArgumentException ? 422 : 500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok'=>false,'message'=>$exception instanceof InvalidArgumentException?$exception->getMessage():'بازگردانی نسخه انجام نشد.'],JSON_UNESCAPED_UNICODE); exit;
}
