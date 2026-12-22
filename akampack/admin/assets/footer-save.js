(()=>{'use strict';
const form=document.getElementById('footer-form');
if(!form)return;
let pending=false;
form.addEventListener('submit',async event=>{
 if(pending)return;
 const submitter=event.submitter||document.querySelector('[form="footer-form"][type="submit"]');
 const button=submitter instanceof HTMLButtonElement?submitter:document.querySelector('[form="footer-form"][data-save-indicator]');
 if(!button)return;
 event.preventDefault();
 pending=true;
 button.disabled=true;
 window.cmsAdminSaveState?.(button,'saving');
 try{
  const data=new FormData(form);
  if(submitter?.name)data.set(submitter.name,submitter.value);
  const response=await fetch(form.action||window.location.href,{
   method:'POST',
   body:data,
   credentials:'same-origin',
   headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest'}
  });
  let result;
  try{result=await response.json();}catch{throw new Error('پاسخ سرور قابل پردازش نیست.');}
  if(!response.ok||!result||result.ok!==true)throw new Error(result?.message||'ذخیره فوتر انجام نشد.');
  window.cmsAdminSaveState?.(button,'success');
 }catch(error){
  const message=error instanceof Error?error.message:'ارتباط با سرور برقرار نشد.';
  window.cmsAdminSaveState?.(button,'error',message);
 }finally{
  pending=false;
  button.disabled=false;
 }
});
})();