(()=>{'use strict';
const page=document.body,form=document.getElementById('footer-form'),source=document.getElementById('footer-html'),frame=document.querySelector('[data-footer-preview]');
if(!form||!source||!frame)return;
const modes=document.querySelectorAll('[data-mode]');
const template=document.querySelector('[name="footer_template_key"]');
const applyTemplate=()=>{const key=template?.value||'minimal';frame.dataset.footerTemplate=key;};
template?.addEventListener('change',()=>{applyTemplate();render();});
document.querySelector('[name="footer_menu_slug"]')?.addEventListener('change',()=>render());
applyTemplate();
 const render=()=>{
  const base=frame.dataset.themeBase||'/theme/',style=frame.dataset.themeStyle||'',rtl=frame.dataset.themeRtl||'',publicCss=frame.dataset.themePublic||'';
  const key=template?.value||'minimal',menu=frame.dataset.footerMenuHtml||'';frame.srcdoc=window.CMSVisualPreview.document({base,styles:[style,rtl,publicCss],head:'<style>html,body{width:100%;min-height:100%;margin:0;padding:0}body{overflow-x:hidden}[data-footer-content]{display:block;width:100%;max-width:none;margin:0;padding:0;box-sizing:border-box}[data-footer-content][contenteditable=true]:focus{outline:2px solid #76aaa5;outline-offset:-2px}</style>',body:'<footer class="public-footer footer-template-'+key+'"><div data-footer-content contenteditable="true">'+source.value+'</div>'+menu+'</footer>'});
 };
 window.CMSVisualPreview.bindEditable(frame,'[data-footer-content]',html=>{source.value=html;});
const setMode=mode=>{
 page.classList.toggle('is-code',mode==='code');
 modes.forEach(button=>button.setAttribute('aria-pressed',String(button.dataset.mode===mode)));
 if(mode==='visual')render();
};
modes.forEach(button=>button.addEventListener('click',()=>setMode(button.dataset.mode)));
source.addEventListener('input',()=>{if(!page.classList.contains('is-code'))render();});
render();
form.addEventListener('submit',()=>{if(!page.classList.contains('is-code')){const html=window.CMSVisualPreview.readEditable(frame,'[data-footer-content]');if(html!==null)source.value=html;}});
})();