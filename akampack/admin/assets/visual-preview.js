(()=>{'use strict';
const escapeAttribute=value=>String(value??'').replace(/[&"<>]/g,char=>({'&':'&amp;','"':'&quot;','<':'&lt;','>':'&gt;'}[char]));
const policy="default-src 'none'; img-src 'self' https: data:; media-src 'self' https:; style-src 'self' 'unsafe-inline'; font-src 'self' data:; script-src 'none'; object-src 'none'; frame-src 'none'; connect-src 'none'; form-action 'none'; base-uri 'self'";
const documentMarkup=options=>{
 const settings=options&&typeof options==='object'?options:{};
 const base=settings.base?'<base href="'+escapeAttribute(settings.base)+'">':'';
 const styles=Array.isArray(settings.styles)?settings.styles.filter(url=>typeof url==='string'&&url.length>0).map(url=>'<link rel="stylesheet" href="'+escapeAttribute(url)+'">').join(''):'';
 const head=typeof settings.head==='string'?settings.head:'';
 const body=typeof settings.body==='string'?settings.body:'';
 const lang=escapeAttribute(settings.lang||'fa'),dir=settings.dir==='ltr'?'ltr':'rtl';
 return '<!doctype html><html lang="'+lang+'" dir="'+dir+'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="Content-Security-Policy" content="'+policy+'">'+base+styles+head+'</head><body>'+body+'</body></html>';
};
const bindEditable=(frame,selector,onInput)=>{
 if(!frame||typeof selector!=='string'||typeof onInput!=='function')return ()=>{};
 const handleLoad=()=>{
  const region=frame.contentDocument?.querySelector(selector);
  if(!region)return;
  region.addEventListener('input',()=>onInput(region.innerHTML,region));
 };
 frame.addEventListener('load',handleLoad);
 return ()=>frame.removeEventListener('load',handleLoad);
};
const readEditable=(frame,selector)=>{
 if(!frame||typeof selector!=='string')return null;
 const region=frame.contentDocument?.querySelector(selector);
 return region?region.innerHTML:null;
};
window.CMSVisualPreview=Object.freeze({document:documentMarkup,bindEditable,readEditable});
})();