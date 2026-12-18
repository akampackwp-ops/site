(()=>{'use strict';
document.querySelectorAll('[data-open-dialog]').forEach(button=>button.addEventListener('click',()=>{const dialog=document.getElementById(button.dataset.openDialog);if(dialog?.showModal)dialog.showModal();}));
document.querySelectorAll('[data-close-dialog]').forEach(button=>button.addEventListener('click',()=>button.closest('dialog')?.close()));
document.querySelectorAll('.menu-dialog').forEach(dialog=>dialog.addEventListener('click',event=>{if(event.target===dialog)dialog.close();}));
const updateType=select=>{
 const form=select.closest('form');if(!form)return;
 const dynamic=select.value==='dynamic';
 const url=form.querySelector('[data-static-url]'),page=form.querySelector('[data-dynamic-page]');
 if(url){url.hidden=dynamic;const input=url.querySelector('input');if(input){input.disabled=dynamic;input.required=!dynamic;}}
 if(page){page.hidden=!dynamic;const input=page.querySelector('select');if(input){input.disabled=!dynamic;input.required=dynamic;}}
};
document.querySelectorAll('[data-link-type]').forEach(select=>{updateType(select);select.addEventListener('change',()=>updateType(select));});
const code=document.querySelector('[data-menu-html]'),preview=document.querySelector('[data-menu-html-preview]'),tabs=document.querySelectorAll('[data-menu-html-mode]');
if(code&&preview){
 code.hidden=true;preview.hidden=false;
 const render=()=>{preview.srcdoc='<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><style>body{font-family:Tahoma,Arial,sans-serif;padding:18px;color:#263b46}a{color:#246f70}</style><body contenteditable="true">'+code.value+'</body></html>';};
 render();code.addEventListener('input',render);preview.addEventListener('load',()=>{const doc=preview.contentDocument;if(doc?.body)doc.body.addEventListener('input',()=>{code.value=doc.body.innerHTML;});});
 tabs.forEach(tab=>tab.addEventListener('click',()=>{const visual=tab.dataset.menuHtmlMode==='visual';code.hidden=visual;preview.hidden=!visual;tabs.forEach(x=>x.setAttribute('aria-pressed',String(x===tab)));if(visual)render();}));
}
})();