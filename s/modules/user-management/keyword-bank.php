<?php
declare(strict_types=1);
if (!$pdo instanceof PDO || ($currentUser['role'] ?? '') !== 'admin') { http_response_code(403); echo '<section class="panel"><p class="notice">دسترسی مجاز نیست.</p></section>'; return; }
require_once APP_ROOT.'/app/auth.php';
require_once APP_ROOT.'/app/tenant_settings.php';
auth_ensure_schema($pdo);
$userId=filter_var($_GET['user_id']??null,FILTER_VALIDATE_INT);
if(!$userId||$userId<1){echo '<section class="panel"><p class="notice">شناسه کاربر معتبر نیست.</p><a class="button button-secondary" href="index.php?module=user-management">بازگشت</a></section>';return;}
$userStmt=$pdo->prepare("SELECT u.id,u.name,u.email,COALESCE(NULLIF(bp.company_name,''),u.name) AS company_name FROM users u LEFT JOIN business_profiles bp ON bp.user_id=u.id WHERE u.id=:id AND u.role='user' LIMIT 1");
$userStmt->execute(['id'=>$userId]);$customer=$userStmt->fetch(PDO::FETCH_ASSOC);
if(!$customer){echo '<section class="panel"><p class="notice">کاربر پیدا نشد.</p><a class="button button-secondary" href="index.php?module=user-management">بازگشت</a></section>';return;}
$pdo->exec("CREATE TABLE IF NOT EXISTS content_operations (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,status VARCHAR(24) NOT NULL DEFAULT 'active',topic_count SMALLINT UNSIGNED NOT NULL DEFAULT 3,keyword_tags_activated TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_content_operations_user(user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$operationColumns=$pdo->query('SHOW COLUMNS FROM content_operations')->fetchAll(PDO::FETCH_COLUMN);
if(!in_array('keyword_tags_activated',$operationColumns,true))$pdo->exec('ALTER TABLE content_operations ADD COLUMN keyword_tags_activated TINYINT(1) NOT NULL DEFAULT 0 AFTER topic_count');
$operationCheck=$pdo->prepare("SELECT status,COALESCE(keyword_tags_activated,0) AS keyword_tags_activated FROM content_operations WHERE user_id=:uid LIMIT 1");
$operationCheck->execute(['uid'=>$userId]);
$operationState=$operationCheck->fetch(PDO::FETCH_ASSOC)?:[];
$operationStatus=(string)($operationState['status']??'inactive');
$tagsAlreadyActivated=(int)($operationState['keyword_tags_activated']??0)===1;
$canActivateTags=$operationStatus==='active';
$pdo->exec("CREATE TABLE IF NOT EXISTS user_keyword_bank (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,keyword VARCHAR(500) NOT NULL,keyword_normalized VARCHAR(500) NOT NULL,source VARCHAR(20) NOT NULL DEFAULT 'user',review_started_at DATETIME NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_user_keyword_normalized(user_id,keyword_normalized),KEY idx_user_keyword_bank_user(user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$bankColumns = $pdo->query("SHOW COLUMNS FROM user_keyword_bank")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('source', $bankColumns, true)) $pdo->exec("ALTER TABLE user_keyword_bank ADD COLUMN source VARCHAR(20) NOT NULL DEFAULT 'user' AFTER keyword_normalized");
if (!in_array('review_started_at', $bankColumns, true)) $pdo->exec("ALTER TABLE user_keyword_bank ADD COLUMN review_started_at DATETIME NULL AFTER source");
$normalize=static function(string $value):string{$value=html_entity_decode(trim($value),ENT_QUOTES|ENT_HTML5,'UTF-8');$value=mb_strtolower($value,'UTF-8');$value=str_replace(['ي','ك','ۀ','ة',"‌","‍",'ـ'],['ی','ک','ه','ه','','',''],$value);$value=preg_replace('/\s+/u',' ',$value)??$value;return trim($value);};
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
 header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
 if(!csrf_is_valid(isset($_POST['csrf_token'])?(string)$_POST['csrf_token']:null)){http_response_code(403);echo json_encode(['success'=>false,'message'=>'نشست منقضی شده است؛ صفحه را تازه‌سازی کنید.'],JSON_UNESCAPED_UNICODE);return;}
 $action=(string)($_POST['action']??'');
 if($action==='add'){$parts=preg_split('/[,،;؛\r\n]+/u',(string)($_POST['keywords']??''),-1,PREG_SPLIT_NO_EMPTY)?:[];$insert=$pdo->prepare('INSERT IGNORE INTO user_keyword_bank(user_id,keyword,keyword_normalized) VALUES(:uid,:keyword,:normalized)');$added=[];$duplicates=0;foreach($parts as $word){$word=trim($word);$norm=$normalize($word);if($word===''||$norm===''||mb_strlen($word,'UTF-8')>500)continue;$insert->execute(['uid'=>$userId,'keyword'=>$word,'normalized'=>$norm]);if($insert->rowCount()===1)$added[]=['id'=>(int)$pdo->lastInsertId(),'keyword'=>$word];else $duplicates++;}echo json_encode(['success'=>true,'added'=>$added,'duplicates'=>$duplicates,'message'=>count($added).' کلمه جدید اضافه شد؛ '.$duplicates.' مورد تکراری نادیده گرفته شد.'],JSON_UNESCAPED_UNICODE);return;}
 if($action==='delete'){$tagId=filter_var($_POST['tag_id']??null,FILTER_VALIDATE_INT);if(!$tagId||$tagId<1){http_response_code(422);echo json_encode(['success'=>false,'message'=>'شناسه کلمه معتبر نیست.'],JSON_UNESCAPED_UNICODE);return;}$del=$pdo->prepare('DELETE FROM user_keyword_bank WHERE id=:id AND user_id=:uid');$del->execute(['id'=>$tagId,'uid'=>$userId]);echo json_encode(['success'=>true],JSON_UNESCAPED_UNICODE);return;}
 http_response_code(400);echo json_encode(['success'=>false,'message'=>'درخواست نامعتبر است.'],JSON_UNESCAPED_UNICODE);return;
}
$startReview=$pdo->prepare("UPDATE user_keyword_bank SET review_started_at=NOW() WHERE user_id=:uid AND source='ai' AND review_started_at IS NULL");
$startReview->execute(['uid'=>$userId]);
$list=$pdo->prepare("SELECT id,keyword,source,CASE WHEN source='ai' AND review_started_at IS NOT NULL AND review_started_at >= DATE_SUB(NOW(), INTERVAL 2 HOUR) THEN 1 ELSE 0 END AS is_new_ai,CASE WHEN source='ai' AND review_started_at IS NOT NULL THEN GREATEST(0,TIMESTAMPDIFF(SECOND,NOW(),DATE_ADD(review_started_at,INTERVAL 2 HOUR))) ELSE 0 END AS review_seconds FROM user_keyword_bank WHERE user_id=:uid ORDER BY id");
$list->execute(['uid'=>$userId]);$keywords=$list->fetchAll(PDO::FETCH_ASSOC);
?>
<section class="panel keyword-bank-page" data-user-id="<?= (int)$userId ?>">
 <div class="keyword-bank-header"><div><h2>بانک کلمات کلیدی</h2><p><?= e($customer['company_name']) ?> · <?= e($customer['email']) ?></p></div><a class="button button-secondary" href="index.php?module=user-management">بازگشت به کاربران</a></div>
 <div class="keyword-bank-add"><label for="keyword-bank-input">بانک کلمات کلیدی</label><div class="keyword-bank-input-area" id="keyword-bank-input-area"><div class="keyword-bank-tags" id="keyword-bank-tags"><?php foreach($keywords as $item): ?><span class="wp-external-site-tag keyword-bank-tag<?= !empty($item['is_new_ai']) ? ' is-ai-new' : '' ?>" data-tag-id="<?= (int)$item['id'] ?>"<?= !empty($item['is_new_ai']) ? ' title="پیشنهاد هوش مصنوعی؛ برای بازبینی" data-review-seconds="'.(int)$item['review_seconds'].'"' : '' ?>><span class="keyword-bank-copy" role="button" tabindex="0" title="برای کپی کلیک کنید"><?= e($item['keyword']) ?></span><button type="button" class="wp-external-site-remove keyword-bank-remove" aria-label="حذف <?= e($item['keyword']) ?>">×</button></span><?php endforeach; ?></div><textarea id="keyword-bank-input" rows="2" placeholder="کلمات را همین‌جا Paste کنید؛ هر کلمه در یک خط یا با ویرگول جدا شود."></textarea></div><div class="keyword-bank-add-footer"><small>کلمات تکراری خودکار نادیده گرفته می‌شوند.</small><div class="keyword-bank-actions"><button type="button" class="button button-secondary" id="keyword-bank-ai">تولید AI</button></div></div></div>
 <div class="keyword-bank-toolbar"><strong>تعداد کلمات</strong><span id="keyword-bank-count"><?= count($keywords) ?> کلمه</span></div>
 <div class="keyword-bank-activation"><p>پس از بررسی و اصلاح تگ‌ها، با فعال‌سازی آن‌ها سه باکس برنامه محتوایی ساخته می‌شود.</p><?php if ($canActivateTags): ?><button type="button" class="button" id="keyword-bank-activate"><?= $tagsAlreadyActivated ? 'تلاش دوباره برای ساخت ۳ باکس' : 'فعال‌سازی تگ‌ها و ساخت ۳ باکس' ?></button><?php else: ?><p class="notice">عملیات این کاربر غیرفعال است؛ امکان فعال‌سازی تگ‌ها وجود ندارد.</p><?php endif; ?></div>
 <div class="keyword-bank-message" id="keyword-bank-message" role="status" hidden></div>
</section>
<script>
(function(){
const page=document.querySelector('.keyword-bank-page'),input=document.getElementById('keyword-bank-input'),aiButton=document.getElementById('keyword-bank-ai'),activateButton=document.getElementById('keyword-bank-activate'),tags=document.getElementById('keyword-bank-tags'),count=document.getElementById('keyword-bank-count'),message=document.getElementById('keyword-bank-message');
if(!page||!input||!aiButton||!tags)return;
tags.querySelectorAll('.keyword-bank-tag.is-ai-new[data-review-seconds]').forEach(tag=>{const seconds=parseInt(tag.dataset.reviewSeconds||'0',10);if(seconds>0)window.setTimeout(()=>{tag.classList.remove('is-ai-new');tag.removeAttribute('title');tag.removeAttribute('data-review-seconds');},seconds*1000);else tag.classList.remove('is-ai-new');});
const canActivateTags=<?= $canActivateTags ? 'true' : 'false' ?>;let tagsAlreadyActivated=<?= $tagsAlreadyActivated ? 'true' : 'false' ?>;
const userId=page.dataset.userId,token=<?= json_encode(csrf_token()) ?>,endpoint='modules/user-management/keyword-bank_api.php?user_id='+encodeURIComponent(userId);
let saveTimer=null,saving=false,pending=false;
function msg(text,ok){if(ok)return;message.hidden=false;message.className='keyword-bank-message is-error';message.textContent=text;}
function updateCount(){count.textContent=tags.children.length+' کلمه';}
function makeTag(item){const tag=document.createElement('span');tag.className='wp-external-site-tag keyword-bank-tag';tag.dataset.tagId=String(item.id);const label=document.createElement('span');label.className='keyword-bank-copy';label.textContent=item.keyword;label.title='برای کپی کلیک کنید';label.setAttribute('role','button');label.tabIndex=0;const remove=document.createElement('button');remove.type='button';remove.className='wp-external-site-remove keyword-bank-remove';remove.textContent='×';remove.setAttribute('aria-label','حذف '+item.keyword);tag.append(label,remove);return tag;}
async function readJsonResponse(response,label){const raw=await response.text();try{return JSON.parse(raw);}catch(error){const detail=raw.trim().slice(0,5000)||'(پاسخ خالی)';throw new Error(label+' پاسخ JSON معتبر نداد. HTTP '+response.status+' '+response.statusText+'\n\nمتن کامل پاسخ سرور:\n'+detail);}}
async function request(data){data.append('csrf_token',token);const response=await fetch(endpoint,{method:'POST',body:data,credentials:'same-origin'});const result=await readJsonResponse(response,'keyword-bank_api.php');if(!response.ok||!result.success)throw new Error(result.message||'عملیات انجام نشد.');return result;}
async function syncActivationState(){
try{
const data=new FormData();data.append('action','status');const state=await request(data);
if(!state.active&&activateButton){activateButton.remove();const note=document.createElement('p');note.className='notice';note.textContent='عملیات این کاربر غیرفعال است؛ امکان فعال‌سازی تگ‌ها وجود ندارد.';document.querySelector('.keyword-bank-activation')?.appendChild(note);}
}catch(error){}
}
window.setInterval(syncActivationState,5000);
async function save(){
if(saving){pending=true;return;}
const snapshot=input.value.trim();if(!snapshot)return;
if(saveTimer){clearTimeout(saveTimer);saveTimer=null;}
saving=true;input.disabled=true;msg('در حال ذخیره کلمات...',true);
try{
const data=new FormData();data.append('action','add');data.append('keywords',snapshot);
const result=await request(data);
result.added.forEach(item=>tags.appendChild(makeTag(item)));
input.value='';updateCount();msg(result.message||'کلمات با موفقیت ذخیره شدند.',true);
}catch(error){msg(error.message+' متن در کادر باقی مانده است؛ دوباره تلاش کنید.',false);}
finally{saving=false;input.disabled=false;if(pending){pending=false;if(input.value.trim())scheduleSave(300);}}
}
input.addEventListener('paste',()=>{if(saveTimer)clearTimeout(saveTimer);saveTimer=window.setTimeout(save,350);});
input.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();save();}});
window.addEventListener('beforeunload',event=>{if(input.value.trim()||saving||saveTimer){event.preventDefault();event.returnValue='';}});
if(activateButton)activateButton.addEventListener('click',async()=>{if(!canActivateTags)return;if(input.value.trim()){await save();if(input.value.trim())return;}if(!tags.children.length){msg('برای فعال‌سازی ابتدا حداقل یک تگ ثبت کنید.',false);return;}activateButton.disabled=true;activateButton.textContent='در حال فعال‌سازی…';try{if(!tagsAlreadyActivated){const fd=new FormData();fd.append('action','activate_tags');await request(fd);tagsAlreadyActivated=true;}const generate=new FormData();generate.append('csrf_token',token);generate.append('action','generate_topics');generate.append('user_id',userId);const response=await fetch('modules/user-management/operations_api.php',{method:'POST',body:generate,credentials:'same-origin',cache:'no-store'});const result=await readJsonResponse(response,'operations_api.php / generate_topics');if(!response.ok||!result.success)throw new Error(result.message||'ساخت باکس‌های برنامه محتوایی ناموفق بود.');msg('تگ‌ها فعال شدند و سه باکس برنامه محتوایی ساخته شد.',true);window.setTimeout(()=>location.href='index.php?module=content-operations&user_id='+encodeURIComponent(userId),900);}catch(error){msg(error.message,false);activateButton.disabled=false;activateButton.textContent=tagsAlreadyActivated?'تلاش دوباره برای ساخت ۳ باکس':'فعال‌سازی تگ‌ها و ساخت ۳ باکس';}});
aiButton.addEventListener('click',async()=>{if(input.value.trim()){await save();if(input.value.trim())return;}msg('در حال بررسی اطلاعات و تصاویر و تولید تگ‌ها...',true);aiButton.disabled=true;const oldLabel=aiButton.textContent;aiButton.textContent='در حال بررسی اطلاعات...';try{const data=new FormData();data.append('csrf_token',token);data.append('user_id',userId);const response=await fetch('modules/user-management/keyword-bank_generate.php',{method:'POST',body:data,credentials:'same-origin'});const result=await readJsonResponse(response,'keyword-bank_generate.php');if(!response.ok||!result.success)throw new Error(result.message||'تولید کلمات ناموفق بود.');msg(result.message,true);window.setTimeout(()=>window.location.reload(),700);}catch(error){msg(error.message,false);aiButton.disabled=false;aiButton.textContent=oldLabel;}});
tags.addEventListener('click',async event=>{const label=event.target.closest('.keyword-bank-copy');if(label){try{await navigator.clipboard.writeText(label.textContent||'');msg('کلمه کپی شد.',true);}catch(_){msg('کپی خودکار در این مرورگر در دسترس نیست.',false);}return;}const remove=event.target.closest('.keyword-bank-remove');if(!remove)return;const tag=remove.closest('[data-tag-id]');if(!tag)return;remove.disabled=true;try{const data=new FormData();data.append('action','delete');data.append('tag_id',tag.dataset.tagId);await request(data);tag.remove();updateCount();msg('کلمه حذف شد.',true);}catch(error){remove.disabled=false;msg(error.message,false);}});
tags.addEventListener('keydown',event=>{if(event.target.classList.contains('keyword-bank-copy')&&(event.key==='Enter'||event.key===' ')){event.preventDefault();event.target.click();}});
})();
</script>
