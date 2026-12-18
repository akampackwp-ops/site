(() => {
 'use strict';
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
  const times=Array.from(new Set((event.target.value||'').split(/[,;\\s]+/).map(value=>value.trim()).filter(Boolean)));
  const counter=document.querySelector('[data-cs-count]');
  if(counter)counter.textContent=String(times.length);
 });
 filterArticles();

})();
