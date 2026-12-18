<?php
declare(strict_types=1);
if (!$pdo instanceof PDO || ($currentUser['role'] ?? '') !== 'admin') { http_response_code(403); echo '<section class="panel"><p class="notice">دسترسی مجاز نیست.</p></section>'; return; }
require_once APP_ROOT.'/app/auth.php';require_once APP_ROOT.'/app/tenant_settings.php';auth_ensure_schema($pdo);
$pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (setting_key VARCHAR(100) NOT NULL PRIMARY KEY, setting_value MEDIUMTEXT NOT NULL, updated_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
   $statsSetting=$pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key='use_seo_stats_in_content' LIMIT 1");
$statsSetting->execute();
$useSeoStats=(string)$statsSetting->fetchColumn()==='1';
$requestScheme=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')?'https':'http';
$requestHost=(string)($_SERVER['HTTP_HOST']??'localhost');
$appBasePath=rtrim(str_replace(chr(92),'/',dirname((string)($_SERVER['SCRIPT_NAME']??'/'))),'/');
$appBaseUrl=$requestScheme.'://'.$requestHost.($appBasePath!==''&&$appBasePath!=='.'?$appBasePath:'');
$operationsApiUrl=$appBaseUrl.'/modules/user-management/operations_api.php';
$uid=filter_var($_GET['user_id']??null,FILTER_VALIDATE_INT);
if(!$uid||$uid<1){echo '<section class="panel"><p class="notice">شناسه کاربر معتبر نیست.</p></section>';return;}
$pdo->exec("CREATE TABLE IF NOT EXISTS content_operations (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,status VARCHAR(24) NOT NULL DEFAULT 'active',topic_count SMALLINT UNSIGNED NOT NULL DEFAULT 3,keyword_tags_activated TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_content_operations_user(user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$operationColumns=$pdo->query('SHOW COLUMNS FROM content_operations')->fetchAll(PDO::FETCH_COLUMN);if(!in_array('keyword_tags_activated',$operationColumns,true))$pdo->exec('ALTER TABLE content_operations ADD COLUMN keyword_tags_activated TINYINT(1) NOT NULL DEFAULT 0 AFTER topic_count');
$pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_topics (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,operation_id BIGINT UNSIGNED NOT NULL,user_id BIGINT UNSIGNED NOT NULL,position_no SMALLINT UNSIGNED NOT NULL,title VARCHAR(500) NOT NULL,social_title VARCHAR(500) NOT NULL DEFAULT '',image_prompt TEXT NOT NULL,style_reference_id VARCHAR(100) NOT NULL DEFAULT '',product_reference_ids LONGTEXT NULL,article_image_path VARCHAR(1000) NOT NULL DEFAULT '',social_image_path VARCHAR(1000) NOT NULL DEFAULT '',created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_operation_position(operation_id,position_no),KEY idx_topics_user(user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$socialTitleColumn=$pdo->query("SHOW COLUMNS FROM content_operation_topics LIKE 'social_title'")->fetch(PDO::FETCH_ASSOC);if(!$socialTitleColumn)$pdo->exec("ALTER TABLE content_operation_topics ADD COLUMN social_title VARCHAR(500) NOT NULL DEFAULT '' AFTER title");
foreach(['social_prompt_approved','article_prompt_approved'] as $column){$exists=$pdo->query("SHOW COLUMNS FROM content_operation_topics LIKE ".$pdo->quote($column))->fetch(PDO::FETCH_ASSOC);if(!$exists)$pdo->exec("ALTER TABLE content_operation_topics ADD COLUMN `$column` TINYINT(1) NOT NULL DEFAULT 0");}
foreach(['social_prompt'=>'LONGTEXT NULL','article_prompt'=>'LONGTEXT NULL','social_reference_ids'=>'LONGTEXT NULL','article_reference_ids'=>'LONGTEXT NULL','article_reference_model'=>"VARCHAR(120) NOT NULL DEFAULT ''",'social_reference_model'=>"VARCHAR(120) NOT NULL DEFAULT ''",'queue_status'=>"VARCHAR(24) NOT NULL DEFAULT 'action'",'social_description'=>'TEXT NULL','social_description_status'=>"VARCHAR(20) NOT NULL DEFAULT 'pending'",'social_description_model'=>"VARCHAR(120) NOT NULL DEFAULT ''",'article_title_model'=>"VARCHAR(120) NOT NULL DEFAULT ''",'social_title_model'=>"VARCHAR(120) NOT NULL DEFAULT ''",'article_prompt_model'=>"VARCHAR(120) NOT NULL DEFAULT ''",'social_prompt_model'=>"VARCHAR(120) NOT NULL DEFAULT ''"] as $column=>$definition){$exists=$pdo->query("SHOW COLUMNS FROM content_operation_topics LIKE ".$pdo->quote($column))->fetch(PDO::FETCH_ASSOC);if(!$exists)$pdo->exec("ALTER TABLE content_operation_topics ADD COLUMN `$column` $definition");}
$pdo->exec("UPDATE content_operation_topics SET article_reference_model=article_title_model WHERE article_reference_model='' AND article_title_model<>'' AND article_reference_ids IS NOT NULL AND article_reference_ids<>'[]'");
$pdo->exec("UPDATE content_operation_topics SET social_reference_model=social_title_model WHERE social_reference_model='' AND social_title_model<>'' AND social_reference_ids IS NOT NULL AND social_reference_ids<>'[]'");
$pdo->exec("UPDATE content_operation_topics SET queue_status='final' WHERE queue_status='action' AND article_image_path<>'' AND social_image_path<>''");
$u=$pdo->prepare("SELECT id,name,email FROM users WHERE id=:id AND role='user'");$u->execute(['id'=>$uid]);$customer=$u->fetch(PDO::FETCH_ASSOC);
$o=$pdo->prepare("SELECT id,status,keyword_tags_activated FROM content_operations WHERE user_id=:uid AND status='active'");$o->execute(['uid'=>$uid]);$operation=$o->fetch(PDO::FETCH_ASSOC);
if(!$customer||!$operation){echo '<section class="panel"><p class="notice">کاربر پیدا نشد یا عملیات او فعال نیست.</p><a class="button button-secondary" href="index.php?module=user-management">بازگشت به کاربران</a></section>';return;}
$siteUrl=rtrim(trim(tenant_setting_get($pdo,(int)$uid,'wp_site_url')),'/');
$profileStmt=$pdo->prepare('SELECT profile_details FROM wp_publishing_settings WHERE user_id=:uid AND site_key=:site LIMIT 1');
$profileStmt->execute(['uid'=>$uid,'site'=>tenant_site_key($pdo,(int)$uid,$siteUrl)]);
$customerProfileDetails=json_decode((string)$profileStmt->fetchColumn(),true);
if(!is_array($customerProfileDetails))$customerProfileDetails=[];
$useBrandLogo=($customerProfileDetails['use_brand_logo']??'1')!=='0';
$useProductImages=($customerProfileDetails['use_product_images']??'1')!=='0';
$useCompanyImages=($customerProfileDetails['use_company_images']??'1')!=='0';
$useCompanyImages=false; // تصاویر پایگاه دانش مدیریت در باکس مراجع نمایش داده نمی‌شوند.
$useImageStyles=false; // تصاویر کتابخانه سبک تصویری در مراجع عملیات محتوا استفاده نمی‌شوند.
$pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_model_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,topic_id BIGINT UNSIGNED NOT NULL,model_name VARCHAR(120) NOT NULL,slot VARCHAR(16) NOT NULL,feedback_type VARCHAR(16) NOT NULL,score SMALLINT NOT NULL DEFAULT 0,original_text TEXT NULL,edited_text TEXT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_model_title_feedback(user_id,topic_id,slot,feedback_type),KEY idx_model_title_feedback(user_id,model_name,slot,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$t=$pdo->prepare("SELECT t.id,t.position_no,t.title,t.social_title,t.social_prompt_approved,t.article_prompt_approved,t.image_prompt,t.style_reference_id,t.social_prompt,t.article_prompt,t.social_reference_ids,t.article_reference_ids,t.article_reference_model,t.social_reference_model,t.article_image_path,t.social_image_path,t.social_description,t.social_description_status,t.social_description_model,t.article_title_model,t.social_title_model,t.article_prompt_model,t.social_prompt_model,t.queue_status,(SELECT l.model FROM ai_usage_logs l WHERE l.operation_id=t.operation_id AND l.user_id=t.user_id AND l.created_at<=t.created_at ORDER BY l.id DESC LIMIT 1) AS title_model,(SELECT GREATEST(0,50+COALESCE(SUM(f.score),0)) FROM content_operation_model_feedback f WHERE f.model_name=(SELECT lm.model FROM ai_usage_logs lm WHERE lm.operation_id=t.operation_id AND lm.user_id=t.user_id AND lm.created_at<=t.created_at ORDER BY lm.id DESC LIMIT 1)) AS model_score FROM content_operation_topics t WHERE t.operation_id=:oid AND t.user_id=:uid ORDER BY t.position_no");$t->execute(['oid'=>$operation['id'],'uid'=>$uid]);$topics=$t->fetchAll(PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_title_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,topic_id BIGINT UNSIGNED NOT NULL,slot VARCHAR(16) NOT NULL,feedback_type VARCHAR(16) NOT NULL,feedback_value TINYINT(1) NOT NULL DEFAULT 0,original_text TEXT NULL,edited_text TEXT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_title_feedback(user_id,topic_id,slot,feedback_type),KEY idx_title_feedback_user(user_id,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$titleLikes=[];$likeStmt=$pdo->prepare("SELECT topic_id,slot FROM content_operation_title_feedback WHERE user_id=:uid AND feedback_type='like' AND feedback_value=1");$likeStmt->execute(['uid'=>$uid]);foreach($likeStmt->fetchAll(PDO::FETCH_ASSOC) as $likeRow)$titleLikes[(int)$likeRow['topic_id'].':'.(string)$likeRow['slot']]=true;
$imageStyleGallery=[];$imageStyleGalleryDir=APP_ROOT.'/storage/private/image-style-library';$legacyImageStyleGalleryFile=$imageStyleGalleryDir.'/styles.json';$imageStyleGalleryFile=app_global_json_path('image-style-library/styles.json');if(is_file($legacyImageStyleGalleryFile))$imageStyleGalleryFile=app_json_path_from_legacy($legacyImageStyleGalleryFile);$imageStyleGalleryData=is_file($imageStyleGalleryFile)?json_decode((string)file_get_contents($imageStyleGalleryFile),true):[];if(is_array($imageStyleGalleryData)){foreach(array_reverse($imageStyleGalleryData) as $galleryStyle){if(!is_array($galleryStyle))continue;$galleryId=(string)($galleryStyle['id']??'');$galleryFilename=(string)($galleryStyle['filename']??'');if(!preg_match('/^[a-f0-9]{8,32}$/',$galleryId)||$galleryFilename===''||basename($galleryFilename)!==$galleryFilename)continue;$galleryRoot=realpath($imageStyleGalleryDir);$galleryReal=realpath($imageStyleGalleryDir.'/'.$galleryFilename);if(!$galleryRoot||!$galleryReal||strpos($galleryReal,$galleryRoot.DIRECTORY_SEPARATOR)!==0||!is_file($galleryReal))continue;$galleryMime=(new finfo(FILEINFO_MIME_TYPE))->file($galleryReal);if(!in_array($galleryMime,['image/jpeg','image/png','image/webp'],true))continue;$imageStyleGallery[]=['id'=>$galleryId,'title'=>trim((string)($galleryStyle['title']??''))?:'نمونه بدون عنوان','url'=>'modules/image-style-library/image.php?id='.rawurlencode($galleryId),'filename'=>$galleryFilename];}}
?>

<section class="panel ops-page content-operations-page">
 <div class="ops-head"><div class="ops-heading-title"><h2>برنامه محتوایی</h2></div><div class="ops-head-actions"><button type="button" id="ops-style-gallery-open" class="button button-secondary ops-icon-action" title="گالری تصاویر پایگاه دانش" aria-label="گالری تصاویر پایگاه دانش"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg></button><button type="button" id="ops-regenerate" class="button button-secondary ops-icon-action" title="بازتولید ۳ عنوان" aria-label="بازتولید ۳ عنوان"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11a8 8 0 0 0-14.9-3M4 5v3h3M4 13a8 8 0 0 0 14.9 3M20 19v-3h-3"/></svg></button><a class="button button-secondary ops-icon-action" href="index.php?module=user-management" title="بازگشت به کاربران" aria-label="بازگشت به کاربران"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5m7-7-7 7 7 7"/></svg></a></div></div>
<div class="ops-style-gallery" id="ops-style-gallery" hidden><button type="button" class="ops-style-gallery-backdrop" data-style-gallery-close aria-label="بستن گالری"></button><section class="ops-style-gallery-dialog" role="dialog" aria-modal="true" aria-labelledby="ops-style-gallery-title"><button type="button" class="ops-style-gallery-close" data-style-gallery-close aria-label="بستن">×</button><div class="ops-style-gallery-grid" id="ops-style-gallery-grid"><?php if(!$imageStyleGallery): ?><p class="ops-style-gallery-empty">هنوز تصویری در پایگاه دانش ثبت نشده است.</p><?php else: ?><?php foreach($imageStyleGallery as $galleryImage): ?><article class="ops-style-gallery-item"><img src="<?=e($galleryImage['url'])?>" alt="" loading="lazy" draggable="true" data-style-gallery-image data-image-url="<?=e($galleryImage['url'])?>" data-image-name="<?=e($galleryImage['filename'])?>"></article><?php endforeach; ?><?php endif; ?></div></section></div> <div id="ops-message" class="notice ops-message" hidden></div>
 <?php if(empty($operation['keyword_tags_activated'])): ?><p>عملیات فعال است؛ منتظر بررسی و فعال‌سازی تگ‌ها در بانک کلمات کلیدی هستیم. پس از فعال‌سازی تگ‌ها، سه باکس برنامه محتوایی ساخته می‌شود.</p><a class="button button-secondary" href="index.php?module=keyword-bank&amp;user_id=<?= (int)$uid ?>">رفتن به بانک کلمات کلیدی</a><?php elseif(!$topics): ?><p>تگ‌ها فعال شده‌اند؛ هنوز باکسی ساخته نشده است. برای تلاش دوباره، تولید را اجرا کنید.</p><button type="button" id="ops-generate" class="button">ساخت ۳ باکس برنامه محتوایی</button><?php else: ?>
 <nav class="ops-queue-tabs" role="tablist" aria-label="وضعیت محتوا"><button type="button" class="ops-queue-tab is-active" data-queue-tab="action">صف اقدام <span id="ops-count-action">0</span></button><button type="button" class="ops-queue-tab" data-queue-tab="final">صف نهایی <span id="ops-count-final">0</span></button><button type="button" class="ops-queue-tab" data-queue-tab="sent">ارسال‌شده <span id="ops-count-sent">0</span></button></nav><div class="ops-queue-empty" data-queue-empty="sent" hidden>هنوز محتوایی ارسال نشده است.</div><div class="ops-grid" data-queue-list="action">
 <?php foreach($topics as $topic):
 $topicId=(int)$topic['id'];
 $socialIds=json_decode((string)($topic['social_reference_ids']??'[]'),true);$articleIds=json_decode((string)($topic['article_reference_ids']??'[]'),true);
 $socialIds=is_array($socialIds)?$socialIds:[];$articleIds=is_array($articleIds)?$articleIds:[];
 if(!$useProductImages){$socialIds=array_values(array_filter($socialIds,static fn($ref)=>!is_string($ref)||strpos($ref,'product:')!==0));$articleIds=array_values(array_filter($articleIds,static fn($ref)=>!is_string($ref)||strpos($ref,'product:')!==0));}
 if(!$useCompanyImages){$socialIds=array_values(array_filter($socialIds,static fn($ref)=>!is_string($ref)||strpos($ref,'company:')!==0));$articleIds=array_values(array_filter($articleIds,static fn($ref)=>!is_string($ref)||strpos($ref,'company:')!==0));}
 if(!$useImageStyles){$socialIds=array_values(array_filter($socialIds,static fn($ref)=>!is_string($ref)||strpos($ref,'style:')!==0));$articleIds=array_values(array_filter($articleIds,static fn($ref)=>!is_string($ref)||strpos($ref,'style:')!==0));}
 $legacyStyleId=trim((string)($topic['style_reference_id']??''));
 if($useImageStyles&&$legacyStyleId!==''&&!array_filter($socialIds,static fn($ref)=>is_string($ref)&&strpos($ref,'style:')===0))$socialIds[]='style:'.$legacyStyleId;
 if($useImageStyles&&$legacyStyleId!==''&&!array_filter($articleIds,static fn($ref)=>is_string($ref)&&strpos($ref,'style:')===0))$articleIds[]='style:'.$legacyStyleId;
 $referenceImages=[];$seenReferenceImages=[];
 foreach([['social',$socialIds],['article',$articleIds]] as [$referenceSlot,$referenceList]){foreach($referenceList as $referenceId){$referenceId=(string)$referenceId;if($referenceId!==''&&!isset($seenReferenceImages[$referenceId])){$seenReferenceImages[$referenceId]=true;$referenceImages[]=['slot'=>$referenceSlot,'id'=>$referenceId];if(count($referenceImages)>=6)break 2;}}}
 $socialPrompt=(string)($topic['social_prompt']??'');$articlePrompt=(string)($topic['article_prompt']??'');
 $socialFlowRefs=[];$articleFlowRefs=[];foreach([['social',$socialIds],['article',$articleIds]] as [$flowSlot,$flowRefs]){$userRefs=array_values(array_filter($flowRefs,static fn($ref)=>is_string($ref)&&(strpos($ref,'product:')===0||strpos($ref,'company:')===0)));$styles=array_values(array_filter($flowRefs,static fn($ref)=>is_string($ref)&&strpos($ref,'style:')===0));$selected=array_slice($userRefs,0,3);if($styles)$selected[]=$styles[0];elseif($useImageStyles&&trim((string)($topic['style_reference_id']??''))!=='')$selected[]='style:'.trim((string)$topic['style_reference_id']);if($flowSlot==='social')$socialFlowRefs=$selected;else $articleFlowRefs=$selected;}$makeFlowUrls=static function(array $refs,string $slot)use($topicId,$uid,$operationsApiUrl):array{$urls=[];foreach($refs as $ref)$urls[]=$operationsApiUrl.'?view_reference='.$topicId.'&user_id='.$uid.'&slot='.$slot.'&ref='.rawurlencode($ref);return $urls;};$socialFlowUrlsJson=json_encode($makeFlowUrls($socialFlowRefs,'social'),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);$articleFlowUrlsJson=json_encode($makeFlowUrls($articleFlowRefs,'article'),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
$imageKnowledgeSiteKey=tenant_site_key($pdo,(int)$uid,$siteUrl);$imageKnowledgeDir=APP_ROOT.'/user_uploads/user_'.$uid.'/sites/'.$imageKnowledgeSiteKey.'/knowledge_images';$imageKnowledgeManifestPath=app_user_json_path((int)$uid,'uploads/sites/'.$imageKnowledgeSiteKey.'/knowledge_images/manifest.json');if(is_file($imageKnowledgeDir.'/manifest.json'))$imageKnowledgeManifestPath=app_json_path_from_legacy($imageKnowledgeDir.'/manifest.json',(int)$uid);$imageKnowledgeManifest=is_file($imageKnowledgeManifestPath)?json_decode((string)file_get_contents($imageKnowledgeManifestPath),true):[];$imagePromptByFile=[];$referenceTitleById=[];if(is_array($imageKnowledgeManifest)){foreach($imageKnowledgeManifest as $knowledgeItem){$stored=basename((string)($knowledgeItem['stored_name']??''));$custom=trim((string)($knowledgeItem['prompt']??''));$imageTitle=trim((string)($knowledgeItem['title']??''));if($stored!==''){if($custom!=='')$imagePromptByFile[$stored]=$custom;if($imageTitle!=='')$referenceTitleById['product:'.$stored]=$imageTitle;}}}$imageCompanyDir=APP_ROOT.'/user_uploads/user_'.$uid.'/sites/'.$imageKnowledgeSiteKey.'/company_images';$imageCompanyManifestPath=app_user_json_path((int)$uid,'uploads/sites/'.$imageKnowledgeSiteKey.'/company_images/manifest.json');if(is_file($imageCompanyDir.'/manifest.json'))$imageCompanyManifestPath=app_json_path_from_legacy($imageCompanyDir.'/manifest.json',(int)$uid);$imageCompanyManifest=is_file($imageCompanyManifestPath)?json_decode((string)file_get_contents($imageCompanyManifestPath),true):[];if(is_array($imageCompanyManifest)){foreach($imageCompanyManifest as $companyItem){$stored=basename((string)($companyItem['stored_name']??''));$imageTitle=trim((string)($companyItem['title']??''));if($stored!==''&&$imageTitle!=='')$referenceTitleById['company:'.$stored]=$imageTitle;}}foreach($imageStyleGallery as $galleryStyle){if(!empty($galleryStyle['id'])&&!empty($galleryStyle['title']))$referenceTitleById['style:'.$galleryStyle['id']]=$galleryStyle['title'];}
 $appendSelectedImagePrompts=static function(string $prompt,array $refs)use($imagePromptByFile):string{$instructions=[];foreach($refs as $ref){if(is_string($ref)&&strpos($ref,'product:')===0){$file=basename(substr($ref,8));if(isset($imagePromptByFile[$file]))$instructions[]=$imagePromptByFile[$file];}}$instructions=array_values(array_unique($instructions));if(!$instructions)return $prompt;$imagePrompt=implode("؛ ",$instructions);return trim($prompt)."\n\nپرامپت تصویر: ".$imagePrompt;};
 $socialPrompt=$appendSelectedImagePrompts($socialPrompt,$socialFlowRefs);$articlePrompt=$appendSelectedImagePrompts($articlePrompt,$articleFlowRefs);
 if($socialPrompt===''&&$articlePrompt===''){$articlePrompt=(string)$topic['image_prompt'];$socialPrompt=$articlePrompt;}
 $logoDir=APP_ROOT.'/user_uploads/user_'.$uid.'/brand_logo';$logoFiles=$useBrandLogo?(glob($logoDir.'/brand.{png,jpg,webp}',GLOB_BRACE)?:[]):[];$brandLogoUrl=$logoFiles?($operationsApiUrl.'?view_logo='.(int)$uid):'';
 if($brandLogoUrl!==''){$socialFlowUrls=json_decode((string)$socialFlowUrlsJson,true)?:[];$articleFlowUrls=json_decode((string)$articleFlowUrlsJson,true)?:[];$socialFlowUrls[]=$brandLogoUrl;$articleFlowUrls[]=$brandLogoUrl;$socialFlowUrlsJson=json_encode($socialFlowUrls,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);$articleFlowUrlsJson=json_encode($articleFlowUrls,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);$logoInstruction="\n\nلوگوی برند به‌عنوان مرجع تصویری ارسال شده است؛ شکل، رنگ، نوشته و نسبت‌های آن را دقیقاً حفظ کن و آن را بدون بازطراحی در جایگاهی حرفه‌ای قرار بده.";$socialPrompt.=$logoInstruction;$articlePrompt.=$logoInstruction;}

 $articlePath=(string)($topic['article_image_path']??'');
 $socialPath=(string)($topic['social_image_path']??'');
 ?>
 <article class="ops-card" data-topic-card="<?=$topicId?>" data-title-model="<?=e((string)($topic['title_model']??''))?>" data-queue-status="<?=e((string)($topic['queue_status']??'action'))?>">
  <div class="ops-card-identity">
   <div class="ops-card-top"><span class="ops-number" <?php if($brandLogoUrl!==''): ?>data-logo-copy data-logo-url="<?=e($brandLogoUrl)?>" draggable="true" title="کلیک: کپی لوگو | درگ: انتقال لوگو به Flow" style="cursor:grab" aria-label="کپی یا انتقال لوگوی برند به Flow"<?php endif; ?>><?=e((string)$topic['position_no'])?></span><div class="ops-card-tools"><button type="button" class="ops-topic-delete" aria-label="حذف موضوع" title="حذف موضوع">×</button></div></div>
   <?php if($referenceImages): ?>
   <div class="ops-refs" aria-label="تصاویر مرجع مرتبط با موضوع">
    <?php $referenceRefreshRendered=[]; foreach($referenceImages as $referenceImage): ?>
     <figure class="ops-ref"><img loading="lazy" src="<?=e($operationsApiUrl)?>?view_reference=<?=$topicId?>&amp;user_id=<?=$uid?>&amp;slot=<?=e($referenceImage['slot'])?>&amp;ref=<?=rawurlencode($referenceImage['id'])?>" alt="<?=e($referenceTitleById[$referenceImage['id']]??'تصویر مرجع مرتبط')?>" title="<?=e($referenceTitleById[$referenceImage['id']]??'تصویر مرجع مرتبط')?>"><?php if(strpos($referenceImage['id'],'product:')===0||strpos($referenceImage['id'],'company:')===0): ?><button type="button" class="ops-reference-replace" data-reference-replace data-slot="<?=e($referenceImage['slot'])?>" data-reference-id="<?=e($referenceImage['id'])?>" title="جایگزینی همین تصویر" aria-label="جایگزینی همین تصویر">×</button><?php endif; ?><?php $referenceSelectorModel=strtolower(trim((string)($topic[$referenceImage['slot'].'_reference_model']??''))); $referenceModelLabels=['gpt-6-luna'=>'GPT-6 Luna','gpt-4o-mini'=>'GPT-4o mini','gpt-5.6-luna'=>'GPT-5.6 Luna']; if(isset($referenceModelLabels[$referenceSelectorModel])): ?><small class="ops-ref-model" dir="ltr"><?=e($referenceModelLabels[$referenceSelectorModel])?></small><?php endif; ?></figure>
    <?php endforeach; ?>
   </div>
   <?php endif; ?>
  </div>
  <div class="ops-prompts">
   <section class="ops-panel" data-slot="social">
    <span class="ops-title-model" style="display:block;font-size:11px;opacity:.7;margin-bottom:5px"><?=e(trim(preg_replace('/[\s·_-]*[۰-۹٠-٩0-9]{4}[\/.-][۰-۹٠-٩0-9]{1,2}[\/.-][۰-۹٠-٩0-9]{1,2}$/u', '', (string)(trim((string)($topic['social_title_model']??''))!==''?$topic['social_title_model']:($topic['title_model']??'نامشخص')))))?></span><div class="ops-social-title-wrap"><span>تیتر سوشال</span><button type="button" class="ops-title-like ops-refresh-output" data-output-refresh="title" data-slot="social" aria-label="تولید دوباره تیتر سوشال" title="رفرش تیتر سوشال">↻</button><div class="ops-social-inline-title" contenteditable="<?=((string)($topic['queue_status']??'action')==='sent')?'false':'true'?>" spellcheck="false" aria-label="برای تغییر تیتر سوشال کلیک کنید"><?=e(trim((string)($topic['social_title']??''))!==''?$topic['social_title']:$topic['title'])?></div></div>
    <div class="ops-social-description" data-social-description-wrap>
     <div class="ops-description-heading"><label for="ops-social-description-<?=$topicId?>">توضیح کوتاه سوشال</label><?php if((string)($topic['queue_status']??'')!=='sent'): ?><button type="button" class="button button-secondary ops-icon-action" data-description-refresh title="تولید دوباره با مدل دیگر" aria-label="تولید دوباره توضیح کوتاه" <?=((string)($topic['queue_status']??'')!=='final')?'disabled':''?>>↻</button><?php endif; ?></div>
     <textarea id="ops-social-description-<?=$topicId?>" data-social-description maxlength="500" rows="3" placeholder="پس از ورود به صف نهایی، توضیح کوتاه اینجا ساخته می‌شود." <?=((string)($topic['queue_status']??'action')==='sent')?'readonly':''?>><?=e((string)($topic['social_description']??''))?></textarea>
     <small data-description-status><?=((string)($topic['social_description_status']??'pending'))==='ready'?'ذخیره‌شده':(((string)($topic['social_description_status']??'pending'))==='failed'?'تولید ناموفق؛ برای تلاش دوباره رفرش را بزنید.':'با ورود به صف نهایی ساخته می‌شود.')?></small>
     <small data-description-model dir="ltr"><?=e((string)($topic['social_description_model']??''))?></small>
    </div>
    <label class="ops-image-preview ops-image-upload-area" data-image-preview="social" title="برای بارگذاری تصویر کلیک کنید">
     <?php if($socialPath!==''): ?><img loading="lazy" src="<?=e($operationsApiUrl)?>?view_image=<?=$topicId?>&amp;user_id=<?=$uid?>&amp;slot=social" alt="تصویر شبکه‌های اجتماعی">
     <?php else: ?><span class="ops-image-placeholder" aria-hidden="true"><span class="ops-upload-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="1.25" stroke-linecap="round"/></svg></span><span>انتخاب تصویر</span></span><?php endif; ?>
     <input class="ops-upload" type="file" accept="image/jpeg,image/png,image/webp" data-topic="<?=$topicId?>" data-slot="social" data-platform="شبکه‌های اجتماعی" aria-label="بارگذاری تصویر شبکه‌های اجتماعی">
    </label>
    <div class="ops-prompt-actions"><button type="button" class="ops-title-like ops-refresh-output" data-output-refresh="prompt" data-slot="social" aria-label="تولید دوباره پرامپت اینستاگرام" title="رفرش پرامپت اینستاگرام">↻</button><?php if($socialPrompt!==''): ?><button type="button" class="button ops-copy" data-prompt="<?=e($socialPrompt)?>" title="ارسال پرامپت به Flow" data-flow-image-urls="<?=e((string)$socialFlowUrlsJson)?>">پرامپت اینستاگرام</button><?php else: ?><span class="ops-prompt-disabled">تولید پرامپت فعلاً غیرفعال است</span><?php endif; ?><small class="ops-prompt-model" dir="ltr"><?=e((string)($topic['social_prompt_model']??''))?></small></div>
    
   </section>
   <section class="ops-panel" data-slot="article">
    <span class="ops-title-model" style="display:block;font-size:11px;opacity:.7;margin-bottom:5px"><?=e(trim(preg_replace('/[\s·_-]*[۰-۹٠-٩0-9]{4}[\/.-][۰-۹٠-٩0-9]{1,2}[\/.-][۰-۹٠-٩0-9]{1,2}$/u', '', (string)(trim((string)($topic['article_title_model']??''))!==''?$topic['article_title_model']:($topic['title_model']??'نامشخص')))))?></span><div class="ops-social-title-wrap ops-article-title-wrap"><span>تیتر وردپرس</span><button type="button" class="ops-title-like ops-refresh-output" data-output-refresh="title" data-slot="article" aria-label="تولید دوباره تیتر وردپرس" title="رفرش تیتر وردپرس">↻</button><div class="ops-inline-title ops-social-inline-title" contenteditable="<?=((string)($topic['queue_status']??'action')==='sent')?'false':'true'?>" spellcheck="false" aria-label="برای تغییر تیتر وردپرس کلیک کنید"><?=e($topic['title'])?></div></div>
    <label class="ops-image-preview ops-image-upload-area" data-image-preview="article" title="برای بارگذاری تصویر کلیک کنید">
     <?php if($articlePath!==''): ?><img loading="lazy" src="<?=e($operationsApiUrl)?>?view_image=<?=$topicId?>&amp;user_id=<?=$uid?>&amp;slot=article" alt="تصویر مقاله وردپرس">
     <?php else: ?><span class="ops-image-placeholder" aria-hidden="true"><span class="ops-upload-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="1.25" stroke-linecap="round"/></svg></span><span>انتخاب تصویر</span></span><?php endif; ?>
     <input class="ops-upload" type="file" accept="image/jpeg,image/png,image/webp" data-topic="<?=$topicId?>" data-slot="article" data-platform="وردپرس" aria-label="بارگذاری تصویر مقاله وردپرس">
    </label>
    <div class="ops-prompt-actions"><button type="button" class="ops-title-like ops-refresh-output" data-output-refresh="prompt" data-slot="article" aria-label="تولید دوباره پرامپت وردپرس" title="رفرش پرامپت وردپرس">↻</button><?php if($articlePrompt!==''): ?><button type="button" class="button ops-copy" data-prompt="<?=e($articlePrompt)?>" title="ارسال پرامپت به Flow" data-flow-image-urls="<?=e((string)$articleFlowUrlsJson)?>">پرامپت وردپرس</button><?php else: ?><span class="ops-prompt-disabled">تولید پرامپت فعلاً غیرفعال است</span><?php endif; ?><small class="ops-prompt-model" dir="ltr"><?=e((string)($topic['article_prompt_model']??''))?></small></div>
    
   </section>
  </div>
 </article>
 <?php endforeach; ?></div><div class="ops-grid" data-queue-list="final" hidden></div><div class="ops-grid" data-queue-list="sent" hidden></div>
 
<?php endif; ?>
<div class="ops-delete-feedback" id="ops-delete-feedback" hidden><div class="ops-delete-feedback-backdrop" data-feedback-cancel></div><section class="ops-delete-feedback-dialog" role="dialog" aria-modal="true" aria-labelledby="ops-delete-feedback-title"><button type="button" class="ops-delete-feedback-close" data-feedback-cancel>×</button><h3 id="ops-delete-feedback-title">مشکل این موضوع چی بود؟</h3><p>مواردی که باعث شدند این موضوع را حذف کنید انتخاب کنید:</p><div class="ops-delete-feedback-options"><label><input type="checkbox" value="موضوع یا ایده نامناسب / تکراری"> موضوع یا ایده نامناسب / تکراری</label><label><input type="checkbox" value="تیتر سوشال"> تیتر سوشال</label><label><input type="checkbox" value="پرامپت سوشال"> پرامپت سوشال</label><label><input type="checkbox" value="تصویر سوشال"> تصویر سوشال</label><label><input type="checkbox" value="تیتر وردپرس"> تیتر وردپرس</label><label><input type="checkbox" value="پرامپت وردپرس"> پرامپت وردپرس</label><label><input type="checkbox" value="تصویر وردپرس"> تصویر وردپرس</label><label><input type="checkbox" value="اطلاعات یا مشخصات اشتباه"> اطلاعات یا مشخصات اشتباه</label><label><input type="checkbox" value="سایر موارد"> سایر موارد</label></div><div class="ops-delete-feedback-actions"><button type="button" class="button button-secondary" data-feedback-cancel>انصراف</button><button type="button" class="button" id="ops-delete-feedback-submit">ثبت و حذف موضوع</button></div></section></div>
<script>
(function(){
 const endpoint='modules/user-management/operations_api.php',feedbackEndpoint='modules/user-management/title_feedback_api.php',token=<?=json_encode(csrf_token())?>,userId=<?=(int)$uid?>,useSeoStats=<?=$useSeoStats?'true':'false'?>,box=document.getElementById('ops-message');

 const queueTabs=document.querySelectorAll('[data-queue-tab]');
 const actionList=document.querySelector('[data-queue-list="action"]');
 const finalList=document.querySelector('[data-queue-list="final"]');
 const sentEmpty=document.querySelector('[data-queue-empty="sent"]');const deleteFeedback=document.getElementById('ops-delete-feedback'),deleteFeedbackSubmit=document.getElementById('ops-delete-feedback-submit');let pendingDeleteCard=null;
 const sentList=document.querySelector('[data-queue-list="sent"]');
 function refreshQueueCounts(){
  const cards=[...document.querySelectorAll('[data-topic-card]')];
  ['action','final','sent'].forEach(status=>{const count=cards.filter(card=>card.dataset.queueStatus===status).length;const el=document.getElementById('ops-count-'+status);if(el)el.textContent=count;});
 }
 function selectQueue(status){
  queueTabs.forEach(tab=>tab.classList.toggle('is-active',tab.dataset.queueTab===status));
  if(actionList)actionList.hidden=status!=='action';
  if(finalList)finalList.hidden=status!=='final';
  if(sentList)sentList.hidden=status!=='sent';
  if(sentEmpty)sentEmpty.hidden=status!=='sent'||!!(sentList&&sentList.children.length);
 }
 queueTabs.forEach(tab=>tab.addEventListener('click',()=>selectQueue(tab.dataset.queueTab)));
 if(actionList&&finalList&&sentList){
  [...actionList.querySelectorAll('[data-topic-card]')].forEach(card=>{
   if(card.dataset.queueStatus==='final')finalList.appendChild(card);
   else if(card.dataset.queueStatus==='sent')sentList.appendChild(card);
  });
  [...document.querySelectorAll('[data-topic-card]')].forEach(card=>{
   const sent=card.dataset.queueStatus==='sent';
   card.querySelectorAll('.ops-upload,.ops-copy,.ops-prompt-approve,.ops-topic-delete,.ops-title-like,.ops-refresh-output, .ops-reference-replace').forEach(el=>{el.disabled=sent;});
   if(sent)card.classList.add('is-sent');
  });
  refreshQueueCounts();
 }


 const logoBadges=document.querySelectorAll('[data-logo-copy]');
 let brandLogoBlob=null;
 if(logoBadges.length){
  const logoUrl=logoBadges[0].dataset.logoUrl;
  fetch(logoUrl,{credentials:'same-origin'}).then(response=>{if(!response.ok)throw new Error('logo');return response.blob();}).then(blob=>{if(blob.type.startsWith('image/'))brandLogoBlob=blob;}).catch(()=>{});
  logoBadges.forEach(logoBadge=>{
   logoBadge.addEventListener('click',async()=>{
    try{
     const blob=brandLogoBlob||await fetch(logoUrl,{credentials:'same-origin'}).then(response=>{if(!response.ok)throw new Error('دریافت لوگو ناموفق بود.');return response.blob();});
     if(!navigator.clipboard||typeof ClipboardItem==='undefined')throw new Error('کپی تصویر در این مرورگر پشتیبانی نمی‌شود.');
     await navigator.clipboard.write([new ClipboardItem({[blob.type||'image/png']:blob})]);
     msg('لوگوی برند کپی شد؛ می‌توانید آن را در Google Flow جای‌گذاری کنید.',true);
    }catch(error){msg(error.message||'کپی لوگو ناموفق بود؛ مجوز Clipboard مرورگر را بررسی کنید.',false);}
   });
   logoBadge.addEventListener('dragstart',event=>{
    if(!event.dataTransfer)return;
    event.dataTransfer.effectAllowed='copy';
    const absoluteLogo=new URL(logoUrl,window.location.href);
    if(!['http:','https:'].includes(absoluteLogo.protocol))return;
    const absoluteLogoUrl=absoluteLogo.href;
    event.dataTransfer.setData('text/uri-list',absoluteLogoUrl);
    event.dataTransfer.setData('text/plain',absoluteLogoUrl);
    const dragImage=document.createElement('img');
    dragImage.src=absoluteLogoUrl;
    dragImage.alt='Brand logo';
    event.dataTransfer.setData('text/html',dragImage.outerHTML);
    if(brandLogoBlob){
     const ext=({'image/jpeg':'jpg','image/png':'png','image/webp':'webp'})[brandLogoBlob.type]||'png';
     const file=new File([brandLogoBlob],'brand-logo.'+ext,{type:brandLogoBlob.type});
     try{event.dataTransfer.items.add(file);}catch(_){}
    }
   });
  });
 }
 function msg(text,ok){box.hidden=false;box.className=ok?'success':'notice';box.textContent=text;}
 function closeDeleteFeedback(){deleteFeedback.hidden=true;pendingDeleteCard=null;deleteFeedback.querySelectorAll('input').forEach(x=>x.checked=false);}deleteFeedback.querySelectorAll('[data-feedback-cancel]').forEach(x=>x.addEventListener('click',closeDeleteFeedback));deleteFeedbackSubmit.addEventListener('click',async()=>{if(!pendingDeleteCard)return;const card=pendingDeleteCard,del=card.querySelector('.ops-topic-delete'),reasons=[...deleteFeedback.querySelectorAll('input:checked')].map(x=>x.value),fd=new FormData();fd.append('action','delete_topic');fd.append('user_id',userId);fd.append('topic_id',card.dataset.topicCard);fd.append('reasons',JSON.stringify(reasons));deleteFeedbackSubmit.disabled=true;if(del)del.disabled=true;try{await send(fd);closeDeleteFeedback();card.classList.add('ops-card-leaving');setTimeout(()=>{card.remove();refreshQueueCounts();},350);msg('موضوع حذف شد.',true);}catch(e){msg(e.message,false);if(del)del.disabled=false;}finally{deleteFeedbackSubmit.disabled=false;}});document.querySelectorAll('[data-topic-card]').forEach(card=>{
  card.querySelectorAll('[data-prompt-approve]').forEach(button=>button.addEventListener('click',async()=>{
   const fd=new FormData();fd.append('action','set_prompt_approval');fd.append('user_id',userId);fd.append('topic_id',card.dataset.topicCard);fd.append('slot',button.dataset.slot);fd.append('approved',button.classList.contains('is-approved')?'0':'1');button.disabled=true;
   try{const result=await send(fd);button.classList.toggle('is-approved',result.approved===1);msg(result.message||'وضعیت تأیید ذخیره شد.',true);}catch(err){msg(err.message,false);}finally{button.disabled=card.dataset.queueStatus==='sent';}
  }));
 });
 function showUploadResult(preview,state){
  preview.querySelectorAll('.ops-upload-feedback').forEach(el=>el.remove());
  const mark=document.createElement('span');mark.className='ops-upload-feedback is-'+state;mark.setAttribute('aria-hidden','true');
  mark.innerHTML=state==='success'?'<svg viewBox="0 0 24 24"><path d="m5 12 4.5 4.5L19 7"/></svg>':state==='error'?'<svg viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></svg>':'';
  preview.appendChild(mark);
  if(state==='success'){mark.classList.add('is-visible');setTimeout(()=>{mark.classList.add('is-leaving');setTimeout(()=>mark.remove(),350);},1200);}
  else if(state==='error'){mark.classList.add('is-visible');setTimeout(()=>{mark.classList.add('is-leaving');setTimeout(()=>mark.remove(),350);},3000);}
 }
 async function sendTitleFeedback(fd){fd.append('csrf_token',token);const r=await fetch(feedbackEndpoint,{method:'POST',body:fd,credentials:'same-origin'});const d=await r.json();if(!r.ok||!d.success)throw new Error(d.message||'ثبت بازخورد مدل ناموفق بود.');return d;}
 async function send(fd){fd.append('csrf_token',token);const r=await fetch(endpoint,{method:'POST',body:fd,credentials:'same-origin'});const raw=await r.text();let d;try{d=JSON.parse(raw);}catch(parseError){const parsedError=new DOMParser().parseFromString(raw,'text/html');const serverMessage=(parsedError.body?.textContent||'').replace(/\\s+/g,' ').trim();throw new Error('خطای پاسخ سرور (HTTP '+r.status+'): '+(serverMessage||'پاسخ خالی یا JSON نامعتبر است.').slice(0,1200));}if(!r.ok||!d.success)throw new Error(d.message||('عملیات ناموفق بود (HTTP '+r.status+').'));return d;}
 async function prepareSeoEvidence(){
  msg('ابتدا آمار گوگل آنالیتیکس و سرچ کنسول و تحلیل هوشمند دریافت می‌شود…',true);
  const frame=document.createElement('iframe');
  frame.title='دریافت گزارش سئو';
  frame.setAttribute('aria-hidden','true');
  frame.style.cssText='position:fixed;width:1px;height:1px;left:-10000px;top:-10000px;border:0;opacity:0;pointer-events:none';
  frame.src='index.php?module=seo-check&user_id='+encodeURIComponent(userId)+'&auto_report=1';
  document.body.appendChild(frame);
  try{
   await new Promise((resolve,reject)=>{
    let finished=false;
    const cleanup=()=>{window.removeEventListener('message',onMessage);clearTimeout(timeout);frame.remove();};
    const timeout=setTimeout(()=>{if(finished)return;finished=true;cleanup();reject(new Error('دریافت گزارش سئو بیش از حد طول کشید؛ تیترها تولید نشدند.'));},300000);
    const onMessage=event=>{
     if(event.origin!==window.location.origin||event.source!==frame.contentWindow||event.data?.type!=='seo-report-ready')return;
     if(finished)return;finished=true;cleanup();
     if(event.data.success)resolve();
     else reject(new Error(event.data.message||'دریافت آمار یا ذخیره گزارش سئو ناموفق بود؛ تیترها تولید نشدند.'));
    };
    window.addEventListener('message',onMessage);
    frame.addEventListener('error',()=>{if(finished)return;finished=true;cleanup();reject(new Error('صفحه گزارش سئو بارگذاری نشد.'));},{once:true});
   });
  }finally{if(frame.isConnected)frame.remove();}
 }
 async function generateTopics(action,button){
  button.disabled=true;button.textContent=action==='generate_replacement_topic'?'در حال تولید عنوان جایگزین…':'در حال تولید سه تیتر با هوش مصنوعی…';
  try{
   const fd=new FormData();fd.append('action',action);fd.append('user_id',userId);
   const d=await send(fd);msg(d.message,true);location.reload();
  }catch(e){msg(e.message,false);button.disabled=false;button.textContent='تلاش دوباره';}
 }
 const styleGallery=document.getElementById('ops-style-gallery'),styleGalleryOpen=document.getElementById('ops-style-gallery-open');
 if(styleGallery&&styleGalleryOpen){
  const closeGallery=()=>{styleGallery.hidden=true;document.body.classList.remove('ops-style-gallery-open');};
  styleGalleryOpen.addEventListener('click',()=>{styleGallery.hidden=false;document.body.classList.add('ops-style-gallery-open');});
  styleGallery.querySelectorAll('[data-style-gallery-close]').forEach(button=>button.addEventListener('click',closeGallery));
  document.addEventListener('keydown',event=>{if(event.key==='Escape'&&!styleGallery.hidden)closeGallery();});
  const galleryBlobs=new WeakMap();
  styleGallery.querySelectorAll('[data-style-gallery-image]').forEach(img=>{
   const imageUrl=img.dataset.imageUrl;
   fetch(imageUrl,{credentials:'same-origin'}).then(response=>{if(!response.ok)throw new Error('image');return response.blob();}).then(blob=>{if(blob.type.startsWith('image/'))galleryBlobs.set(img,blob);}).catch(()=>{});
   img.addEventListener('dragstart',event=>{
    if(!event.dataTransfer)return;
    event.dataTransfer.effectAllowed='copy';
    const absoluteUrl=new URL(imageUrl,window.location.href).href;
    event.dataTransfer.setData('text/uri-list',absoluteUrl);
    event.dataTransfer.setData('text/plain',absoluteUrl);
    event.dataTransfer.setData('text/html','<img src="'+absoluteUrl+'" alt="'+(img.alt||'Reference image')+'">');
    const blob=galleryBlobs.get(img);
    if(blob){const ext=({'image/jpeg':'jpg','image/png':'png','image/webp':'webp'})[blob.type]||'png';try{event.dataTransfer.items.add(new File([blob],img.dataset.imageName||('reference.'+ext),{type:blob.type}));}catch(_){}}
   });
   img.addEventListener('click',async()=>{
    try{const blob=galleryBlobs.get(img)||await fetch(imageUrl,{credentials:'same-origin'}).then(response=>{if(!response.ok)throw new Error('دریافت تصویر ناموفق بود.');return response.blob();});if(!navigator.clipboard||typeof ClipboardItem==='undefined')throw new Error('کپی تصویر در این مرورگر پشتیبانی نمی‌شود.');await navigator.clipboard.write([new ClipboardItem({[blob.type||'image/png']:blob})]);msg('تصویر کپی شد؛ می‌توانید آن را در Google Flow جای‌گذاری کنید.',true);}catch(error){msg(error.message||'کپی تصویر ناموفق بود.',false);}
   });
  });
 }
 const regen=document.getElementById('ops-regenerate');
 if(regen)regen.addEventListener('click',async()=>{if(!(await window.appConfirm('سه تیتر تازه با هوش مصنوعی جایگزین فهرست فعلی شوند؟')))return;await generateTopics('regenerate_topics',regen);});
 const gen=document.getElementById('ops-generate');
 if(gen)gen.addEventListener('click',async()=>{await generateTopics('generate_topics',gen);});
 document.querySelectorAll('[data-topic-card]').forEach(card=>{
  card.querySelectorAll('[data-output-refresh]').forEach(button=>button.addEventListener('click',async()=>{const type=button.dataset.outputRefresh,slot=button.dataset.slot,old=button.textContent;button.disabled=true;button.textContent='…';try{const fd=new FormData();fd.append('action',type==='title'?'regenerate_title':'regenerate_image_prompt');fd.append('user_id',userId);fd.append('topic_id',card.dataset.topicCard);fd.append('slot',slot);const result=await send(fd);msg(result.message||'خروجی جدید تولید شد.',true);location.reload();}catch(error){msg(error.message,false);button.textContent=old;button.disabled=card.dataset.queueStatus==='sent';}}));
  card.querySelectorAll('[data-reference-replace]').forEach(button=>button.addEventListener('click',async()=>{if(card.dataset.queueStatus==='sent')return;const old=button.textContent;button.disabled=true;button.textContent='…';try{const fd=new FormData();fd.append('action','replace_reference_image');fd.append('user_id',userId);fd.append('topic_id',card.dataset.topicCard);fd.append('slot',button.dataset.slot);fd.append('reference_id',button.dataset.referenceId);const result=await send(fd);msg(result.message||'همین تصویر جایگزین شد.',true);location.reload();}catch(error){msg(error.message,false);button.textContent=old;button.disabled=card.dataset.queueStatus==='sent';}}));
  const descriptionField=card.querySelector('[data-social-description]');
  if(descriptionField&&card.dataset.queueStatus!=='sent'){
   let savedDescription=descriptionField.value;
   let descriptionSavePromise=Promise.resolve();
   descriptionField.addEventListener('blur',()=>{
    const description=descriptionField.value.trim();if(description===savedDescription)return;
    descriptionSavePromise=(async()=>{
     const fd=new FormData();fd.append('action','save_social_description');fd.append('user_id',userId);fd.append('topic_id',card.dataset.topicCard);fd.append('description',description);
     try{await send(fd);savedDescription=description;const status=card.querySelector('[data-description-status]');if(status)status.textContent='ذخیره شد.';}
     catch(error){descriptionField.value=savedDescription;msg(error.message,false);}
    })();
   });
   const refreshDescription=card.querySelector('[data-description-refresh]');
   if(refreshDescription)refreshDescription.addEventListener('click',async()=>{
    refreshDescription.disabled=true;const status=card.querySelector('[data-description-status]');
    try{
     await descriptionSavePromise;
     const currentDescription=descriptionField.value.trim();
     if(currentDescription!==savedDescription){const saveFd=new FormData();saveFd.append('action','save_social_description');saveFd.append('user_id',userId);saveFd.append('topic_id',card.dataset.topicCard);saveFd.append('description',currentDescription);await send(saveFd);savedDescription=currentDescription;}
     if(status)status.textContent='در حال تولید با مدل دیگر…';
     const fd=new FormData();fd.append('action','regenerate_social_description');fd.append('user_id',userId);fd.append('topic_id',card.dataset.topicCard);
     const result=await send(fd);descriptionField.value=result.social_description||'';savedDescription=descriptionField.value;const model=card.querySelector('[data-description-model]');if(model)model.textContent=result.model||'';if(status)status.textContent='ذخیره‌شده';msg(result.message||'توضیح جدید تولید شد.',true);
    }catch(error){if(status)status.textContent='تولید ناموفق بود؛ متن قبلی حفظ شده است.';msg(error.message,false);}
    finally{refreshDescription.disabled=false;}
   });
  }
  const heading=card.querySelector('.ops-inline-title');
  const socialHeading=card.querySelector('.ops-social-inline-title');
  const del=card.querySelector('.ops-topic-delete');
  if(heading&&card.dataset.queueStatus!=='sent'){
   let savedTitle=heading.textContent.trim();
   heading.addEventListener('keydown',event=>{
    if(event.key==='Enter'){event.preventDefault();heading.blur();}
    if(event.key==='Escape'){event.preventDefault();heading.textContent=savedTitle;heading.blur();}
   });
   heading.addEventListener('blur',async()=>{
    const title=heading.textContent.replace(/\s+/g,' ').trim();
    if(!title||title===savedTitle){heading.textContent=savedTitle;return;}
    heading.textContent=title;
    heading.contentEditable='false';
    const fd=new FormData();fd.append('action','rename_topic');fd.append('user_id',userId);fd.append('topic_id',card.dataset.topicCard);fd.append('title',title);fd.append('original_title',savedTitle);
    try{await send(fd);const original=savedTitle;savedTitle=title;const fb=new FormData();fb.append('action','edit');fb.append('user_id',userId);fb.append('topic_id',card.dataset.topicCard);fb.append('slot','article');fb.append('original_text',original);fb.append('edited_text',title);try{await sendTitleFeedback(fb);}catch(fe){msg('عنوان ذخیره شد؛ ثبت یادگیری مدل ناموفق بود: '+fe.message,false);}}
    catch(e){heading.textContent=savedTitle;msg(e.message,false);}
    finally{if(card.dataset.queueStatus!=='sent')heading.contentEditable='true';}
   });
  }
  if(socialHeading&&card.dataset.queueStatus!=='sent'){
   let savedSocialTitle=socialHeading.textContent.trim();
   socialHeading.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();socialHeading.blur();}if(event.key==='Escape'){event.preventDefault();socialHeading.textContent=savedSocialTitle;socialHeading.blur();}});
   socialHeading.addEventListener('blur',async()=>{
    const title=socialHeading.textContent.replace(/\s+/g,' ').trim();
    if(!title||title===savedSocialTitle){socialHeading.textContent=savedSocialTitle;return;}
    socialHeading.textContent=title;socialHeading.contentEditable='false';
    const fd=new FormData();fd.append('action','rename_social_title');fd.append('user_id',userId);fd.append('topic_id',card.dataset.topicCard);fd.append('title',title);fd.append('original_title',savedSocialTitle);
    try{await send(fd);const original=savedSocialTitle;savedSocialTitle=title;const fb=new FormData();fb.append('action','edit');fb.append('user_id',userId);fb.append('topic_id',card.dataset.topicCard);fb.append('slot','social');fb.append('original_text',original);fb.append('edited_text',title);try{await sendTitleFeedback(fb);}catch(fe){msg('عنوان ذخیره شد؛ ثبت یادگیری مدل ناموفق بود: '+fe.message,false);}}catch(e){socialHeading.textContent=savedSocialTitle;msg(e.message,false);}finally{if(card.dataset.queueStatus!=='sent')socialHeading.contentEditable='true';}
   });
  }
  if(del)del.addEventListener('click',async()=>{
   if(card.dataset.queueStatus==='sent')return;
   pendingDeleteCard=card;deleteFeedback.hidden=false;
  });
 });
 document.querySelectorAll('.ops-copy').forEach(button=>button.addEventListener('click',async()=>{const prompt=button.dataset.prompt||'';let imageUrls=[];try{imageUrls=JSON.parse(button.dataset.flowImageUrls||'[]');}catch(_){}imageUrls=[...new Set(imageUrls.filter(url=>typeof url==='string'&&url.trim()))].slice(0,4);const imageUrl=imageUrls[0]||'';const old=button.textContent;button.disabled=true;button.textContent=imageUrl?'در حال ارسال به Flow…':'در حال ارسال پرامپت به Flow…';let timeoutId,resultReceived=false;const restore=()=>{button.disabled=false;button.textContent=old;};try{const onResult=event=>{if(event.source!==window||event.origin!==window.location.origin||event.data?.type!=='ALI_FLOW_RESULT')return;resultReceived=true;window.removeEventListener('message',onResult);clearTimeout(timeoutId);restore();if(event.data.ok)msg(imageUrl?'پرامپت و تصویر مرجع به Google Flow ارسال شدند.':'پرامپت بدون تصویر مرجع به Google Flow ارسال شد.',true);else msg('ارسال به Flow ناموفق بود: '+(event.data.error||'خطای نامشخص'),false);};window.addEventListener('message',onResult);timeoutId=setTimeout(()=>{window.removeEventListener('message',onResult);if(!resultReceived){restore();msg('پاسخی از افزونه دریافت نشد؛ فعال بودن افزونه Chrome را بررسی کنید.',false);}},60000);window.postMessage({type:'ALI_FLOW_SEND',prompt,imageUrl},window.location.origin);}catch(error){restore();msg('آماده‌سازی ارسال ناموفق بود: '+(error.message||'خطای نامشخص'),false);}}));document.querySelectorAll('.ops-upload').forEach(input=>input.addEventListener('change',async()=>{
  const file=input.files&&input.files[0];if(!file)return;
  const card=input.closest('[data-topic-card]'),slot=input.dataset.slot,preview=card.querySelector('[data-image-preview="'+slot+'"]');
  input.disabled=true;showUploadResult(preview,'loading');
  try{
   const fd=new FormData();fd.append('action','upload_image');fd.append('csrf_token',token);fd.append('user_id',userId);fd.append('topic_id',input.dataset.topic);fd.append('slot',slot);fd.append('image',file);
   const response=await fetch(endpoint,{method:'POST',body:fd,credentials:'same-origin'});const raw=await response.text();let data;try{data=JSON.parse(raw);}catch(parseError){const parsedError=new DOMParser().parseFromString(raw,'text/html');throw new Error('پاسخ نامعتبر سرور (HTTP '+response.status+'): '+(parsedError.body?.textContent||'').replace(/\\s+/g,' ').trim().slice(0,900));}if(!response.ok||!data.success)throw new Error(data.message||'بارگذاری ناموفق بود (HTTP '+response.status+').');
   const img=document.createElement('img');img.alt=slot==='article'?'تصویر مقاله وردپرس':'تصویر شبکه‌های اجتماعی';img.src=endpoint+'?view_image='+encodeURIComponent(input.dataset.topic)+'&user_id='+userId+'&slot='+slot+'&v='+Date.now();preview.querySelectorAll('img,.ops-image-placeholder').forEach(el=>el.remove());preview.insertBefore(img,input);
   showUploadResult(preview,'success');
   if(data.queue_status==='final'){
    const descriptionField=card.querySelector('[data-social-description]'),descriptionStatus=card.querySelector('[data-description-status]');
    if(descriptionField&&data.social_description)descriptionField.value=data.social_description;
    if(descriptionStatus)descriptionStatus.textContent=data.social_description?'ذخیره‌شده':'توضیح هنوز ساخته نشده است؛ برای تلاش دوباره رفرش را بزنید.';
    const descriptionModel=card.querySelector('[data-description-model]');if(descriptionModel)descriptionModel.textContent=data.social_description_model||'';
    const descriptionRefresh=card.querySelector('[data-description-refresh]');if(descriptionRefresh)descriptionRefresh.disabled=false;

    const accepted=new FormData();accepted.append('action','accept_outputs');accepted.append('user_id',userId);accepted.append('topic_id',card.dataset.topicCard);try{await send(accepted);}catch(fe){msg('محتوا وارد صف نهایی شد؛ ثبت امتیاز مدل ناموفق بود: '+fe.message,false);}
    if(card.dataset.queueStatus!=='final')setTimeout(()=>{card.classList.add('ops-card-leaving');setTimeout(()=>{card.dataset.queueStatus='final';finalList.appendChild(card);card.classList.remove('ops-card-leaving');refreshQueueCounts();},400);},1600);
   }
  }catch(error){showUploadResult(preview,'error');msg(error.message||'بارگذاری ناموفق بود.',false);}finally{input.disabled=false;input.value='';}
 }));
})();
</script>
