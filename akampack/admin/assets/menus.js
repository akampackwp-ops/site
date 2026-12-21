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
  const template=preview.dataset.menuTemplate||'classic';
  const overlay=preview.dataset.menuOverlay==='1',sticky=preview.dataset.menuSticky==='1';
  const fallback=preview.dataset.menuDefaultHtml||'';
  const html=code.value.trim()?code.value:fallback;
  const headerClass=overlay?' menu-overlay':(sticky?' menu-sticky':'');
  const body='<header class="public-header'+headerClass+'"><a class="public-brand" href="#">نام سایت</a><nav class="public-nav nav-template-'+template+'" data-menu-content contenteditable="true">'+html+'</nav></header><main><section class="public-intro"><span>پیش‌نمایش</span><h1>سکشن بعدی</h1><p>محتوای صفحه زیر منو</p></section></main>';
  preview.srcdoc=window.CMSVisualPreview.document({base,styles:[style,rtl,publicCss],head:'<style>html,body{width:100%;min-height:100%;margin:0;padding:0}body{overflow-x:hidden}.public-header.menu-overlay{position:absolute;inset:0 0 auto;z-index:10;background:transparent;color:#fff}.public-header.menu-overlay .public-brand,.public-header.menu-overlay .public-nav a{color:#fff}.public-header.menu-sticky{position:sticky;top:0;z-index:10}[data-menu-content]{display:block;width:100%;max-width:none;margin:0;padding:0;box-sizing:border-box}[data-menu-content][contenteditable=true]:focus{outline:2px solid #76aaa5;outline-offset:-2px}</style>',body});
 };
 const form=code.closest('form');
 form?.addEventListener('submit',()=>{const html=window.CMSVisualPreview.readEditable(preview,'[data-menu-content]');if(html!==null)code.value=html;});
 render();
 const appearance=document.querySelector('.menu-appearance-form');
 appearance?.querySelector('[name="template_key"]')?.addEventListener('change',()=>{preview.dataset.menuTemplate=appearance.querySelector('[name="template_key"]').value;render();});
 appearance?.querySelectorAll('input[type="checkbox"]').forEach(input=>input.addEventListener('change',()=>{preview.dataset.menuOverlay=appearance.querySelector('[name="overlay_enabled"][type="checkbox"]').checked?'1':'0';preview.dataset.menuSticky=appearance.querySelector('[name="sticky_enabled"][type="checkbox"]').checked?'1':'0';render();}));
 code.addEventListener('input',()=>{if(!code.hidden)render();});
  window.CMSVisualPreview.bindEditable(preview,'[data-menu-content]',html=>{code.value=html;});
 tabs.forEach(tab=>tab.addEventListener('click',()=>{const visual=tab.dataset.menuHtmlMode==='visual';code.hidden=visual;preview.hidden=!visual;tabs.forEach(x=>x.setAttribute('aria-pressed',String(x===tab)));if(visual)render();}));
}
})();