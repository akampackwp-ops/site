    </main>
<script src="assets/js/fa-localize.js?v=1" defer></script>
<script src="assets/js/app.js" defer></script>
<script>
(function(){
  const icons={
    image:'<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg>',
    users:'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M20 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
    settings:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg>',
    document:'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6M8 13h8M8 17h8"/></svg>',
    form:'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 4H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2h-2"/><rect x="9" y="2" width="6" height="4" rx="1"/><path d="M8 11h8M8 15h8M8 19h5"/></svg>',
    history:'<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2M3 12a9 9 0 0 1 2.6-6.4L3 3"/></svg>',
    link:'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.1 0l3-3A5 5 0 0 0 13 2.9l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.1 0l-3 3A5 5 0 0 0 11 21.1l1.7-1.7"/></svg>',
    book:'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2Z"/><path d="M8 7h8M8 11h8"/></svg>',
    workflow:'<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><path d="M10 6.5h3a2 2 0 0 1 2 2V14M17.5 10v4"/></svg>',
    search:'<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg>',
    chart:'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3v18h18"/><path d="m7 14 4-4 3 3 6-7"/></svg>'
  };
  function iconFor(title){
    const t=title.toLowerCase();
    if(/تصویر|عکس|گرافیک|سبک/.test(t))return 'image';
    if(/کاربر|عضو|مدیریت کاربران/.test(t))return 'users';
    if(/تنظیمات تولید و انتشار مقاله|تولید و انتشار مقاله|تنظیمات مقاله|فرم مقاله/.test(t))return 'form';
    if(/مقاله|تولید|انتشار|محتوا|وردپرس/.test(t))return 'document';
    if(/تنظیمات|پروفایل|پیکربندی/.test(t))return 'settings';
    if(/تاریخچه|سوابق|انتشارها/.test(t))return 'history';
    if(/اتصال|شبکه اجتماعی|اینستاگرام|تلگرام|پیام‌رسان/.test(t))return 'link';
    if(/دانش متنی|دانش|راهنما|دستورالعمل/.test(t))return 'book';
    if(/عملیات|فرآیند|گردش کار/.test(t))return 'workflow';
    if(/کشف|فرصت|جستجو|کلمات کلیدی/.test(t))return 'search';
    if(/گزارش|آمار|عملکرد/.test(t))return 'chart';
    return 'settings';
  }
  document.querySelectorAll('.panel h2').forEach(function(heading){
    if(heading.closest('.image-style-intro'))return;
    if(heading.querySelector('.page-title-icon'))return;
    const title=heading.textContent.trim();
    if(!title)return;
    const holder=document.createElement('span');
    holder.className='page-title-icon';
    holder.setAttribute('aria-hidden','true');
    holder.innerHTML=icons[iconFor(title)];
    heading.insertBefore(holder,heading.firstChild);
    heading.classList.add('has-page-title-icon');
  });
})();
</script>

<div id="app-dialog-root" class="app-dialog-root" hidden>
  <div class="app-dialog-backdrop" data-app-dialog-cancel></div>
  <section class="app-dialog-card" role="dialog" aria-modal="true" aria-labelledby="app-dialog-title" aria-describedby="app-dialog-message">
    <div class="app-dialog-icon" aria-hidden="true">!</div>
    <h2 id="app-dialog-title">تأیید عملیات</h2>
    <p id="app-dialog-message"></p>
    <div class="app-dialog-actions">
      <button type="button" class="app-dialog-cancel" data-app-dialog-cancel>انصراف</button>
      <button type="button" class="app-dialog-confirm" id="app-dialog-confirm">تأیید</button>
    </div>
  </section>
</div>
<div id="app-toast-region" class="app-toast-region" role="status" aria-live="polite"></div>
<script>
(function(){
  const root=document.getElementById('app-dialog-root');
  const message=document.getElementById('app-dialog-message');
  const confirmButton=document.getElementById('app-dialog-confirm');
  const cancelButtons=root.querySelectorAll('[data-app-dialog-cancel]');
  let settle=null;
  function closeDialog(result){
    if(!root.hidden){root.hidden=true;document.body.classList.remove('app-dialog-open');}
    if(settle){const done=settle;settle=null;done(result);}
  }
  window.appConfirm=function(text,options){
    if(settle)closeDialog(false);
    const settings=options||{};
    document.getElementById('app-dialog-title').textContent=settings.title||'تأیید عملیات';
    message.textContent=String(text||'آیا از انجام این عملیات مطمئن هستید؟');
    confirmButton.textContent=settings.confirmText||'تأیید';
    root.hidden=false;document.body.classList.add('app-dialog-open');
    return new Promise(resolve=>{
      settle=resolve;
      confirmButton.focus();
    });
  };
  cancelButtons.forEach(button=>button.addEventListener('click',()=>closeDialog(false)));
  confirmButton.addEventListener('click',()=>closeDialog(true));
  document.addEventListener('keydown',event=>{
    if(root.hidden)return;
    if(event.key==='Escape'){event.preventDefault();closeDialog(false);}
    if(event.key==='Enter'&&event.target!==confirmButton){event.preventDefault();closeDialog(true);}
  });
  document.addEventListener('submit',async event=>{
    const form=event.target;
    if(!(form instanceof HTMLFormElement)||!form.hasAttribute('data-app-confirm'))return;
    if(form.dataset.appConfirmBypass==='1'){delete form.dataset.appConfirmBypass;return;}
    event.preventDefault();
    const submitter=event.submitter;
    const accepted=await window.appConfirm(form.dataset.appConfirm);
    if(!accepted)return;
    form.dataset.appConfirmBypass='1';
    if(typeof form.requestSubmit==='function')form.requestSubmit(submitter||undefined);
    else form.submit();
  },true);
  window.appAlert=function(text){
    const region=document.getElementById('app-toast-region');
    const toast=document.createElement('div');
    toast.className='app-toast';
    toast.textContent=String(text||'');
    region.appendChild(toast);
    requestAnimationFrame(()=>toast.classList.add('is-visible'));
    setTimeout(()=>{toast.classList.remove('is-visible');setTimeout(()=>toast.remove(),220);},5000);
  };
  window.alert=window.appAlert;
})();
</script>

</body>
</html>
