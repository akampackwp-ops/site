<?php
declare(strict_types=1);

if (($currentUser['role'] ?? '') !== 'admin' || !$pdo instanceof PDO) {
    echo '<section class="panel"><p class="notice">دسترسی مجاز نیست.</p></section>';
    return;
}
$users = $pdo->query("SELECT u.id, COALESCE(NULLIF(bp.company_name,''),u.name) AS company_name,
    (SELECT site_topic FROM wp_publishing_settings w WHERE w.user_id=u.id AND w.site_topic<>'' ORDER BY updated_at DESC LIMIT 1) AS site_topic
    FROM users u LEFT JOIN business_profiles bp ON bp.user_id=u.id
    WHERE u.role='user' ORDER BY u.created_at DESC,u.id DESC")->fetchAll(PDO::FETCH_ASSOC);
$models = [
    'gpt-4.1',
    'o3',
    'gpt-5.6-luna',
    'gpt-6-luna',
    'gpt-4o-mini',
    'gpt-4.1-mini',
    'gpt-5-mini'
    ];

// رتبه واقعی هزینه در فهرست کامل مدل‌ها (شامل مدل‌های حذف‌شده از آزمایش)
// معیار: مجموع قیمت ورودی و خروجی هر یک میلیون توکن؛ رتبه مساوی برای هزینه‌های برابر
$allModelPrices = [
    'gpt-6-astra'=>[10,50], 'gpt-6.1-sol'=>[2,10], 'gpt-6.1-terra'=>[1,5],
    'gpt-6-luna'=>[0.10,0.50], 'gpt-6-sol'=>[2,10],
    'gpt-5.6-sol'=>[4,20], 'gpt-5.6-terra'=>[2,12], 'gpt-5.6-luna'=>[0.20,1.20],
    'gpt-5.5'=>[5,30], 'gpt-5.5-pro'=>[30,180],
    'gpt-5.4'=>[2.50,15], 'gpt-5.4-pro'=>[30,180],
    'gpt-5.4-mini'=>[0.75,4.50], 'gpt-5.4-nano'=>[0.20,1.25],
    'gpt-5.2'=>[1.75,14], 'gpt-5.2-pro'=>[21,168],
    'gpt-5.1'=>[1.25,10], 'gpt-5'=>[1.25,10],
    'gpt-5-mini'=>[0.25,2], 'gpt-5-nano'=>[0.05,0.40],
    'gpt-4.1'=>[2,8], 'gpt-4.1-mini'=>[0.40,1.60],
    'gpt-4o'=>[2.50,10], 'gpt-4o-mini'=>[0.15,0.60],
    'o3'=>[2,8], 'o3-pro'=>[20,80]
];
$modelCosts = [];
foreach ($allModelPrices as $name => $prices) {
    $modelCosts[$name] = $prices[0] + $prices[1];
}
$modelRanks = [];
foreach ($modelCosts as $name => $cost) {
    $modelRanks[$name] = 1 + count(array_filter($modelCosts, static fn(float $other): bool => $other > $cost));
}
usort($models, static function (string $a, string $b) use ($modelRanks): int {
    return ($modelRanks[$a] ?? PHP_INT_MAX) <=> ($modelRanks[$b] ?? PHP_INT_MAX);
});
?>
<section class="panel model-title-test-page" id="model-title-test-page">
    <div class="model-title-test-header">
        <div><h2>آزمایش تیتر مدل‌های هوش مصنوعی</h2></div>
        <div class="model-title-test-header-actions"><span class="model-title-test-count"><?= count($models) ?> مدل</span><button type="button" class="button button-secondary" id="model-title-test-reset">بازنشانی همه چیز</button></div>
    </div>
    <div class="model-title-test-controls">
        <label for="model-title-test-user">انتخاب کاربر</label>
        <select id="model-title-test-user" required>
            <option value="">انتخاب کسب‌وکار برای آزمایش</option>
            <?php foreach ($users as $user): ?>
                <option value="<?= (int)$user['id'] ?>"><?= e($user['company_name']) ?><?= trim((string)$user['site_topic']) !== '' ? ' — ' . e($user['site_topic']) : '' ?></option>
            <?php endforeach; ?>
        </select>

        <label class="model-title-test-consent"><input type="checkbox" id="model-title-test-consent"> هزینه ارسال درخواست به همه مدل‌ها را می‌پذیرم.</label>
        <div class="model-title-test-actions">
            <button type="button" class="button" id="model-title-test-all">آزمایش همه مدل‌ها</button>
            <button type="button" class="button button-secondary" id="model-title-test-retry-failed" disabled>تلاش دوباره ناموفق‌ها</button>
            <button type="button" class="button button-secondary" id="model-title-test-stop" disabled>توقف پس از مدل جاری</button>
        </div>
        <p class="model-title-test-progress" id="model-title-test-progress" role="status" aria-live="polite">آماده آزمایش؛ ابتدا یک کاربر انتخاب کن.</p>
    </div>
    <div class="model-title-test-grid" id="model-title-test-models">
        <?php foreach ($models as $model): ?>
            <article class="model-title-test-card" data-model="<?= e($model) ?>" data-rank="<?= (int)($modelRanks[$model] ?? 0) ?>">
                <div class="model-title-test-card-head"><div class="model-title-test-model-name"><strong dir="ltr"><?= e($model) ?></strong>&nbsp;&nbsp;<span class="model-title-test-cost-rank" title="رتبه هزینه بر اساس مجموع قیمت ورودی و خروجی هر یک میلیون توکن">رتبه <?= (int)($modelRanks[$model] ?? 0) ?></span></div><div class="model-title-test-card-tools"><span class="model-title-test-status">آماده</span><button type="button" class="model-title-test-dismiss" aria-label="حذف موقت این بخش" title="حذف موقت">×</button></div></div>
                <div class="model-title-test-body"><p class="model-title-test-placeholder">هنوز آزمایش نشده است.</p></div>
                <button type="button" class="button button-secondary model-title-test-single" data-run-model="<?= e($model) ?>">فقط همین مدل</button>
            </article>
        <?php endforeach; ?>
    </div>
    <div class="model-title-test-report">
        <button type="button" class="button" id="model-title-test-build-output">ساخت خروجی تیترها</button>
        <textarea id="model-title-test-output" rows="12" readonly placeholder="خروجی تیترهای مدل‌های باقی‌مانده اینجا نمایش داده می‌شود."></textarea>
    </div>
</section>
<script>
(function(){
    const page=document.getElementById('model-title-test-page');
    if(!page)return;
    const user=document.getElementById('model-title-test-user');
    const allButton=document.getElementById('model-title-test-all');
    const retryFailedButton=document.getElementById('model-title-test-retry-failed');
    const consent=document.getElementById('model-title-test-consent');
    const stopButton=document.getElementById('model-title-test-stop');
    const progress=document.getElementById('model-title-test-progress');
    const token=<?= json_encode(csrf_token()) ?>;
    const models=<?= json_encode($models, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) ?>;
    let stopped=false, running=false, controller=null, completed=0;
    const storageKey='model-title-test-state-v2';
    function saveState(){
        try{
            const state={
                user:user.value,
                consent:consent.checked,
                progress:progress.textContent,
                cards:[...page.querySelectorAll('.model-title-test-card')].map(card=>({
                    model:card.dataset.model,
                    hidden:card.hidden,
                    body:card.dataset.resultState ? JSON.parse(card.dataset.resultState) : null,
                    status:card.querySelector('.model-title-test-status').textContent,
                    statusState:[...card.querySelector('.model-title-test-status').classList].find(name=>['is-error','is-success','is-running'].includes(name))||'',
                }))
            };
            localStorage.setItem(storageKey,JSON.stringify(state));
        }catch(error){}
    }
    function restoreState(){
        try{
            const raw=localStorage.getItem(storageKey);
            if(!raw)return;
            const state=JSON.parse(raw);
            if(state.user!==undefined)user.value=state.user;
            consent.checked=!!state.consent;
            if(state.progress)progress.textContent=state.progress;
            (state.cards||[]).forEach(saved=>{
                const card=cardFor(saved.model);
                if(!card)return;
                card.hidden=!!saved.hidden;
                if(saved.body&&typeof saved.body==='object')renderStoredBody(card,saved.body);
                const status=card.querySelector('.model-title-test-status');
                status.textContent=typeof saved.status==='string'?saved.status.slice(0,120):'آماده';
                const allowedStates=['is-error','is-success','is-running'];
                status.className='model-title-test-status '+(allowedStates.includes(saved.statusState)?saved.statusState:'');
            });
        }catch(error){}
    }
    function cardFor(model){return page.querySelector('[data-model="'+CSS.escape(model)+'"]');}
    function hasFailedModels(){return !!page.querySelector('.model-title-test-status.is-error');}
    function syncActionButtons(){
        allButton.disabled=!consent.checked||running;
        retryFailedButton.disabled=!consent.checked||running||!hasFailedModels();
    }
    restoreState();
    syncActionButtons();
    page.addEventListener('input',saveState);
    page.addEventListener('change',saveState);
    page.addEventListener('click',()=>setTimeout(saveState,0));
    document.getElementById('model-title-test-reset').addEventListener('click',(event)=>{
        event.stopPropagation();
        if(!confirm('همه نتایج، امتیازها، نظرات و موارد حذف‌شده پاک شوند و صفحه به حالت اولیه برگردد؟'))return;
        stopped=true;
        if(controller)controller.abort();
        localStorage.removeItem(storageKey);
        location.reload();
    });
    function setStatus(card,label,state){const el=card.querySelector('.model-title-test-status');el.textContent=label;el.className='model-title-test-status '+(state||'');}
    function renderStoredBody(card,state){
        const body=card.querySelector('.model-title-test-body');
        body.replaceChildren();
        if(state.type==='error'&&typeof state.message==='string'){
            const message=document.createElement('p');
            message.className='model-title-test-error';
            message.textContent=state.message.slice(0,2000);
            body.appendChild(message);
            card.dataset.resultState=JSON.stringify({type:'error',message:message.textContent});
            return;
        }
        if(state.type!=='ideas'||!Array.isArray(state.ideas))return;
        const ideas=state.ideas.slice(0,20);
        ideas.forEach((idea,index)=>{
            if(!idea||typeof idea.article_title!=='string'||typeof idea.social_title!=='string')return;
            const wrapper=document.createElement('div');wrapper.className='model-title-test-idea';
            const number=document.createElement('div');number.className='model-title-test-idea-number';number.textContent='ایده '+(index+1);
            const article=document.createElement('div');article.className='model-title-test-output';
            const articleLabel=document.createElement('span');articleLabel.textContent='مقاله';
            const articleTitle=document.createElement('strong');articleTitle.textContent=idea.article_title.slice(0,1000);
            article.append(articleLabel,articleTitle);
            const social=document.createElement('div');social.className='model-title-test-output is-social';
            const socialLabel=document.createElement('span');socialLabel.textContent='سوشال';
            const socialTitle=document.createElement('strong');socialTitle.textContent=idea.social_title.slice(0,1000);
            social.append(socialLabel,socialTitle);
            wrapper.append(number,article,social);body.appendChild(wrapper);
        });
        card.dataset.resultState=JSON.stringify({type:'ideas',ideas:ideas.filter(idea=>idea&&typeof idea.article_title==='string'&&typeof idea.social_title==='string').map(idea=>({article_title:idea.article_title.slice(0,1000),social_title:idea.social_title.slice(0,1000)}))});
    }
    function renderResult(card,data){
        if(!data.success){
            renderStoredBody(card,{type:'error',message:String(data.message||'خطا در دریافت پاسخ')});
            setStatus(card,'ناموفق','is-error');return;
        }
        const ideas=Array.isArray(data.ideas)?data.ideas:[];
        renderStoredBody(card,{type:'ideas',ideas});
        setStatus(card,'موفق','is-success');
    }
    async function runModel(model,attempt=1,totalAttempts=1){
        const card=cardFor(model);
        setStatus(card,attempt>1?'تلاش مجدد '+(attempt-1)+' از '+(totalAttempts-1)+'…':'در حال اجرا…','is-running');
        card.dataset.resultState='';const loading=document.createElement('p');loading.className='model-title-test-placeholder';loading.textContent='در حال تحلیل اطلاعات کسب‌وکار و تولید تیترها…';card.querySelector('.model-title-test-body').replaceChildren(loading);
        const data=new FormData();data.append('csrf_token',token);data.append('user_id',user.value);data.append('model',model);
        controller=new AbortController();
        let success=false;
        try{
            const response=await fetch('modules/model-title-test/run.php',{method:'POST',body:data,credentials:'same-origin',cache:'no-store',signal:controller.signal});
            const result=await response.json();
            renderResult(card,result);success=!!(response.ok&&result.success);
        }catch(error){
            if(error.name==='AbortError'){setStatus(card,'متوقف شد','is-error');renderStoredBody(card,{type:'error',message:'درخواست متوقف شد.'});}
            else{renderResult(card,{success:false,message:error.message||'ارتباط با سرور ناموفق بود.'});}
        }finally{controller=null;completed++;saveState();}
        return success;
    }
    async function runList(list){
        if(running)return;
        list.forEach(model=>{const card=cardFor(model);if(card)card.hidden=false;});
        if(!user.value){progress.textContent='ابتدا کاربر موردنظر را انتخاب کن.';user.focus();return;}
        running=true;stopped=false;completed=0;allButton.disabled=true;retryFailedButton.disabled=true;stopButton.disabled=false;
        page.querySelectorAll('.model-title-test-single').forEach(button=>button.disabled=true);
        let failed=0;
        for(const model of list){
            if(stopped)break;
            progress.textContent='آزمایش '+model+' · '+(completed+1)+' از '+list.length;
            if(!await runModel(model))failed++;
        }
        running=false;stopButton.disabled=true;
        syncActionButtons();
        page.querySelectorAll('.model-title-test-single').forEach(button=>button.disabled=false);
        progress.textContent=stopped?'آزمایش متوقف شد؛ '+completed+' مدل بررسی شدند.':failed?'آزمایش پایان یافت؛ '+failed+' مدل ناموفق بودند. برای اجرای دوباره، از دکمه تلاش دوباره ناموفق‌ها استفاده کن.':'آزمایش پایان یافت؛ همه مدل‌ها با موفقیت پاسخ دادند.';
        saveState();
    }
    page.querySelectorAll('.model-title-test-dismiss').forEach(button=>button.addEventListener('click',()=>{const card=button.closest('.model-title-test-card');if(card){card.hidden=true;saveState();}}));
    document.getElementById('model-title-test-build-output').addEventListener('click',()=>{
        const visibleCards=[...page.querySelectorAll('.model-title-test-card:not([hidden])')];
        const selectedUser=user.options[user.selectedIndex]?.textContent.trim()||'انتخاب نشده';
        const lines=['گزارش ارزیابی مدل‌های تیتر','کاربر: '+selectedUser,'تاریخ: '+new Date().toLocaleString('fa-IR'),'تعداد مدل‌های باقی‌مانده: '+visibleCards.length,''];
        visibleCards.forEach((card,index)=>{
            const model=card.dataset.model;
            lines.push((index+1)+'. '+model);
            card.querySelectorAll('.model-title-test-idea').forEach((idea,ideaIndex)=>{
                const titleBlocks=idea.querySelectorAll('.model-title-test-output strong');
                const ideaName=idea.querySelector('.model-title-test-idea-number')?.textContent.trim()||('ایده '+(ideaIndex+1));
                lines.push('  '+ideaName);
                if(titleBlocks[0])lines.push('  مقاله: '+titleBlocks[0].textContent.trim());
                if(titleBlocks[1])lines.push('  سوشال: '+titleBlocks[1].textContent.trim());
            });
            lines.push('');
        });
        document.getElementById('model-title-test-output').value=lines.join('\n');
    });
    allButton.addEventListener('click',()=>{if(!consent.checked){progress.textContent='برای اجرای همه مدل‌ها، ابتدا تأیید هزینه را فعال کن.';return;}runList(models);});
    retryFailedButton.addEventListener('click',()=>{
        if(!consent.checked){progress.textContent='برای تلاش دوباره، ابتدا تأیید هزینه را فعال کن.';return;}
        const failedModels=[...page.querySelectorAll('.model-title-test-card')]
            .filter(card=>card.querySelector('.model-title-test-status')?.classList.contains('is-error'))
            .map(card=>card.dataset.model);
        if(failedModels.length)runList(failedModels);
    });
    consent.addEventListener('change',syncActionButtons);
    syncActionButtons();
    page.querySelectorAll('[data-run-model]').forEach(button=>button.addEventListener('click',()=>runList([button.dataset.runModel])));
    stopButton.addEventListener('click',()=>{stopped=true;stopButton.disabled=true;progress.textContent='درخواست جاری تکمیل می‌شود و سپس آزمایش متوقف خواهد شد.';});
;
})();
</script>
