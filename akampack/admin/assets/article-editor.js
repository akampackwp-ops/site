(()=>{'use strict';
const form=document.querySelector('body.article-editor form');
const editor=form?.querySelector('[data-rich-editor]');
const code=form?.querySelector('[data-html-source]');
const source=form?.querySelector('[name="source_json"]');
const format=form?.querySelector('[data-rich-format]');
const color=form?.querySelector('[data-rich-color]');
const visualButton=document.querySelector('body.article-editor [data-mode-visual]');
const codeButton=document.querySelector('body.article-editor [data-mode-code]');
if(!form||!editor||!code||!source)return;
let savedRange=null,codeEditor=null;
const rememberSelection=()=>{
 const selection=window.getSelection();
 if(selection&&selection.rangeCount&&editor.contains(selection.anchorNode))savedRange=selection.getRangeAt(0).cloneRange();
};
const restoreSelection=()=>{
 editor.focus();
 const selection=window.getSelection();
 if(selection&&savedRange){selection.removeAllRanges();selection.addRange(savedRange);}
};
const readDocument=()=>{
 try{const parsed=JSON.parse(source.value||'{}');return parsed&&typeof parsed==='object'&&!Array.isArray(parsed)?parsed:{};}
 catch(_){return {};}
};
const currentHtml=()=>code.hidden?editor.innerHTML:(codeEditor?.getValue()??code.value);
const sanitizeVisualHtml=html=>{
 const parsed=new DOMParser().parseFromString(String(html||''),'text/html');
 parsed.querySelectorAll('script,style,link,iframe,object,embed,form,input,textarea,select,option,meta,base,template,noscript,audio').forEach(node=>node.remove());
 const allowedTags=new Set(['section','div','header','footer','main','article','aside','nav','button','video','source','svg','path','circle','rect','line','polyline','polygon','ellipse','g','defs','lineargradient','stop','clippath','h1','h2','h3','h4','h5','h6','p','span','strong','b','em','i','u','s','small','blockquote','ul','ol','li','dl','dt','dd','figure','figcaption','picture','img','a','br','hr','table','thead','tbody','tfoot','tr','th','td']);
 const allowedAttributes=new Set(['class','id','title','alt','width','height','loading','decoding','role','colspan','rowspan','scope','type','rel','controls','autoplay','muted','loop','playsinline','preload','viewbox','d','cx','cy','r','x','y','fill','stroke','stroke-width','stroke-linecap','stroke-linejoin','points','transform','xmlns','preserveaspectratio','fill-rule','clip-rule','offset','stop-color','stop-opacity','opacity','disabled']);
 parsed.querySelectorAll('*').forEach(node=>{
  if(!allowedTags.has(node.tagName.toLowerCase())){
   node.replaceWith(...node.childNodes);return;
  }
  Array.from(node.attributes).forEach(attribute=>{
   const name=attribute.name.toLowerCase(),value=attribute.value.trim();
   if(name.startsWith('on')){node.removeAttribute(attribute.name);return;}
   if(name==='href'){
    if(!isAllowedLinkUrl(value))node.removeAttribute(attribute.name);
    return;
   }
   if(['src','poster'].includes(name)){
    let safe=false;
    if(isAllowedLinkUrl(value)&&!/^mailto:/i.test(value)&&!value.startsWith('#')){
     try{const url=new URL(value,location.origin);safe=(url.origin===location.origin||url.protocol==='https:')&&!url.username&&!url.password;}catch(_){}
    }
    if(!safe)node.removeAttribute(attribute.name);
    return;
   }
   if(!allowedAttributes.has(name)&&!name.startsWith('aria-')&&!(name.startsWith('data-')&&!['data-page-section-id','data-cms-builder'].includes(name))){
    node.removeAttribute(attribute.name);
   }
  });
 });
 return parsed.body.innerHTML;
};
const sync=()=>{
 const documentData=readDocument();
 documentData.sections=[{type:'html',html:currentHtml()}];
 delete documentData.body;
 source.value=JSON.stringify(documentData);
 source.dispatchEvent(new Event('input',{bubbles:true}));
};
const command=(name,value=null)=>{
 restoreSelection();
 try{if(name==='foreColor')document.execCommand('styleWithCSS',false,true);document.execCommand(name,false,value);}catch(_){}
 rememberSelection();sync();
};
const setMode=async mode=>{
 const visual=mode==='visual';
 if(visual){
  const raw=codeEditor?.getValue()??code.value;
  code.value=window.CMSHtmlCodeEditor?.beautify(raw)??raw;
  codeEditor?.setValue(code.value);
  const html=sanitizeVisualHtml(code.value);
  editor.innerHTML=html;
  editor.removeAttribute('hidden');
  editor.hidden=false;
  code.setAttribute('hidden','');
  code.hidden=true;
  codeEditor?.hide();
  sync();
 }else{
  try{await window.CMSHtmlCodeEditor?.ensure();}catch(_){}
  code.value=window.CMSHtmlCodeEditor?.beautify(editor.innerHTML)??editor.innerHTML;
  editor.setAttribute('hidden','');
  editor.hidden=true;
  code.removeAttribute('hidden');
  code.hidden=false;
  try{
   if(window.CMSHtmlCodeEditor){codeEditor=await window.CMSHtmlCodeEditor.mount(code);codeEditor.setValue(code.value);codeEditor.show();codeEditor.refresh();codeEditor.focus();}
   else code.focus();
  }catch(_){code.focus();}
 }
 visualButton?.setAttribute('aria-pressed',visual?'true':'false');
 codeButton?.setAttribute('aria-pressed',visual?'false':'true');
};
visualButton?.addEventListener('click',event=>{event.preventDefault();setMode('visual');});
codeButton?.addEventListener('click',event=>{event.preventDefault();setMode('code');});
editor.addEventListener('keyup',rememberSelection);
editor.addEventListener('mouseup',rememberSelection);
editor.addEventListener('input',()=>{rememberSelection();sync();});
editor.addEventListener('blur',sync);
code.addEventListener('input',sync);
form.addEventListener('submit',()=>{if(code.hidden)editor.innerHTML=window.CMSHtmlCodeEditor?.beautify(editor.innerHTML)??editor.innerHTML;else{code.value=window.CMSHtmlCodeEditor?.beautify(codeEditor?.getValue()??code.value)??(codeEditor?.getValue()??code.value);codeEditor?.setValue(code.value);}sync();});
format?.addEventListener('change',()=>command('formatBlock','<'+format.value+'>'));
color?.addEventListener('input',()=>command('foreColor',color.value));
form.querySelectorAll('[data-rich-command]').forEach(button=>{
 button.addEventListener('mousedown',event=>event.preventDefault());
 button.addEventListener('click',()=>command(button.dataset.richCommand));
});
const isAllowedLinkUrl=value=>{
 if(typeof value!=='string'||!value||value.length>2048||/[\u0000-\u0020\u007f\\]/.test(value))return false;
 if(value.startsWith('#'))return /^#[A-Za-z0-9_.:-]+$/.test(value);
 if(value.startsWith('/')){
  if(value.startsWith('//'))return false;
  try{return new URL(value,location.origin).origin===location.origin;}catch(_){return false;}
 }
 try{
  const parsed=new URL(value);
  if(parsed.protocol==='https:')return Boolean(parsed.hostname)&&!parsed.username&&!parsed.password;
  return parsed.protocol==='mailto:'&&/^[^@\s]+@[^@\s]+$/.test(parsed.pathname);
 }catch(_){return false;}
};
form.querySelector('[data-rich-link]')?.addEventListener('mousedown',event=>event.preventDefault());
form.querySelector('[data-rich-link]')?.addEventListener('click',()=>{
 restoreSelection();
 const current=window.getSelection()?.toString()||'';
 const address=window.prompt('نشانی پیوند را وارد کن:','https://');
 if(address===null)return;
 const url=address.trim();
 if(!isAllowedLinkUrl(url)){
  window.alert('فقط نشانی داخلی، HTTPS یا ایمیل معتبر مجاز است.');return;
 }
 if(!current){window.alert('ابتدا بخشی از متن را انتخاب کن.');return;}
 command('createLink',url);
});
editor.addEventListener('paste',event=>{
 const clipboard=event.clipboardData;
 if(!clipboard)return;
 event.preventDefault();
 const html=clipboard.getData('text/html');
 const plain=clipboard.getData('text/plain');
 if(html){
  const parsed=new DOMParser().parseFromString(html,'text/html');
  parsed.querySelectorAll('script,style,iframe,object,embed,form,input,textarea,select,option,meta,link,svg,video,audio,source,img,base,template,noscript').forEach(node=>node.remove());
  const allowedTags=new Set(['p','div','span','br','hr','h1','h2','h3','h4','h5','h6','strong','b','em','i','u','s','sub','sup','blockquote','ul','ol','li','dl','dt','dd','a','pre','code','table','thead','tbody','tfoot','tr','th','td']);
  parsed.querySelectorAll('*').forEach(node=>{
   if(!allowedTags.has(node.tagName.toLowerCase())){
    node.replaceWith(...node.childNodes);
    return;
   }
   Array.from(node.attributes).forEach(attribute=>{
   const name=attribute.name.toLowerCase(),value=attribute.value.trim();
   if(name.startsWith('on')||name==='class'||name==='id'||name==='srcdoc'||name==='style'||name==='src'||name==='srcset'||name==='target'||name==='download'||name==='contenteditable'||name.startsWith('data-')||name==='action'||name==='formaction'||(name==='href'&&!isAllowedLinkUrl(value))){
    node.removeAttribute(attribute.name);
   }else if(!['href','title','alt','colspan','rowspan','scope'].includes(name)){
    node.removeAttribute(attribute.name);
   }
   });
  });
  document.execCommand('insertHTML',false,parsed.body.innerHTML);
 }else document.execCommand('insertText',false,plain);
 rememberSelection();sync();
});

const imageButton=form.querySelector('[data-rich-image]');
if(imageButton){
 const dialog=document.createElement('dialog');dialog.className='article-inline-media-dialog';
 const heading=document.createElement('h2');heading.textContent='افزودن تصویر به مقاله';
 const search=document.createElement('input');search.type='search';search.maxLength=200;search.placeholder='جست‌وجوی تصویر…';search.setAttribute('aria-label','جست‌وجوی تصویر');
 const status=document.createElement('p');status.setAttribute('role','status');
 const list=document.createElement('div');list.className='article-inline-media-list';
 const actions=document.createElement('div');actions.className='article-inline-media-actions';
 const more=document.createElement('button');more.type='button';more.textContent='تصاویر بیشتر';more.hidden=true;
 const close=document.createElement('button');close.type='button';close.textContent='بستن';close.addEventListener('click',()=>dialog.close());
 actions.append(more,close);dialog.append(heading,search,status,list,actions);document.body.append(dialog);
 let page=1,totalPages=1,term='',loading=false;
 const safeUrl=value=>{
  if(typeof value!=='string'||value.length>2048||/[\u0000-\u0020\u007f\\\\]/.test(value)||!value.startsWith('/')||value.startsWith('//'))return '';
  try{const url=new URL(value,location.href);return url.origin===location.origin?url.href:'';}catch(_){return '';}
 };
 const load=async(reset=false)=>{
  if(loading)return;loading=true;if(reset){page=1;list.replaceChildren();}
  status.textContent='در حال دریافت تصاویر…';
  try{
   const url=new URL('media-picker.php',location.href);url.searchParams.set('mime_type','image');url.searchParams.set('page',String(page));if(term)url.searchParams.set('search',term);
   const response=await fetch(url.href,{credentials:'same-origin',headers:{Accept:'application/json'}});
   if(!response.ok)throw new Error('دریافت تصاویر انجام نشد.');
   const result=await response.json();if(!Array.isArray(result.items))throw new Error('پاسخ کتابخانه رسانه معتبر نیست.');
   totalPages=Number(result.total_pages)||1;
   result.items.forEach(item=>{
    const src=safeUrl(item.media_url);if(!src||!String(item.mime_type||'').startsWith('image/'))return;
    const button=document.createElement('button');button.type='button';button.className='article-inline-media-item';
    const image=document.createElement('img');image.src=src;image.alt='';image.loading='lazy';
    const label=document.createElement('span');label.textContent=String(item.name||'تصویر');
    button.append(image,label);
    button.addEventListener('click',()=>{
     restoreSelection();
     const inserted=document.createElement('img');inserted.src=src;inserted.alt=String(item.alt_text||'').slice(0,500);inserted.loading='lazy';
     const selection=window.getSelection();
     if(selection&&selection.rangeCount&&editor.contains(selection.anchorNode)){
      const range=selection.getRangeAt(0);range.deleteContents();range.insertNode(inserted);range.setStartAfter(inserted);range.collapse(true);selection.removeAllRanges();selection.addRange(range);
     }else editor.append(inserted);
     rememberSelection();sync();dialog.close();
    });
    list.append(button);
   });
   status.textContent=result.total?String(result.total)+' تصویر در کتابخانه موجود است.':'تصویری پیدا نشد.';
   more.hidden=page>=totalPages;
  }catch(error){status.textContent=error instanceof Error?error.message:'خطا در دریافت تصاویر.';more.hidden=true;}
  finally{loading=false;}
 };
 imageButton.addEventListener('mousedown',event=>event.preventDefault());
 imageButton.addEventListener('click',()=>{rememberSelection();if(!dialog.open){dialog.showModal();load(true);search.focus();}});
 search.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();term=search.value.trim();load(true);}});
 more.addEventListener('click',()=>{if(page<totalPages){page++;load(false);}});
 dialog.addEventListener('click',event=>{if(event.target===dialog)dialog.close();});
}
})();