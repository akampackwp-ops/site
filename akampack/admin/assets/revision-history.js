(()=>{'use strict';
const trigger=document.querySelector('[data-revision-history]');
if(!trigger)return;
const form=document.querySelector('main form[data-ajax-save],#menu-html-form,#footer-form');
if(!form)return;
const type=trigger.dataset.revisionType||'';
const keyField=type==='menu'?'menu_id':'public_id';
let key=type==='footer'?'site':(form.querySelector('[name="'+keyField+'"]')?.value||'');
const csrf=form.querySelector('[name="csrf"]')?.value||'';
const endpoint=trigger.dataset.revisionUrl;
if(!type||!endpoint||!csrf){trigger.disabled=true;trigger.title='تاریخچه در دسترس نیست';return;}
if(!key){trigger.disabled=true;trigger.title='ابتدا محتوا را ذخیره کنید';}
document.addEventListener('cms:content-saved',event=>{if(type==='page'||type==='article'){key=event.detail?.publicId||key;trigger.disabled=!key;trigger.title=key?'تاریخچه تغییرات':'ابتدا محتوا را ذخیره کنید';}});
const host=document.createElement('span');host.className='page-tool editor-tool-panel-host';trigger.parentNode.insertBefore(host,trigger);host.append(trigger);
const panel=document.createElement('section');panel.className='page-tool-popover revision-history-panel';panel.hidden=true;
const heading=document.createElement('h2');heading.textContent='تاریخچه تغییرات';
const status=document.createElement('p');status.className='revision-history-status';status.setAttribute('role','status');
const list=document.createElement('div');list.className='revision-history-list';
panel.append(heading,status,list);host.append(panel);
const positionPanel=()=>{if(panel.hidden)return;const rect=trigger.getBoundingClientRect();const width=Math.min(390,window.innerWidth-28);panel.classList.add('is-toolbar-positioned');panel.style.width=width+'px';panel.style.left=Math.max(14,Math.min(window.innerWidth-width-14,rect.left+rect.width/2-width/2))+'px';panel.style.top=(rect.bottom+10)+'px';panel.style.setProperty('--popover-arrow-left',Math.max(12,Math.min(width-12,rect.left+rect.width/2-parseFloat(panel.style.left)))+'px');};
const dateLabel=value=>{const date=new Date(value);if(Number.isNaN(date.getTime()))return value;return new Intl.DateTimeFormat('fa-IR',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Tehran'}).format(date);};
const load=async()=>{status.textContent='در حال دریافت تاریخچه…';list.replaceChildren();try{const url=new URL(endpoint,window.location.href);url.searchParams.set('type',type);url.searchParams.set('key',key);const response=await fetch(url,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});const data=await response.json();if(!response.ok||data.ok!==true)throw new Error(data.message||'دریافت تاریخچه ناموفق بود.');if(!Array.isArray(data.items)||data.items.length===0){status.textContent='هنوز نسخه قبلی ذخیره‌شده‌ای وجود ندارد.';return;}status.textContent='حداکثر چهار نسخه قبلی نگهداری می‌شود.';data.items.forEach(item=>{const row=document.createElement('article');row.className='revision-history-item';const details=document.createElement('div');const title=document.createElement('strong');title.textContent=item.title||'نسخه ذخیره‌شده';const time=document.createElement('time');time.textContent=dateLabel(item.created_at);details.append(title,time);const restore=document.createElement('button');restore.type='button';restore.textContent='بازگردانی';restore.addEventListener('click',async()=>{if(!window.confirm('نسخه انتخاب‌شده جایگزین محتوای فعلی شود؟ نسخه فعلی نیز برای بازگشت دوباره نگهداری می‌شود.'))return;restore.disabled=true;status.textContent='در حال بازگردانی نسخه…';try{const body=new URLSearchParams({csrf,type,key,revision_id:item.revision_id});const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8','Accept':'application/json'},body});const result=await response.json();if(!response.ok||result.ok!==true)throw new Error(result.message||'بازگردانی انجام نشد.');window.location.reload();}catch(error){status.textContent=error instanceof Error?error.message:'بازگردانی انجام نشد.';restore.disabled=false;}});row.append(details,restore);list.append(row);});}catch(error){status.textContent=error instanceof Error?error.message:'تاریخچه بارگذاری نشد.';}};
trigger.addEventListener('click',()=>{if(type!=='footer')key=form.querySelector('[name="'+keyField+'"]')?.value||key;const opening=panel.hidden;document.querySelectorAll('.editor-tool-panel-host > [class$="-panel"]:not([hidden])').forEach(openPanel=>{openPanel.hidden=true;openPanel.classList.remove('is-toolbar-positioned');});panel.hidden=!opening;if(!panel.hidden){positionPanel();if(!key){status.textContent='ابتدا محتوا را ذخیره کنید.';return;}load();}});
window.addEventListener('resize',positionPanel);window.addEventListener('scroll',positionPanel,true);
document.addEventListener('click',event=>{if(!host.contains(event.target)){panel.hidden=true;panel.classList.remove('is-toolbar-positioned');}});
})();