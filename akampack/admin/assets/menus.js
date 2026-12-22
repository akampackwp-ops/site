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
const form=document.getElementById('menu-html-form'),htmlField=form?.querySelector('[name="custom_html"]'),source=form?.querySelector('[name="source_json"]');
const serialize=event=>{
 if(!form||!htmlField||!source||!window.CMSVisualPreview)return;
 try{
  const data=JSON.parse(source.value||'{}');
  if(!Array.isArray(data.sections))throw new Error('ساختار سکشن‌های منو معتبر نیست.');
  let primaryHeading=false;
  htmlField.value='<div data-cms-builder="1">'+data.sections.map(section=>{
   if(section?.type==='html')return typeof section.html==='string'?section.html:'';
   const hasHeading=typeof section?.heading==='string'&&section.heading.trim()!=='';
   const html=window.CMSVisualPreview.renderStructuredSection(section,hasHeading&&!primaryHeading);
   if(hasHeading)primaryHeading=true;
   return html;
  }).filter(Boolean).join('\n')+'</div>';
 }catch(error){event?.preventDefault?.();window.alert(error instanceof Error?error.message:'ذخیره HTML منو انجام نشد.');}
};
form?.addEventListener('submit',event=>{serialize(event);});
})();
const menuPicker=document.querySelector('.menu-select-tool select');
menuPicker?.addEventListener('change',()=>menuPicker.form?.requestSubmit());
