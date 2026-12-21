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
 let activeRegion=null,inputHandler=null,disposed=false;
 const detach=()=>{
  if(activeRegion&&inputHandler)activeRegion.removeEventListener('input',inputHandler);
  activeRegion=null;inputHandler=null;
 };
 const handleLoad=()=>{
  detach();
  if(disposed)return;
  const region=frame.contentDocument?.querySelector(selector);
  if(!region)return;
  activeRegion=region;
  inputHandler=()=>onInput(region.innerHTML,region);
  region.addEventListener('input',inputHandler);
 };
 frame.addEventListener('load',handleLoad);
 return ()=>{
  if(disposed)return;
  disposed=true;frame.removeEventListener('load',handleLoad);detach();
 };
};
const bindDocumentEvent=(frame,type,createListener,options=true)=>{
 if(!frame||typeof type!=='string'||typeof createListener!=='function')return ()=>{};
 let activeDocument=null,activeListener=null,disposed=false;
 const detach=()=>{
  if(activeDocument&&activeListener)activeDocument.removeEventListener(type,activeListener,options);
  activeDocument=null;activeListener=null;
 };
 const attach=()=>{
  detach();
  if(disposed)return;
  const doc=frame.contentDocument;
  if(!doc)return;
  const listener=createListener(doc);
  if(typeof listener!=='function')return;
  activeDocument=doc;activeListener=listener;
  doc.addEventListener(type,listener,options);
 };
 frame.addEventListener('load',attach);
 attach();
 return ()=>{
  if(disposed)return;
  disposed=true;frame.removeEventListener('load',attach);detach();
 };
};
const observeHeight=(frame,doc)=>{
 if(!frame||!doc?.body)return {resize:()=>{},dispose:()=>{}};
 const view=frame.ownerDocument?.defaultView||window;
 let disposed=false,animation=0;
 const resize=()=>{
  if(disposed)return;
  if(animation)view.cancelAnimationFrame(animation);
  animation=view.requestAnimationFrame(()=>{
   animation=0;
   if(disposed||!frame.isConnected||!doc.body)return;
   let contentTop=0,contentBottom=0,hasContent=false;
   for(const node of doc.body.children){
    if(!node.getClientRects().length)continue;
    const rect=node.getBoundingClientRect(),style=doc.defaultView.getComputedStyle(node);
    const marginTop=parseFloat(style.marginTop)||0,marginBottom=parseFloat(style.marginBottom)||0;
    contentTop=Math.min(contentTop,rect.top-marginTop);
    contentBottom=Math.max(contentBottom,rect.bottom+marginBottom);
    hasContent=true;
   }
   const bodyStyle=doc.defaultView.getComputedStyle(doc.body),paddingBottom=parseFloat(bodyStyle.paddingBottom)||0;
   frame.style.height=Math.ceil(Math.max(1,(hasContent?contentBottom-Math.min(0,contentTop):0)+paddingBottom))+'px';
  });
 };
 const observer=typeof view.ResizeObserver==='function'?new view.ResizeObserver(resize):null;
 observer?.observe(doc.documentElement);observer?.observe(doc.body);
 const mutations=typeof view.MutationObserver==='function'?new view.MutationObserver(resize):null;
 mutations?.observe(doc.body,{subtree:true,childList:true,attributes:true,characterData:true});
 doc.addEventListener('load',resize,true);
 doc.fonts?.ready.then(resize).catch(()=>{});
 resize();
 return {
  resize,
  dispose:()=>{
   if(disposed)return;
   disposed=true;observer?.disconnect();mutations?.disconnect();doc.removeEventListener('load',resize,true);
   if(animation)view.cancelAnimationFrame(animation);
   animation=0;
  }
 };
};
const composeSections=sections=>{
 if(!Array.isArray(sections))return '';
 const output=[];
 sections.forEach(item=>{
  if(!item||typeof item.key!=='string'||!/^[a-zA-Z0-9_-]{1,100}$/.test(item.key)||typeof item.html!=='string')return;
  const parsed=new DOMParser().parseFromString('<!doctype html><html><body>'+item.html+'</body></html>','text/html');
  parsed.querySelectorAll('script,noscript,iframe,frame,frameset,object,embed,portal,form,meta,base').forEach(node=>node.remove());
  parsed.querySelectorAll('link').forEach(node=>{\n   const href=node.getAttribute('href')||'';\n   try{const url=new URL(href,window.location.href);if(node.getAttribute('rel')?.toLowerCase()!=='stylesheet'||url.origin!==window.location.origin||url.username||url.password||url.search||url.hash)node.remove();else node.setAttribute('href',url.pathname);}catch(_){node.remove();}\n  });
  parsed.querySelectorAll('*').forEach(element=>{
   Array.from(element.attributes).forEach(attribute=>{
    const name=attribute.name.toLowerCase(),value=attribute.value.trim();
    if(name.startsWith('on')||['srcdoc','action','formaction','target','ping','autofocus'].includes(name)||/^javascript:/i.test(value)||/^data:/i.test(value)&&name!=='src')element.removeAttribute(attribute.name);
   });
  });
  Array.from(parsed.body.childNodes).forEach(node=>{
   if(node.nodeType===1){
    const tag=node.tagName.toLowerCase();
    if(['script','noscript','iframe','frame','frameset','object','embed','portal','form','meta','base'].includes(tag))return;
    if(tag==='link'&&node.getAttribute('rel')?.toLowerCase()!=='stylesheet')return;
    if(!['style','link'].includes(tag))node.setAttribute('data-section-key',item.key);
    output.push(node.outerHTML);
   }else if(node.nodeType===3&&node.textContent.trim()){
    output.push('<div data-section-key="'+escapeAttribute(item.key)+'">'+escapeAttribute(node.textContent)+'</div>');
   }
  });
 });
 return output.join('');
};
const sectionContext=(doc,target)=>{
 if(!doc||!target||target.ownerDocument!==doc)return null;
 const root=target.closest?.('[data-section-key]');
 if(!root||root.ownerDocument!==doc)return null;
 const key=root.getAttribute('data-section-key');
 return key?{key,root}:null;
};
const sectionRoot=(doc,key)=>{
 if(!doc||typeof key!=='string'||!key)return null;
 return Array.from(doc.querySelectorAll('[data-section-key]')).find(node=>node.getAttribute('data-section-key')===key)||null;
};
const createSectionRegistry=()=>{
 const entries=new Map();
 return Object.freeze({
  clear:()=>entries.clear(),
  register:(key,section,index)=>{
   if(typeof key!=='string'||!/^[a-zA-Z0-9_-]{1,100}$/.test(key)||!section||typeof section!=='object'||!Number.isInteger(index)||index<0)return false;
   entries.set(key,{section,index});return true;
  },
  get:key=>entries.get(key)||null,
  resolve:(doc,target)=>{
   const context=sectionContext(doc,target);
   return context?entries.get(context.key)||null:null;
  },
  size:()=>entries.size
 });
};
const readEditable=(frame,selector)=>{
 if(!frame||typeof selector!=='string')return null;
 const region=frame.contentDocument?.querySelector(selector);
 return region?region.innerHTML:null;
};
const serializeEditable=(frame,selector,options={})=>{
 if(!frame||typeof selector!=='string')return null;
 const region=frame.contentDocument?.querySelector(selector);
 if(!region)return null;
 const clone=region.cloneNode(true);
 const settings=options&&typeof options==='object'?options:{};
 if(Array.isArray(settings.removeSelectors)){
  settings.removeSelectors.filter(item=>typeof item==='string'&&item.length>0).forEach(selector=>clone.querySelectorAll(selector).forEach(node=>node.remove()));
 }
 if(Array.isArray(settings.removeAttributes)){
  const attributes=settings.removeAttributes.filter(item=>typeof item==='string'&&/^[a-zA-Z_:][a-zA-Z0-9_.:-]*$/.test(item));
  const nodes=[clone,...clone.querySelectorAll('*')];
  nodes.forEach(node=>attributes.forEach(name=>node.removeAttribute(name)));
 }
 return clone.innerHTML;
};
window.CMSVisualPreview=Object.freeze({document:documentMarkup,composeSections,bindEditable,bindDocumentEvent,sectionContext,sectionRoot,createSectionRegistry,readEditable,serializeEditable,observeHeight});
})();