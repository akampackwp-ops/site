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
document.querySelectorAll('.menu-appearance-form input[type=checkbox]').forEach(input=>input.addEventListener('change',()=>{if(!input.checked)return;const other=input.name==='overlay_enabled'?'sticky_enabled':'overlay_enabled';const peer=input.form?.querySelector('input[type=checkbox][name="'+other+'"]');if(peer)peer.checked=false;}));
const code=document.querySelector('[data-menu-html]'),preview=document.querySelector('[data-menu-html-preview]'),tabs=document.querySelectorAll('[data-menu-html-mode]');
if(code&&preview){
 code.hidden=true;preview.hidden=false;
 const render=()=>{
  const base=preview.dataset.themeBase||'/theme/',style=preview.dataset.themeStyle||'',rtl=preview.dataset.themeRtl||'',publicCss=preview.dataset.themePublic||'';
   preview.srcdoc=window.CMSVisualPreview.document({base,styles:[style,rtl,publicCss],head:'<style>html,body{width:100%;min-height:100%;margin:0;padding:0}body{overflow-x:hidden}[data-menu-content]{display:block;width:100%;max-width:none;margin:0;padding:0;box-sizing:border-box}[data-menu-content][contenteditable=true]:focus{outline:2px solid #76aaa5;outline-offset:-2px}</style>',body:'<nav class="public-nav" data-menu-content contenteditable="true">'+code.value+'</nav>'});
 };
 const form=code.closest('form');
 form?.addEventListener('submit',()=>{const html=window.CMSVisualPreview.readEditable(preview,'[data-menu-content]');if(html!==null)code.value=html;});
 render();
 code.addEventListener('input',()=>{if(!code.hidden)render();});
  window.CMSVisualPreview.bindEditable(preview,'[data-menu-content]',html=>{code.value=html;});
 tabs.forEach(tab=>tab.addEventListener('click',()=>{const visual=tab.dataset.menuHtmlMode==='visual';code.hidden=visual;preview.hidden=!visual;tabs.forEach(x=>x.setAttribute('aria-pressed',String(x===tab)));if(visual)render();}));
}
})();