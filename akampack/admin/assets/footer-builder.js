(()=>{'use strict';
const page=document.body,form=document.getElementById('footer-form'),source=document.getElementById('footer-html'),frame=document.querySelector('[data-footer-preview]');
if(!form||!source||!frame)return;
const modes=document.querySelectorAll('[data-mode]');
const render=()=>{
 const doc=frame.contentDocument;
 if(!doc)return;
 doc.open();
 doc.write('<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0;padding:24px;font-family:Tahoma,Arial,sans-serif;color:#263b46}body:empty:before{content:"فوتر خالی است؛ کد HTML را وارد کنید یا در همین پیش‌نمایش محتوا بسازید.";display:block;color:#809099;text-align:center;padding:70px 12px}a{color:#276e70} [contenteditable=true]:focus{outline:2px solid #76aaa5;outline-offset:3px}</style></head><body contenteditable="true">'+source.value+'</body></html>');
 doc.close();
 doc.body.addEventListener('input',()=>{source.value=doc.body.innerHTML;});
};
const setMode=mode=>{
 page.classList.toggle('is-code',mode==='code');
 modes.forEach(button=>button.setAttribute('aria-pressed',String(button.dataset.mode===mode)));
 if(mode==='visual')render();
};
modes.forEach(button=>button.addEventListener('click',()=>setMode(button.dataset.mode)));
source.addEventListener('input',()=>{if(!page.classList.contains('is-code'))render();});
frame.addEventListener('load',()=>render());
render();
form.addEventListener('submit',()=>{if(!page.classList.contains('is-code')){const doc=frame.contentDocument;if(doc?.body)source.value=doc.body.innerHTML;}});
})();