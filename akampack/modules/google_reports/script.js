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
    toggle.setAttribute('aria-label',reveal?'مخفی کردن Client Secret':'نمایش Client Secret');
    toggle.title=reveal?'مخفی کردن Secret':'نمایش Secret';
  });

  document.querySelectorAll('.google-reports form').forEach(form=>{
    form.addEventListener('submit',()=>{
      const button=form.querySelector('button[type="submit"],button:not([type])');
      if(!button||button.disabled)return;
      button.dataset.originalText=button.textContent;
      button.textContent='در حال انجام…';
      button.disabled=true;
    });
  });
});