(()=>{'use strict';
const form=document.querySelector('form[data-ajax-save]');
if(!form)return;
let saving=false;
const getButton=submitter=>submitter instanceof HTMLButtonElement?submitter:null;
const indicatorFor=button=>{
 if(!button)return null;
 button.classList.add('save-indicator-button');
 let indicator=button.querySelector('.save-indicator');
 if(!indicator){
  indicator=document.createElement('span');
  indicator.className='save-indicator';
  indicator.setAttribute('role','status');
  indicator.setAttribute('aria-live','polite');
  indicator.setAttribute('aria-hidden','true');
  button.append(indicator);
 }
 return indicator;
};
const setState=(button,state,message='')=>{
 const indicator=indicatorFor(button);
 if(!indicator)return;
 indicator.dataset.state=state;
 indicator.setAttribute('aria-label',message||({saving:'در حال ذخیره',success:'ذخیره شد',error:'ذخیره ناموفق'}[state]||''));
 button.title=message||({saving:'در حال ذخیره',success:'ذخیره شد',error:'ذخیره ناموفق'}[state]||'');
};
const readError=html=>{
 try{
  const parsed=new DOMParser().parseFromString(html,'text/html');
  const alert=parsed.querySelector('[role="alert"],.notice:not(.ok),.footer-message.error');
  return alert?.textContent?.trim()||'';
 }catch(_){return '';}
};
const syncReturnedFields=(html,url)=>{
 try{
  const parsed=new DOMParser().parseFromString(html,'text/html');
  ['public_id','expected_hash','menu_id'].forEach(name=>{
   const returned=parsed.querySelector('[name="'+name+'"]');
   const current=form.elements.namedItem(name);
   if(returned&&current&&'value'in current)current.value=returned.value;
  });
  const returnedTitle=parsed.querySelector('.page-intro-copy h1');
  const currentTitle=document.querySelector('.page-intro-copy h1');
  if(returnedTitle&&currentTitle&&form.closest('.menu-builder-page'))currentTitle.textContent=returnedTitle.textContent;
  if(url&&new URL(url,location.href).origin===location.origin)history.replaceState({},'',url);
 }catch(_){}
};
form.addEventListener('submit',async event=>{
 if(event.defaultPrevented||saving)return;
 const button=getButton(event.submitter);
 if(!button)return;
 event.preventDefault();
 saving=true;
 const previousDisabled=button.disabled;
 button.disabled=true;
 button.setAttribute('aria-busy','true');
 setState(button,'saving');
 try{
  const body=new FormData(form,button);
  const response=await fetch(form.action||location.href,{
   method:(form.method||'POST').toUpperCase(),
   body,
   credentials:'same-origin',
   redirect:'follow',
   headers:{'X-Requested-With':'XMLHttpRequest','Accept':'text/html,application/xhtml+xml'}
  });
  const html=await response.text();
  if(!response.ok){
   const detail=readError(html);
   throw new Error(detail||'ذخیره انجام نشد. دوباره تلاش کنید.');
  }
  const serverError=readError(html);
  if(serverError)throw new Error(serverError);
  const returnedDocument=new DOMParser().parseFromString(html,'text/html');
  if(!returnedDocument.querySelector('form[data-ajax-save]'))throw new Error('پاسخ معتبر از پنل دریافت نشد؛ ممکن است نشست شما پایان یافته باشد.');
  syncReturnedFields(html,response.url);
  setState(button,'success','ذخیره با موفقیت انجام شد');
  form.dispatchEvent(new CustomEvent('cms:save-success',{bubbles:true}));
 }catch(error){
  const message=error instanceof TypeError?'ارتباط با سرور برقرار نشد؛ اتصال اینترنت را بررسی کنید.':(error instanceof Error&&error.message?error.message:'ذخیره انجام نشد؛ دوباره تلاش کنید.');
  setState(button,'error',message);
 }finally{
  saving=false;
  button.disabled=previousDisabled;
  button.removeAttribute('aria-busy');
 }
});
})();