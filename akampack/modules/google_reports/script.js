document.addEventListener('DOMContentLoaded',()=>{
  const tabs=[
    {button:document.getElementById('gr-tab-archive'),panel:document.getElementById('gr-archive-panel')},
    {button:document.getElementById('gr-tab-reports'),panel:document.getElementById('gr-reports-panel')},
    {button:document.getElementById('gr-tab-settings'),panel:document.getElementById('gr-settings-panel')}
  ].filter(item=>item.button&&item.panel);
  const activateTab=(activeButton)=>{
    tabs.forEach(({button,panel})=>{
      const active=button===activeButton;
      button.classList.toggle('is-active',active);
      button.setAttribute('aria-selected',active?'true':'false');
      panel.hidden=!active;
    });
  };
  tabs.forEach(({button})=>button.addEventListener('click',()=>activateTab(button)));

  // Report details are rendered for a selected report or a one-time
  // post-action result. Move them, never clone them, out of the archive panel.
  const reportsPanel=document.getElementById('gr-reports-panel');
  const archivePanel=document.getElementById('gr-archive-panel');
  const progressCard=reportsPanel?.querySelector('.gr-progress-card');
  const requestedTab=document.querySelector('.gr-tabs')?.dataset.activeTab||'archive';
  if(requestedTab==='reports'&&reportsPanel&&archivePanel&&progressCard){
    const detailNodes=archivePanel.querySelectorAll('.gr-archive-detail-head,.gr-report-period,.gr-report-section,.gr-analysis-pending,.gr-warning,.gr-snapshot');
    if(detailNodes.length){
      const inlineReport=document.createElement('div');
      inlineReport.className='gr-latest-report-inline';
      detailNodes.forEach(source=>inlineReport.appendChild(source));
      progressCard.insertAdjacentElement('afterend',inlineReport);
    }
  }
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

  const manualJob=document.querySelector('.gr-manual-job');
  if(manualJob){
    const endpoint=manualJob.dataset.jobStatusUrl||'';
    const message=manualJob.querySelector('.gr-job-message');
    const percent=manualJob.querySelector('.gr-job-percent');
    const bar=manualJob.querySelector('.gr-job-progress');
    const track=manualJob.querySelector('[role="progressbar"]');
    const startedAt=Date.now();
    let delay=2500;
    let failures=0;
    const terminal=new Set(['completed','failed']);
    const poll=async()=>{
      if(Date.now()-startedAt>15*60*1000){
        if(message)message.textContent='برای جلوگیری از درخواست‌های بی‌پایان، به‌روزرسانی خودکار متوقف شد. صفحه را برای مشاهده وضعیت تازه بازخوانی کنید.';
        return;
      }
      try{
        const runUrl=manualJob.dataset.jobRunUrl||'';
        const jobId=manualJob.dataset.jobId||'';
        const csrf=manualJob.dataset.csrf||'';
        if(runUrl&&jobId&&csrf){
          const runResponse=await fetch(runUrl,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8',Accept:'application/json'},body:new URLSearchParams({operation:'run_manual_job',job_id:jobId,csrf})});
          if(!runResponse.ok){
            const detail=(await runResponse.text()).replace(/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/g,' ').replace(/\\s+/g,' ').trim().slice(0,320);
            if(message)message.textContent='اجرای پردازشگر انجام نشد (HTTP '+runResponse.status+'). '+(detail||'پاسخ سرور خالی بود.');
            return;
          }
          const runData=await runResponse.json();
          if(runData&&typeof runData==='object'){
            const runValue=Math.max(0,Math.min(100,Number(runData.progress)||0));
            if(message)message.textContent=String(runData.message||'پردازشگر اجرا شد؛ وضعیت در حال بررسی است.');
            if(percent)percent.textContent=new Intl.NumberFormat('fa-IR').format(runValue)+'٪';
            if(bar)bar.style.width=runValue+'%';
            if(track)track.setAttribute('aria-valuenow',String(runValue));
            manualJob.dataset.jobStatus=String(runData.status||'');
            if(terminal.has(runData.status))return;
          }
        }
        const response=await fetch(endpoint,{method:'GET',credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
        if(!response.ok)throw new Error('status unavailable');
        const data=await response.json();
        failures=0;
        const value=Math.max(0,Math.min(100,Number(data.progress)||0));
        if(message)message.textContent=String(data.message||'وضعیت پردازش');
        if(percent)percent.textContent=new Intl.NumberFormat('fa-IR').format(value)+'٪';
        if(bar)bar.style.width=value+'%';
        if(track)track.setAttribute('aria-valuenow',String(value));
        manualJob.dataset.jobStatus=String(data.status||'');
        if(terminal.has(data.status))return;
      }catch(error){
        failures++;
        if(failures>=5){
          if(message)message.textContent='دریافت وضعیت از سرور ممکن نشد. صفحه را بازخوانی کنید تا وضعیت آخر نمایش داده شود.';
          return;
        }
      }
      delay=Math.min(8000,Math.round(delay*1.25));
      window.setTimeout(poll,delay);
    };
    if(endpoint)window.setTimeout(poll,1200);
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
    // Do not cancel the click or call form.submit() from a click handler.
    // Let the browser perform its normal, user-initiated POST navigation.
    // Stop competing submit listeners without cancelling the browser default.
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
      // OAuth must perform a normal top-level POST followed by Google's redirect.
      if(form.querySelector('input[name="operation"][value="connect_google"]'))return;
      const button=event.submitter instanceof HTMLButtonElement
        ? event.submitter
        : form.querySelector('button[type="submit"],button:not([type])');
      if(!button||button.disabled)return;
      // Disabled submit buttons are omitted from the POST payload. Preserve
      // name/value (notably the schedule switch's enabled=0/1) before disabling.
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

  window.addEventListener('pageshow',()=>{
    document.querySelectorAll('.google-reports button[data-original-text]').forEach(button=>{
      button.textContent=button.dataset.originalText;
      button.disabled=false;
      delete button.dataset.originalText;
    });
  });
});