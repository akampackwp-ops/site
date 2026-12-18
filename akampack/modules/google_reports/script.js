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