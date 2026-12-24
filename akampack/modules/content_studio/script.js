(() => {
 'use strict';
 document.addEventListener('click',async(event)=>{
  const button=event.target.closest('[data-cs-copy-prompt]');
  if(!button)return;
  const panel=button.closest('.cs-prompt-panel');
  const field=panel&&panel.querySelector('[data-cs-prompt-text]');
  const status=panel&&panel.querySelector('[data-cs-copy-status]');
  if(!field)return;
  try{
   if(navigator.clipboard&&window.isSecureContext)await navigator.clipboard.writeText(field.value);
   else{field.focus();field.select();if(!document.execCommand('copy'))throw new Error('copy failed');}
   if(status)status.textContent='پرامپت کپی شد.';
  }catch(error){
   field.focus();field.select();
   if(status)status.textContent='کپی خودکار ممکن نشد؛ متن انتخاب شده است، Ctrl+C را بزنید.';
  }
 });
 document.addEventListener('submit',(event)=>{
  const form=event.target;
  if(!(form instanceof HTMLFormElement)||!form.classList.contains('cs-image-form'))return;
  const input=form.querySelector('input[type="file"]');
  if(!input||!input.files||input.files.length!==1){event.preventDefault();window.alert('برای این جایگاه دقیقاً یک تصویر انتخاب کنید.');return;}
  if(!['image/jpeg','image/png','image/webp'].includes(input.files[0].type)){event.preventDefault();window.alert('فرمت مجاز تصویر فقط JPG، PNG یا WebP است.');}
 });
 document.querySelectorAll('.content-studio input[type="file"]').forEach((input)=>{
  input.addEventListener('change',()=>{
   const file=input.files&&input.files[0];if(!file)return;
   const label=input.closest('label');if(!label)return;
   let hint=label.querySelector('[data-file-name]');
   if(!hint){hint=document.createElement('small');hint.dataset.fileName='1';label.appendChild(hint);}
   hint.textContent=file.name;
  });
 });
 document.querySelectorAll('form[data-cs-auto-image-upload]').forEach((form)=>{
  const input=form.querySelector('input[type="file"]');
  const zone=form.querySelector('.cs-image-dropzone');
  const status=form.querySelector('[data-cs-image-status]');
  if(!input||!zone)return;
  const upload=()=>{
   const file=input.files&&input.files[0];if(!file)return;
   if(!['image/jpeg','image/png','image/webp'].includes(file.type)){
    if(status)status.textContent='فرمت مجاز تصویر فقط JPG، PNG یا WebP است.';
    input.value='';return;
   }
   if(file.size<1||file.size>10*1024*1024){
    if(status)status.textContent='حجم تصویر باید بیشتر از صفر و حداکثر ۱۰ مگابایت باشد.';
    input.value='';return;
   }
   if(form.dataset.uploading==='1')return;
   form.dataset.uploading='1';zone.classList.add('is-uploading');
   if(status)status.textContent='در حال ذخیره تصویر…';
   if(typeof form.requestSubmit==='function')form.requestSubmit();else form.submit();
  };
  input.addEventListener('change',upload);
  zone.addEventListener('keydown',(event)=>{
   if(event.target!==zone||!['Enter',' '].includes(event.key))return;
   event.preventDefault();input.click();
  });
  ['dragenter','dragover'].forEach((name)=>zone.addEventListener(name,(event)=>{
   event.preventDefault();event.stopPropagation();zone.classList.add('is-dragover');
  }));
  ['dragleave','dragend'].forEach((name)=>zone.addEventListener(name,(event)=>{
   event.preventDefault();event.stopPropagation();zone.classList.remove('is-dragover');
  }));
  zone.addEventListener('drop',(event)=>{
   event.preventDefault();event.stopPropagation();zone.classList.remove('is-dragover');
   const dropped=event.dataTransfer&&event.dataTransfer.files;
   if(!dropped||dropped.length!==1){if(status)status.textContent='لطفاً فقط یک تصویر را هم‌زمان رها کنید.';return;}
   if(typeof DataTransfer==='undefined'){if(status)status.textContent='مرورگر امکان دریافت مستقیم فایل را فراهم نکرد؛ روی کادر کلیک و فایل را انتخاب کنید.';return;}
   const transfer=new DataTransfer();transfer.items.add(dropped[0]);input.files=transfer.files;
   input.dispatchEvent(new Event('change',{bubbles:true}));
  });
 });
 document.addEventListener('input',(event)=>{
  if(!(event.target instanceof HTMLInputElement)||!event.target.matches('[data-cs-search]'))return;
  filterArticles();
 });
 document.addEventListener('change',(event)=>{
  if(!(event.target instanceof HTMLSelectElement)||!event.target.matches('[data-cs-filter]'))return;
  filterArticles();
 });
 function filterArticles(){
  const search=document.querySelector('[data-cs-search]');
  const filter=document.querySelector('[data-cs-filter]');
  const query=(search?.value||'').trim().toLocaleLowerCase();
  const mode=filter?.value||'active';
  document.querySelectorAll('.cs-article').forEach((card)=>{
   const text=(card.textContent||'').toLocaleLowerCase();
   const rating=card.dataset.rating||'unrated';
   const archived=card.dataset.archived==='1';
   const matchText=!query||text.includes(query);
   const matchMode=mode==='all'||(mode==='active'?!archived:(mode==='archived'?archived:(!archived&&rating===mode)));
   card.hidden=!(matchText&&matchMode);
  });
 }
 document.addEventListener('input',(event)=>{
  if(!(event.target instanceof HTMLInputElement)||!event.target.matches('[data-cs-times]'))return;
  const times=Array.from(new Set((event.target.value||'').split(/[,;\s]+/).map(value=>value.trim()).filter(Boolean)));
  const counter=document.querySelector('[data-cs-count]');
  if(counter)counter.textContent=String(times.length);
 });
 filterArticles();

})();
