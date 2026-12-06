document.addEventListener('DOMContentLoaded',()=>{
 const modal=document.querySelector('[data-modal]');
 const openers=document.querySelectorAll('[data-open-booking]');
 const close=()=>{modal.hidden=true;document.body.style.overflow=''};
 const open=()=>{modal.hidden=false;document.body.style.overflow='hidden';modal.querySelector('input[name="name"]').focus()};
 openers.forEach(b=>b.addEventListener('click',open));
 modal.querySelectorAll('[data-close-booking]').forEach(b=>b.addEventListener('click',close));
 document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!modal.hidden)close()});
 const form=modal.querySelector('form');
 form.addEventListener('submit',async e=>{
  e.preventDefault();const status=form.querySelector('[data-status]'),submit=form.querySelector('button[type="submit"]');
  status.textContent='در حال ارسال درخواست…';submit.disabled=true;
  try{const payload=Object.fromEntries(new FormData(form).entries());const response=await fetch('api/booking.php',{method:'POST',headers:{'Accept':'application/json','Content-Type':'application/json'},body:JSON.stringify(payload)});
   if(!response.ok)throw new Error('ارسال درخواست انجام نشد. لطفاً با مطب تماس بگیرید.');
   const result=await response.json();if(result.success===false)throw new Error(result.message||'ثبت درخواست انجام نشد.');
   status.textContent=result.message||'درخواست شما ارسال شد؛ برای هماهنگی نهایی با شما تماس گرفته می‌شود.';form.reset();
  }catch(err){status.textContent=err.message||'ارتباط برقرار نشد؛ لطفاً تلفنی تماس بگیرید.'}
  finally{submit.disabled=false}
 });
});

document.addEventListener('DOMContentLoaded',()=>{document.querySelector('[data-scroll-booking]')?.addEventListener('click',()=>document.querySelector('#booking')?.scrollIntoView({behavior:'smooth',block:'center'}))});

document.addEventListener('DOMContentLoaded',()=>{
 const button=document.querySelector('.head-menu');
 const panel=document.querySelector('.head-nav');
 const close=panel?.querySelector('.mobile-nav-close');
 if(!button||!panel)return;
 const setOpen=value=>{
  panel.classList.toggle('is-open',value);
  button.classList.toggle('is-open',value);
  document.body.classList.toggle('menu-open',value);
 };
 button.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();setOpen(!panel.classList.contains('is-open'))});
 close?.addEventListener('click',()=>setOpen(false));
 panel.querySelectorAll('a').forEach(link=>link.addEventListener('click',()=>setOpen(false)));
 document.addEventListener('keydown',event=>{if(event.key==='Escape')setOpen(false)});
 window.addEventListener('resize',()=>{if(window.innerWidth>760)setOpen(false)});
});

/* Improve menu accessibility */
document.addEventListener('DOMContentLoaded',()=>{
 const menu=document.querySelector('.head-menu');
 const panel=document.querySelector('.head-nav');
 if(!menu||!panel)return;
 const closeButton=panel.querySelector('.mobile-nav-close');
 const closeMenu=()=>{
  panel.classList.remove('is-open');
  menu.setAttribute('aria-expanded','false');
  menu.setAttribute('aria-label','باز کردن منو');
  document.body.classList.remove('menu-open');
 };
 panel.querySelectorAll('a').forEach(link=>link.addEventListener('click',closeMenu));
 closeButton?.addEventListener('click',closeMenu);
 document.addEventListener('click',event=>{
  if(panel.classList.contains('is-open')&&!panel.contains(event.target)&&!menu.contains(event.target))closeMenu();
 });
});
