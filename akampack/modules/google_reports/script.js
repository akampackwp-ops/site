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

  // Keep the latest report visible below the collection controls while
  // retaining the original copy in the archive panel.
  const reportsPanel=document.getElementById('gr-reports-panel');
  const archivePanel=document.getElementById('gr-archive-panel');
  const progressCard=reportsPanel?.querySelector('.gr-progress-card');
  if(reportsPanel&&archivePanel&&progressCard){
    const detailNodes=archivePanel.querySelectorAll('.gr-report-period,.gr-report-section,.gr-analysis-pending,.gr-warning,.gr-snapshot');
    if(detailNodes.length){
      const inlineReport=document.createElement('div');
      inlineReport.className='gr-latest-report-inline';
      detailNodes.forEach(source=>{
        const copy=source.cloneNode(true);
        copy.removeAttribute('id');
        copy.querySelectorAll('[id]').forEach(node=>node.removeAttribute('id'));
        inlineReport.appendChild(copy);
      });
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
    form.addEventListener('submit',()=>{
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