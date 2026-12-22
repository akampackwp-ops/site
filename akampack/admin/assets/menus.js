(()=>{'use strict';
document.querySelectorAll('[data-open-dialog]').forEach(button=>button.addEventListener('click',()=>{const dialog=document.getElementById(button.dataset.openDialog);if(dialog?.showModal)dialog.showModal();}));
document.querySelectorAll('[data-close-dialog]').forEach(button=>button.addEventListener('click',()=>button.closest('dialog')?.close()));
document.querySelectorAll('.menu-dialog').forEach(dialog=>dialog.addEventListener('click',event=>{if(event.target===dialog)dialog.close();}));
const form=document.getElementById('menu-html-form');
const htmlField=form?.querySelector('[data-menu-html]');
const source=form?.querySelector('[name="source_json"]');
const templateSelect=document.querySelector('[data-menu-template]');
const templateValue=form?.querySelector('[data-menu-template-value]');
const appearanceInputs=document.querySelectorAll('.menu-display-options input[type="checkbox"]');
appearanceInputs.forEach(input=>input.addEventListener('change',()=>{if(!input.checked)return;const peerName=input.name==='overlay_enabled'?'sticky_enabled':'overlay_enabled';const peer=Array.from(appearanceInputs).find(item=>item.type==='checkbox'&&item.name===peerName);if(peer)peer.checked=false;}));
templateSelect?.addEventListener('change',()=>{
 const option=templateSelect.selectedOptions[0],html=option?.dataset.templateHtml;
 if(typeof html!=='string'||!html)return;
 const current=source?.value||'';
 let hasContent=false;
 try{const parsed=JSON.parse(current);hasContent=Array.isArray(parsed.sections)&&parsed.sections.some(section=>typeof section?.html==='string'&&section.html.trim()!=='');}catch(_){}
 if(hasContent&&!window.confirm('با انتخاب این قالب، سکشن فعلی جایگزین می‌شود. ادامه می‌دهید؟')){templateSelect.value=templateValue?.value||'classic';return;}
 if(!source||!htmlField)return;
 source.value=JSON.stringify({sections:[{type:'html',html}]},null,2);
 htmlField.value=html;
 source.dispatchEvent(new Event('change',{bubbles:true}));
 if(templateValue)templateValue.value=templateSelect.value;
});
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
  if(templateValue&&templateSelect)templateValue.value=templateSelect.value;
 }catch(error){event?.preventDefault?.();window.alert(error instanceof Error?error.message:'ذخیره HTML منو انجام نشد.');}
};
form?.addEventListener('submit',serialize);
})();