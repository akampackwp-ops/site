(()=>{'use strict';
const form=document.getElementById('footer-form');
const htmlField=form?.querySelector('[data-footer-html]');
const builder=form?.querySelector('[data-content-builder]');
const frame=builder?.querySelector('[data-unified-preview-frame]');
const menuSelect=form?.querySelector('[name="footer_menu_slug"]');
if(!form||!htmlField||!builder||!frame)return;
const updateMenuPreview=()=>{
 const menuHtml=menuSelect?.selectedOptions?.[0]?.dataset.previewHtml||'';
 builder.dataset.previewTail=menuHtml?'<div class="public-footer-nav">'+menuHtml+'</div>':'';
 builder.dispatchEvent(new Event('builder:preview-tail-change'));
};
const serialize=()=>{
 if(!frame.contentDocument||!window.CMSVisualPreview?.serializeSection)return;
 const doc=frame.contentDocument;
 const keys=[...new Set(Array.from(doc.querySelectorAll('[data-section-key]')).map(node=>node.getAttribute('data-section-key')).filter(Boolean))];
 htmlField.value=keys.map(key=>window.CMSVisualPreview.serializeSection(frame,key,{removeAttributes:['data-builder-tools-root'],removeSelectors:['[data-builder-ui]']})).filter(value=>typeof value==='string').join('');
};
menuSelect?.addEventListener('change',updateMenuPreview);
form.addEventListener('submit',serialize);
updateMenuPreview();
})();