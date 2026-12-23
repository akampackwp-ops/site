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
 return '<!doctype html><html lang="'+lang+'" dir="'+dir+'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="Content-Security-Policy" content="'+policy+'">'+base+styles+head+'<style>html,body{margin:0;overflow:hidden}body{min-width:0}</style></head><body>'+body+'</body></html>';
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
   const nodes=[doc.body,...doc.body.querySelectorAll('*')];
   for(const node of nodes){
    if(!node.getClientRects().length)continue;
    const rect=node.getBoundingClientRect(),style=doc.defaultView.getComputedStyle(node);
    const isDirectChild=node.parentElement===doc.body;
    const marginTop=isDirectChild?(parseFloat(style.marginTop)||0):0;
    const marginBottom=isDirectChild?(parseFloat(style.marginBottom)||0):0;
    contentTop=Math.min(contentTop,rect.top-marginTop);
    contentBottom=Math.max(contentBottom,rect.bottom+marginBottom);
    hasContent=true;
   }
   const bodyStyle=doc.defaultView.getComputedStyle(doc.body),paddingBottom=parseFloat(bodyStyle.paddingBottom)||0;
   frame.style.height=Math.ceil(Math.max(1,(hasContent?contentBottom-Math.min(0,contentTop):0)+paddingBottom))+'px';
  });
 };
 const observer=typeof view.ResizeObserver==='function'?new view.ResizeObserver(resize):null;
 const observeNode=node=>{if(node?.nodeType===1)observer?.observe(node);};
 observer?.observe(doc.documentElement);observer?.observe(doc.body);
 doc.body.querySelectorAll('*').forEach(observeNode);
 const mutations=typeof view.MutationObserver==='function'?new view.MutationObserver(records=>{
  records.forEach(record=>record.addedNodes.forEach(node=>{
   observeNode(node);
   if(node?.querySelectorAll)node.querySelectorAll('*').forEach(observeNode);
  }));
  resize();
 }):null;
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
const escapeText=value=>escapeAttribute(value).replace(/'/g,'&#39;');
const safeMediaUrl=value=>{
 if(typeof value!=='string'||value===''||value.includes('\\')||/[\x00-\x20\x7f]/.test(value)||value.startsWith('//'))return '';
 try{
  const url=new URL(value,window.location.href);
  if(url.username||url.password||url.hash||!(url.protocol==='https:'||url.origin===window.location.origin))return '';
  return escapeAttribute(url.origin===window.location.origin?url.pathname+url.search:url.href);
 }catch(_){return '';}
};
const renderStructuredSection=(section,primaryHeading=false)=>{
 if(!section||typeof section!=='object'||Array.isArray(section))return '';
 const type=section.type;
 if(!['hero','text','image_text','cards'].includes(type))return '';
 const palette=['light','muted','dark'].includes(section.palette)?section.palette:'light';
 const position=section.image_position==='left'?'left':'right';
 const classes=['content-section','content-section--'+type,'content-section--'+palette];
 if(type==='image_text')classes.push('content-section--image-'+position);
 if(type==='cards')classes.push('content-section--columns-'+([2,3,4].includes(section.columns)?section.columns:3));
 let html='<section class="'+classes.join(' ')+'" data-section-type="'+type+'"><div class="content-section__inner">';
 if(['hero','image_text'].includes(type)){
  const video=safeMediaUrl(section.video_url),poster=safeMediaUrl(section.video_poster),image=safeMediaUrl(section.image_url);
  if(video)html+='<figure class="content-section__media"><video src="'+video+'"'+(poster?' poster="'+poster+'"':'')+' controls playsinline preload="metadata"></video></figure>';
  else if(image){html+='<figure class="content-section__media"><img src="'+image+'" alt="'+escapeText(section.image_alt||section.heading||'')+'" loading="lazy" decoding="async">';if(type==='image_text'&&section.image_caption)html+='<figcaption class="content-section__caption">'+escapeText(section.image_caption)+'</figcaption>';html+='</figure>';}
 }
 html+='<div class="content-section__body">';
 if(section.eyebrow)html+='<p class="content-section__eyebrow">'+escapeText(section.eyebrow)+'</p>';
 if(section.heading)html+='<'+(primaryHeading?'h1':'h2')+' class="content-section__heading">'+escapeText(section.heading)+'</'+(primaryHeading?'h1':'h2')+'>';
 if(section.body)html+='<div class="content-section__copy">'+escapeText(section.body).replace(/\r\n|\r|\n/g,'<br>')+'</div>';
 if(type==='cards'&&Array.isArray(section.items)){
  html+='<div class="content-section__cards">';
  section.items.slice(0,6).forEach(item=>{if(!item||typeof item!=='object')return;html+='<article class="content-section__card"><h3>'+escapeText(item.title||'')+'</h3>'+(item.body?'<p>'+escapeText(item.body).replace(/\r\n|\r|\n/g,'<br>')+'</p>':'')+'</article>';});
  html+='</div>';
 }
 return html+'</div></div></section>';
};
const composeSections=sections=>{
 if(!Array.isArray(sections))return '';
 const output=[];
 sections.forEach(item=>{
  if(!item||typeof item.key!=='string'||!/^[a-zA-Z0-9_-]{1,100}$/.test(item.key))return;
  const markup=typeof item.html==='string'?item.html:renderStructuredSection(item.section,item.primaryHeading===true);
  if(typeof markup!=='string'||markup==='')return;
  const parsed=new DOMParser().parseFromString('<!doctype html><html><body>'+markup+'</body></html>','text/html');
  parsed.querySelectorAll('script,noscript,iframe,frame,frameset,object,embed,portal,form,meta,base').forEach(node=>node.remove());
  parsed.querySelectorAll('link').forEach(node=>{
   const href=node.getAttribute('href')||'';
   try{const url=new URL(href,window.location.href);if(node.getAttribute('rel')?.toLowerCase()!=='stylesheet'||url.origin!==window.location.origin||url.username||url.password||url.hash)node.remove();else node.setAttribute('href',url.pathname+url.search);}catch(_){node.remove();}
  });
  parsed.querySelectorAll('style').forEach(node=>{const source=node.textContent||'',css=source.replace(/\/\*[\s\S]*?\*\//g,'');if(source.length>65536||css.includes('/*')||css.includes(String.fromCharCode(92))||/@import|url\s*\(|expression\s*\(|behavior\s*:|-moz-binding|javascript\s*:|data\s*:/i.test(css))node.remove();else node.textContent=css;});
  parsed.querySelectorAll('[data-section-key]').forEach(node=>node.removeAttribute('data-section-key'));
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
    node.setAttribute('data-section-key',item.key);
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
 const resolveEntry=(key,sections)=>{const entry=entries.get(key);if(!entry)return null;if(!Array.isArray(sections))return entry;const index=sections.indexOf(entry.section);return index<0?null:{...entry,index};};
 return Object.freeze({
  clear:()=>entries.clear(),
  register:(key,section,index)=>{
   if(typeof key!=='string'||!/^[a-zA-Z0-9_-]{1,100}$/.test(key)||!section||typeof section!=='object'||!Number.isInteger(index)||index<0)return false;
   entries.set(key,{key,section,index});return true;
  },
  get:(key,sections)=>resolveEntry(key,sections),
  resolve:(doc,target,sections)=>{
   const context=sectionContext(doc,target);
   return context?resolveEntry(context.key,sections):null;
  },
  size:()=>entries.size
 });
};
const readEditable=(frame,selector)=>{
 if(!frame||typeof selector!=='string')return null;
 const region=frame.contentDocument?.querySelector(selector);
 return region?region.innerHTML:null;
};
const serializeSection=(frame,key,options={})=>{
 const doc=frame?.contentDocument;
 if(!doc||typeof key!=='string'||!key)return null;
 const roots=Array.from(doc.querySelectorAll('[data-section-key]')).filter(node=>node.getAttribute('data-section-key')===key);
 if(!roots.length)return null;
 const settings=options&&typeof options==='object'?options:{};
 return roots.map(root=>{
  const clone=root.cloneNode(true);
  const transientBuilderClasses=new Set(['is-builder-selected','is-builder-drag-source']);
  [clone,...clone.querySelectorAll('[class]')].forEach(node=>{
   const classes=(node.getAttribute('class')||'').split(/\\s+/).filter(name=>name&&!transientBuilderClasses.has(name));
   if(classes.length)node.setAttribute('class',classes.join(' '));
   else node.removeAttribute('class');
  });
  clone.removeAttribute('data-section-key');
  clone.removeAttribute('data-page-section-id');
  clone.querySelectorAll('[data-page-section-id]').forEach(node=>node.removeAttribute('data-page-section-id'));
  if(Array.isArray(settings.removeSelectors)){
   settings.removeSelectors.filter(item=>typeof item==='string'&&item.length>0).forEach(selector=>clone.querySelectorAll(selector).forEach(node=>node.remove()));
  }
  if(Array.isArray(settings.removeAttributes)){
   const attributes=settings.removeAttributes.filter(item=>typeof item==='string'&&/^[a-zA-Z_:][a-zA-Z0-9_.:-]*$/.test(item));
   const nodes=[clone,...clone.querySelectorAll('*')];
   nodes.forEach(node=>attributes.forEach(name=>node.removeAttribute(name)));
  }
  return clone.outerHTML;
 }).join('');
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
const sectionOperation=(sections,operation,index,value,max=50)=>{
 if(!Array.isArray(sections)||!Number.isInteger(index)||index<0||!Number.isInteger(max)||max<1)return {changed:false,index:-1};
 if(operation==='insert'){
  if(index>sections.length||sections.length>=max)return {changed:false,index};
  let copy;try{copy=JSON.parse(JSON.stringify(value));}catch(_){return {changed:false,index};}
  if(!copy||typeof copy!=='object'||Array.isArray(copy))return {changed:false,index};
  sections.splice(index,0,copy);return {changed:true,index};
 }
 if(index>=sections.length)return {changed:false,index:-1};
 if(operation==='move'){
  if(!Number.isInteger(value)||value<0||value>=sections.length||value===index)return {changed:false,index};
  const item=sections.splice(index,1)[0];sections.splice(value,0,item);return {changed:true,index:value};
 }
 if(operation==='remove'){
  sections.splice(index,1);return {changed:true,index:sections.length?Math.min(index,sections.length-1):-1};
 }
 if(operation==='duplicate'){
  if(sections.length>=max)return {changed:false,index};
  let copy;try{copy=JSON.parse(JSON.stringify(sections[index]));}catch(_){return {changed:false,index};}
  if(!copy||typeof copy!=='object'||Array.isArray(copy))return {changed:false,index};
  const next=index+1;sections.splice(next,0,copy);return {changed:true,index:next};
 }
 return {changed:false,index};
};
window.CMSVisualPreview=Object.freeze({document:documentMarkup,composeSections,renderStructuredSection,bindEditable,bindDocumentEvent,sectionContext,sectionRoot,createSectionRegistry,readEditable,serializeEditable,serializeSection,observeHeight,sectionOperation});
})();