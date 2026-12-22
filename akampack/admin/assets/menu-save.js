(()=>{'use strict';
const form=document.getElementById('menu-html-form');
const button=document.querySelector('[form="menu-html-form"][data-save-indicator]');
if(!form||!button)return;
let pending=false;
form.addEventListener('submit',async event=>{
 if(pending)return;
 event.preventDefault();
 pending=true;
 button.disabled=true;
 window.cmsAdminSaveState?.(button,'saving');
 try{
  const data=new FormData(form);
  const requestUrl=form.getAttribute('action')||window.location.href;
  const response=await fetch(requestUrl,{
   method:'POST',
   body:data,
   credentials:'same-origin',
   headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest'}
  });
  const responseText=await response.text();
  let result;
  try{result=JSON.parse(responseText);}catch{
   const excerpt=responseText.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ').trim().slice(0,220);
   throw new Error('پاسخ سرور JSON نیست (HTTP '+response.status+') | درخواست: '+requestUrl+' | پاسخ نهایی: '+response.url+' | تغییرمسیر: '+(response.redirected?'بله':'خیر')+(excerpt?': '+excerpt:''));
  }
  if(!response.ok||!result||result.ok!==true)throw new Error(result?.message||'ذخیره منو انجام نشد.');
  if(Number.isInteger(result.menu_id)&&result.menu_id>0){
   const idField=form.querySelector('[name="menu_id"]');
   if(idField)idField.value=String(result.menu_id);
  }
  if(typeof result.redirect==='string'){
   const nextUrl=new URL(result.redirect,window.location.href);
   window.history.replaceState({},'',nextUrl.pathname+nextUrl.search);
  }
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