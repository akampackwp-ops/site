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
const form=document.getElementById('menu-html-form'),htmlField=form?.querySelector('[name="custom_html"]'),frame=form?.querySelector('[data-unified-preview-frame]');
const serialize=()=>{
 if(!form||!htmlField||!frame?.contentDocument||!window.CMSVisualPreview?.serializeSection)return;
 const doc=frame.contentDocument,keys=[...new Set(Array.from(doc.querySelectorAll('[data-section-key]')).map(node=>node.getAttribute('data-section-key')).filter(Boolean))];
 htmlField.value=keys.map(key=>window.CMSVisualPreview.serializeSection(frame,key,{removeAttributes:['data-builder-tools-root'],removeSelectors:['[data-builder-ui]']})).filter(value=>typeof value==='string').join('');
};
form?.addEventListener('submit',serialize);
})();