(()=>{'use strict';
const form=document.getElementById('footer-form');
const htmlField=form?.querySelector('[data-footer-html]');
const builder=form?.querySelector('[data-content-builder]');
const source=form?.querySelector('[name="source_json"]');
const menuSelect=document.querySelector('[form="footer-form"][name="footer_menu_slug"]')||form?.querySelector('[name="footer_menu_slug"]');
if(!form||!htmlField||!builder||!source)return;
const updateMenuPreview=()=>{
 const menuHtml=menuSelect?.selectedOptions?.[0]?.dataset.previewHtml||'';
 builder.dataset.previewTail=menuHtml?'<div class="public-footer-nav">'+menuHtml+'</div>':'';
 builder.dispatchEvent(new Event('builder:preview-tail-change'));
};
const serialize=event=>{
 if(!window.CMSVisualPreview?.renderStructuredSection)return;
 try{
  const data=JSON.parse(source.value||'{}');
  if(!Array.isArray(data.sections))throw new Error('ساختار سکشن‌های فوتر معتبر نیست.');
  let primaryHeading=false;
  htmlField.value='<div data-cms-builder="1">'+data.sections.map(section=>{
   if(section?.type==='html')return typeof section.html==='string'?section.html:'';
   const hasHeading=typeof section?.heading==='string'&&section.heading.trim()!=='';
   const html=window.CMSVisualPreview.renderStructuredSection(section,hasHeading&&!primaryHeading);
   if(hasHeading)primaryHeading=true;
   return html;
  }) .filter(Boolean).join('\n')+'</div>';
 }catch(error){event?.preventDefault?.();window.alert(error instanceof Error?error.message:'ذخیره HTML فوتر انجام نشد.');}
};
menuSelect?.addEventListener('change',updateMenuPreview);
form.addEventListener('submit',serialize);
updateMenuPreview();
})();