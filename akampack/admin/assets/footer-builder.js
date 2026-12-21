(()=>{'use strict';
const page=document.body,form=document.getElementById('footer-form'),source=document.getElementById('footer-html'),frame=document.querySelector('[data-footer-preview]');
if(!form||!source||!frame)return;
const modes=document.querySelectorAll('[data-mode]');
const render=()=>{
 const doc=frame.contentDocument;if(!doc)return;
 const base=frame.dataset.themeBase||'/theme/',style=frame.dataset.themeStyle||'',rtl=frame.dataset.themeRtl||'',publicCss=frame.dataset.themePublic||'';
 doc.open();
 doc.write('<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src \'self\' https: data:; media-src \'self\' https:; style-src \'self\' \'unsafe-inline\'; font-src \'self\' data:; script-src \'none\'; object-src \'none\'; frame-src \'none\'; connect-src \'none\'; form-action \'none\'; base-uri \'self\'"><base href="'+base+'">'+(style?'<link rel="stylesheet" href="'+style+'">':'')+(rtl?'<link rel="stylesheet" href="'+rtl+'">':'')+(publicCss?'<link rel="stylesheet" href="'+publicCss+'">':'')+'<style>html,body{width:100%;min-height:100%;margin:0;padding:0}body{overflow-x:hidden}[data-footer-content]{display:block;width:100%;max-width:none;margin:0;padding:0;box-sizing:border-box}[data-footer-content][contenteditable=true]:focus{outline:2px solid #76aaa5;outline-offset:-2px}</style></head><body><footer class="public-footer" data-footer-content contenteditable="true">'+source.value+'</footer></body></html>');
 doc.close();
 doc.querySelector('[data-footer-content]')?.addEventListener('input',()=>{source.value=doc.querySelector('[data-footer-content]').innerHTML;});
};
const setMode=mode=>{
 page.classList.toggle('is-code',mode==='code');
 modes.forEach(button=>button.setAttribute('aria-pressed',String(button.dataset.mode===mode)));
 if(mode==='visual')render();
};
modes.forEach(button=>button.addEventListener('click',()=>setMode(button.dataset.mode)));
source.addEventListener('input',()=>{if(!page.classList.contains('is-code'))render();});
frame.addEventListener('load',()=>render());
render();
form.addEventListener('submit',()=>{if(!page.classList.contains('is-code')){const region=frame.contentDocument?.querySelector('[data-footer-content]');if(region)source.value=region.innerHTML;}});
})();