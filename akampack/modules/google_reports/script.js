document.addEventListener('DOMContentLoaded',()=>{
  const tabs=[
    {button:document.getElementById('gr-tab-connections'),panel:document.getElementById('gr-connections-panel')},
    {button:document.getElementById('gr-tab-reports'),panel:document.getElementById('gr-reports-panel')}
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
  if(tabs.length){
    const requested=document.querySelector('.gr-tabs')?.dataset.activeTab;
    const initial=tabs.find(({button})=>button.id===(requested==='reports'?'gr-tab-reports':'gr-tab-connections'));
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
    oauthForm.addEventListener('click',event=>{
      const submitButton=event.target.closest('button[type="submit"],button:not([type])');
      if(!submitButton)return;
      event.preventDefault();
      showDiagnostic('اطلاعات در حال ارسال مستقیم به سرور است…');
      if(!oauthForm.reportValidity()){
        showDiagnostic('ارسال متوقف شد؛ یکی از فیلدهای ضروری را کامل یا اصلاح کنید.');
        return;
      }
      // Bypass unrelated admin-wide submit handlers that may cancel this form.
      // Native submit preserves the POST body and lets the server issue its OAuth redirect.
      HTMLFormElement.prototype.submit.call(oauthForm);
    },true);
    oauthForm.addEventListener('invalid',event=>{
      showDiagnostic('ارسال متوقف شد: فیلد «'+(event.target.labels?.[0]?.textContent?.trim()||event.target.name||'نامشخص')+'» را بررسی کنید.');
    },true);
    oauthForm.addEventListener('submit',()=>{
      showDiagnostic('فرم به سرور ارسال شد. اگر خطایی رخ دهد، پیام خطای دقیق در همین صفحه نمایش داده می‌شود.');
    });
  }

  document.querySelectorAll('.google-reports form').forEach(form=>{
    form.addEventListener('submit',()=>{
      // OAuth must perform a normal top-level POST followed by Google's redirect.
      if(form.querySelector('input[name="operation"][value="connect_google"]'))return;
      const button=form.querySelector('button[type="submit"],button:not([type])');
      if(!button||button.disabled)return;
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