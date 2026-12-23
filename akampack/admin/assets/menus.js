(()=>{'use strict';
document.querySelectorAll('[data-open-dialog]').forEach(button=>button.addEventListener('click',()=>{const dialog=document.getElementById(button.dataset.openDialog);if(dialog?.showModal)dialog.showModal();}));
document.querySelectorAll('[data-close-dialog]').forEach(button=>button.addEventListener('click',()=>button.closest('dialog')?.close()));
document.querySelectorAll('.menu-dialog').forEach(dialog=>dialog.addEventListener('click',event=>{if(event.target===dialog)dialog.close();}));
const form=document.getElementById('menu-html-form');
const htmlField=form?.querySelector('[data-menu-html]');
const source=form?.querySelector('[name="source_json"]');
const appearanceInputs=document.querySelectorAll('.menu-display-controls input[type="checkbox"]');
appearanceInputs.forEach(input=>input.addEventListener('change',()=>{
 if(!input.checked)return;
 const otherName=input.name==='overlay_enabled'?'sticky_enabled':'overlay_enabled';
 const other=document.querySelector('.menu-display-controls input[type="checkbox"][name="'+otherName+'"]');
 if(other)other.checked=false;
}));

const serialize=event=>{
 if(!form||!htmlField||!source||!window.CMSVisualPreview?.renderStructuredSection)return;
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
form?.addEventListener('submit',serialize);
})();