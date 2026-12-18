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
})();
