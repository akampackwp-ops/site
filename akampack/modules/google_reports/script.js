document.addEventListener('DOMContentLoaded',()=>{
  const tabs=[
    {button:document.getElementById('gr-tab-archive'),panel:document.getElementById('gr-archive-panel')},
    {button:document.getElementById('gr-tab-settings'),panel:document.getElementById('gr-settings-panel')}
  ].filter(item=>item.button&&item.panel);
  const activateTab=activeButton=>{
    tabs.forEach(({button,panel})=>{
      const active=button===activeButton;
      button.classList.toggle('is-active',active);
      button.setAttribute('aria-selected',active?'true':'false');
      panel.hidden=!active;
    });
  };
  tabs.forEach(({button})=>button.addEventListener('click',()=>activateTab(button)));
  if(tabs.length){
    const requested=document.querySelector('.gr-tabs')?.dataset.activeTab||'archive';
    const initial=tabs.find(({button})=>button.id===('gr-tab-'+requested));
    activateTab((initial||tabs[0]).button);
  }

  document.addEventListener('click',event=>{
    const toggle=event.target.closest('[data-secret-target]');
    if(!toggle)return;
    const input=document.getElementById(toggle.dataset.secretTarget);
    if(!input)return;
    const reveal=input.type==='password';
    input.type=reveal?'text':'password';
    const label=input.name==='github_token'?'توکن دسترسی':input.name==='oauth_client_id'?'Client ID':'Client Secret';
    toggle.setAttribute('aria-label',(reveal?'مخفی کردن ':'نمایش ')+label);
    toggle.title=(reveal?'مخفی کردن ':'نمایش ')+label;
  });

  const runButton=document.getElementById('gr-run-report');
  if(runButton){
    const indicator=runButton.querySelector('.gr-run-report-indicator');
    const setState=state=>{
      // Archive refresh replaces the button node; always update the live button.
      const currentButton=document.getElementById('gr-run-report')||runButton;
      const currentIndicator=currentButton.querySelector('.gr-run-report-indicator');
      currentButton.classList.remove('is-loading','is-complete','is-error');
      if(state)currentButton.classList.add(state);
      currentButton.disabled=state==='is-loading';
      if(currentIndicator)currentIndicator.textContent=state==='is-complete'?'✓':state==='is-error'?'!':'';
      if(state==='is-error')currentButton.title='گزارش‌گیری ناموفق بود؛ برای تلاش دوباره کلیک کنید.';
      else currentButton.removeAttribute('title');
    };
    const pause=ms=>new Promise(resolve=>window.setTimeout(resolve,ms));
    const refreshArchive=async()=>{
      const response=await fetch(runButton.dataset.archiveUrl||window.location.href,{credentials:'same-origin',cache:'no-store',headers:{Accept:'text/html'}});
      if(!response.ok)throw new Error('archive refresh failed');
      const parsed=new DOMParser().parseFromString(await response.text(),'text/html');
      const updated=parsed.querySelector('.gr-archive-list-card');
      const current=document.querySelector('.gr-archive-list-card');
      if(updated&&current)current.replaceWith(updated);
      else throw new Error('archive content missing');
    };
    const runJob=async jobId=>{
      const runUrl=runButton.dataset.runUrl||'';
      const csrf=runButton.dataset.csrf||'';
      const deadline=Date.now()+15*60*1000;
      let delay=1400;
      while(Date.now()<deadline){
        let status;
        try{
          const response=await fetch(runUrl,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8',Accept:'application/json'},body:new URLSearchParams({operation:'run_manual_job',job_id:jobId,csrf})});
          if(!response.ok)throw new Error('job runner unavailable');
          status=await response.json();
        }catch(runError){
          const statusUrl=runUrl+(runUrl.includes('?')?'&':'?')+'job_status='+encodeURIComponent(jobId);
          const response=await fetch(statusUrl,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
          if(!response.ok)throw runError;
          status=await response.json();
        }
        if(status.status==='completed')return status;
        if(status.status==='failed')throw new Error('job failed');
        await pause(delay);
        delay=Math.min(5000,Math.round(delay*1.35));
      }
      throw new Error('job timeout');
    };
    runButton.addEventListener('click',async()=>{
      if(runButton.disabled)return;
      setState('is-loading');
      try{
        const response=await fetch(runButton.dataset.runUrl||'',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8',Accept:'application/json'},body:new URLSearchParams({action:'collect_and_send',csrf:runButton.dataset.csrf||''})});
        const payload=await response.json();
        if(!response.ok||!payload.ok||typeof payload.job_id!=='string')throw new Error(payload.message||'request failed');
        const completed=await runJob(payload.job_id);
        if(!completed.snapshot_id)throw new Error('completed snapshot missing');
        // Refresh first: replacing the archive also replaces its button.
        for(let attempt=0;attempt<5;attempt++){
          try{await refreshArchive();break;}catch(refreshError){if(attempt===4)break;await pause(900);}
        }
        setState('is-complete');
      }catch(error){
        setState('is-error');
      }
    });
  }

  const oauthForm=document.querySelector('.google-reports form input[name="operation"][value="connect_google"]')?.form;
  if(oauthForm){
    let diagnostic=oauthForm.querySelector('.gr-oauth-diagnostic');
    if(!diagnostic){
      diagnostic=document.createElement('p');
      diagnostic.className='gr-oauth-diagnostic';
      diagnostic.setAttribute('role','status');
      diagnostic.setAttribute('aria-live','polite');
      diagnostic.hidden=true;
      oauthForm.querySelector('.gr-actions')?.prepend(diagnostic);
    }
    const showDiagnostic=message=>{
      if(!diagnostic)return;
      diagnostic.textContent=message;
      diagnostic.hidden=false;
    };
    document.addEventListener('submit',event=>{
      if(event.target!==oauthForm)return;
      showDiagnostic('درخواست اتصال در حال ارسال به سرور است…');
      event.stopImmediatePropagation();
    },true);
    oauthForm.addEventListener('invalid',event=>{
      showDiagnostic('ارسال متوقف شد: فیلد «'+(event.target.labels?.[0]?.textContent?.trim()||event.target.name||'نامشخص')+'» را بررسی کنید.');
    },true);
  }

  document.addEventListener('click',event=>{
    const button=event.target.closest('.gr-expand-rows');
    if(!button)return;
    const wrap=button.closest('.gr-expandable-table');
    if(!wrap)return;
    const open=button.getAttribute('aria-expanded')==='true';
    wrap.querySelectorAll('[data-expand-row]').forEach(row=>{row.hidden=open;});
    button.setAttribute('aria-expanded',open?'false':'true');
    button.textContent=open?'+':'−';
    button.title=open?'نمایش ردیف‌های بیشتر':'بستن ردیف‌های اضافی';
  });

  document.querySelectorAll('.google-reports form').forEach(form=>{
    form.addEventListener('submit',event=>{
      if(form.querySelector('input[name="operation"][value="connect_google"]'))return;
      const button=event.submitter instanceof HTMLButtonElement
        ? event.submitter
        : form.querySelector('button[type="submit"],button:not([type])');
      if(!button||button.disabled)return;
      if(button.name){
        const submitted=document.createElement('input');
        submitted.type='hidden';
        submitted.name=button.name;
        submitted.value=button.value;
        form.appendChild(submitted);
      }
      button.dataset.originalText=button.textContent;
      button.textContent='در حال انجام…';
      button.disabled=true;
    });
  });

  const scheduleToggle=document.querySelector('[data-schedule-toggle]');
  const scheduleEnabled=document.getElementById('gr-schedule-enabled');
  if(scheduleToggle&&scheduleEnabled){
    scheduleToggle.addEventListener('click',()=>{
      const enabled=scheduleEnabled.value!=='1';
      scheduleEnabled.value=enabled?'1':'0';
      scheduleToggle.classList.toggle('is-on',enabled);
      scheduleToggle.classList.toggle('is-off',!enabled);
      scheduleToggle.setAttribute('aria-checked',enabled?'true':'false');
      scheduleToggle.setAttribute('aria-label',enabled?'خاموش کردن گزارش اتوماتیک':'روشن کردن گزارش اتوماتیک');
      const label=scheduleToggle.querySelector('b');
      if(label)label.textContent=enabled?'روشن':'خاموش';
    });
  }

  const translationForm=document.getElementById('gr-translation-form');
  const translationRows=document.getElementById('gr-translation-rows');
  const translationPayload=document.getElementById('gr-translation-pairs');
  const translationStatus=document.getElementById('gr-translation-status');
  const translationImportFile=document.getElementById('gr-translation-import-file');
      function createTranslationRow(source='',target=''){
        const row=document.createElement('div');
        row.className='gr-translation-row';
        const sourceCell=document.createElement('div');
        sourceCell.className='gr-translation-cell gr-translation-source';
        sourceCell.contentEditable='true';
        sourceCell.setAttribute('role','textbox');
        sourceCell.setAttribute('aria-label','عبارت لاتین');
        sourceCell.setAttribute('dir','ltr');
        sourceCell.setAttribute('spellcheck','false');
        sourceCell.dataset.translationSide='source';
        sourceCell.textContent=source;
        const targetCell=document.createElement('div');
        targetCell.className='gr-translation-cell gr-translation-target';
        targetCell.contentEditable='true';
        targetCell.setAttribute('role','textbox');
        targetCell.setAttribute('aria-label','معادل فارسی');
        targetCell.setAttribute('dir','rtl');
        targetCell.dataset.translationSide='target';
        targetCell.textContent=target;
        const remove=document.createElement('button');
        remove.type='button';
        remove.className='gr-translation-remove';
        remove.setAttribute('aria-label','حذف این ردیف');
        remove.title='حذف ردیف';
        remove.textContent='×';
        row.append(sourceCell,targetCell,remove);
        return row;
      }
  if(translationImportFile&&translationRows){
    const parseCsv=text=>{
      const rows=[];let row=[],field='',quoted=false;
      for(let i=0;i<text.length;i++){
        const char=text[i];
        if(quoted){
          if(char==='"'&&text[i+1]==='"'){field+='"';i++;}
          else if(char==='"')quoted=false;
          else field+=char;
        }else if(char==='"'&&field==='')quoted=true;
        else if(char===','){row.push(field);field='';}
        else if(char==='\n'||char==='\r'){
          if(char==='\r'&&text[i+1]==='\n')i++;
          row.push(field);field='';
          if(row.some(value=>value.trim()!==''))rows.push(row);
          row=[];
        }else field+=char;
      }
      if(quoted)throw new Error('ساختار نقل‌قول در فایل CSV ناقص است.');
      row.push(field);
      if(row.some(value=>value.trim()!==''))rows.push(row);
      return rows;
    };
    translationImportFile.addEventListener('change',async()=>{
      const file=translationImportFile.files?.[0];
      if(!file)return;
      try{
        if(file.size>2*1024*1024)throw new Error('حجم فایل باید کمتر از ۲ مگابایت باشد.');
        const content=(await file.text()).replace(/^\uFEFF/,'');
        const records=parseCsv(content);
        if(!records.length)throw new Error('فایل خالی است.');
        const header=records[0].map(value=>value.trim().toLowerCase());
        const hasHeader=header[0]==='source'&&header[1]==='target';
        const data=hasHeader?records.slice(1):records;
        if(!data.length)throw new Error('هیچ ردیف ترجمه‌ای در فایل وجود ندارد.');
        const normalizeSource=value=>value.replace(/\s+/g,' ').trim().toLocaleLowerCase();
        const existing=new Set();
        translationRows.querySelectorAll('.gr-translation-row').forEach(row=>{
          const source=row.querySelector('[data-translation-side="source"]')?.textContent.trim()||'';
          if(source)existing.add(normalizeSource(source));
        });
        let imported=0,skipped=0;
        data.forEach((columns,index)=>{
          const source=(columns[0]||'').trim();
          const target=(columns[1]||'').trim();
          if(!source&&!target)return;
          if(!source||!target)throw new Error('ستون اول یا دوم در ردیف '+(index+(hasHeader?2:1))+' خالی است.');
          if(columns.length>2&&columns.slice(2).some(value=>value.trim()!==''))throw new Error('فایل باید دقیقاً دو ستون داشته باشد؛ ردیف '+(index+(hasHeader?2:1))+' را بررسی کنید.');
          const key=normalizeSource(source);
          if(existing.has(key)){skipped++;return;}
          const row=createTranslationRow(source,target);
          const first=translationRows.querySelector('.gr-translation-row');
          if(first&&first.querySelector('[data-translation-side="source"]')?.textContent.trim()===''&&first.querySelector('[data-translation-side="target"]')?.textContent.trim()===''){
            first.replaceWith(row);
          }else translationRows.append(row);
          existing.add(key);
          imported++;
        });
        if(!imported&&skipped===0)throw new Error('ردیف قابل‌درون‌ریزی پیدا نشد.');
        if(translationStatus)translationStatus.textContent=imported+' واژه جدید اضافه شد؛ '+skipped+' مورد تکراری نادیده گرفته شد. برای ثبت دائمی، روی «ذخیره واژه‌نامه» بزنید.';
      }catch(error){
        if(translationStatus)translationStatus.textContent=error instanceof Error?error.message:'خواندن فایل ناموفق بود.';
      }finally{translationImportFile.value='';}
    });
  }
  if(translationForm&&translationRows&&translationPayload){
    translationRows.addEventListener('keydown',event=>{
      const cell=event.target.closest('[data-translation-side]');
      if(!cell)return;
      if(event.key==='Enter'){
        event.preventDefault();
        const next=createTranslationRow();
        cell.closest('.gr-translation-row').after(next);
        next.querySelector('[data-translation-side="'+cell.dataset.translationSide+'"]')?.focus();
      }else if(event.key==='Tab'){
        event.preventDefault();
        const row=cell.closest('.gr-translation-row');
        if(event.shiftKey){
          if(cell.dataset.translationSide==='target')row.querySelector('[data-translation-side="source"]')?.focus();
          else row.previousElementSibling?.querySelector('[data-translation-side="target"]')?.focus();
        }else if(cell.dataset.translationSide==='source'){
          row.querySelector('[data-translation-side="target"]')?.focus();
        }else{
          let next=row.nextElementSibling;
          if(!next){next=createTranslationRow();row.after(next);}
          next.querySelector('[data-translation-side="source"]')?.focus();
        }
      }else if(event.key==='Backspace'&&cell.textContent.trim()===''&&translationRows.children.length>1){
        const row=cell.closest('.gr-translation-row');
        const previous=row.previousElementSibling||row.nextElementSibling;
        row.remove();
        previous?.querySelector('[data-translation-side="'+cell.dataset.translationSide+'"]')?.focus();
        event.preventDefault();
      }
    });
    translationRows.addEventListener('paste',event=>{
      const cell=event.target.closest('[data-translation-side]');
      if(!cell)return;
      event.preventDefault();
      const plain=event.clipboardData?.getData('text/plain')||'';
      document.execCommand('insertText',false,plain.replace(/[\r\n]+/g,' '));
    });
    translationRows.addEventListener('click',event=>{
      const remove=event.target.closest('.gr-translation-remove');
      if(!remove)return;
      const row=remove.closest('.gr-translation-row');
      const focusTarget=row?.nextElementSibling||row?.previousElementSibling;
      if(translationRows.children.length>1)row?.remove();
      else row?.querySelectorAll('[data-translation-side]').forEach(cell=>{cell.textContent='';});
      focusTarget?.querySelector('[data-translation-side="source"]')?.focus();
    });
    translationForm.addEventListener('submit',event=>{
      const pairs=Array.from(translationRows.querySelectorAll('.gr-translation-row')).map(row=>({
        source:row.querySelector('[data-translation-side="source"]')?.textContent.trim()||'',
        target:row.querySelector('[data-translation-side="target"]')?.textContent.trim()||''
      }));
      const incomplete=pairs.findIndex(pair=>(pair.source==='')!==(pair.target===''));
      if(incomplete!==-1){
        event.preventDefault();
        if(translationStatus)translationStatus.textContent='در هر ردیف، هر دو ستون را کامل کنید یا هر دو را خالی بگذارید.';
        const row=translationRows.querySelectorAll('.gr-translation-row')[incomplete];
        row?.querySelector(pairFocusSide(row))?.focus();
        return;
      }
      translationPayload.value=JSON.stringify(pairs);
      if(translationStatus)translationStatus.textContent='در حال ذخیره واژه‌نامه…';
    });
  }
  function pairFocusSide(row){
    const source=row?.querySelector('[data-translation-side="source"]');
    return source&&source.textContent.trim()===''?'[data-translation-side="source"]':'[data-translation-side="target"]';
  }

  window.addEventListener('pageshow',()=>{
    document.querySelectorAll('.google-reports button[data-original-text]').forEach(button=>{
      button.textContent=button.dataset.originalText;
      button.disabled=false;
      delete button.dataset.originalText;
    });
  });
});
