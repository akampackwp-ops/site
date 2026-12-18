(()=>{'use strict';
document.querySelectorAll('[data-open-dialog]').forEach(button=>button.addEventListener('click',()=>{const dialog=document.getElementById(button.dataset.openDialog);if(dialog?.showModal)dialog.showModal();}));
document.querySelectorAll('[data-close-dialog]').forEach(button=>button.addEventListener('click',()=>button.closest('dialog')?.close()));
document.querySelectorAll('.menu-dialog').forEach(dialog=>dialog.addEventListener('click',event=>{if(event.target===dialog)dialog.close();}));
const updateType=select=>{
 const form=select.closest('form');if(!form)return;
 const dynamic=select.value==='dynamic',url=form.querySelector('[data-static-url]'),page=form.querySelector('[data-dynamic-page]');
 if(url){url.hidden=dynamic;const input=url.querySelector('input');if(input){input.disabled=dynamic;input.required=!dynamic;}}
 if(page){page.hidden=!dynamic;const input=page.querySelector('select');if(input){input.disabled=!dynamic;input.required=dynamic;}}
};
document.querySelectorAll('[data-link-type]').forEach(select=>{updateType(select);select.addEventListener('change',()=>updateType(select));});
const code=document.querySelector('[data-menu-html]'),preview=document.querySelector('[data-menu-html-preview]'),tabs=document.querySelectorAll('[data-menu-html-mode]');
if(code&&preview){
 code.hidden=true;preview.hidden=false;
 const render=()=>{
  const base=preview.dataset.themeBase||'/theme/',style=preview.dataset.themeStyle||'',rtl=preview.dataset.themeRtl||'',publicCss=preview.dataset.themePublic||'';
  preview.srcdoc='<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><base href="'+base+'">'+(style?'<link rel="stylesheet" href="'+style+'">':'')+(rtl?'<link rel="stylesheet" href="'+rtl+'">':'')+(publicCss?'<link rel="stylesheet" href="'+publicCss+'">':'')+'<style>body{margin:0;padding:18px} [data-menu-content][contenteditable=true]:focus{outline:2px solid #76aaa5}</style></head><body><nav class="public-nav" data-menu-content contenteditable="true">'+code.value+'</nav></body></html>';
 };
 render();
 code.addEventListener('input',()=>{if(!code.hidden)render();});
 preview.addEventListener('load',()=>{const region=preview.contentDocument?.querySelector('[data-menu-content]');if(region)region.addEventListener('input',()=>{code.value=region.innerHTML;});});
 tabs.forEach(tab=>tab.addEventListener('click',()=>{const visual=tab.dataset.menuHtmlMode==='visual';code.hidden=visual;preview.hidden=!visual;tabs.forEach(x=>x.setAttribute('aria-pressed',String(x===tab)));if(visual)render();}));
}
})();