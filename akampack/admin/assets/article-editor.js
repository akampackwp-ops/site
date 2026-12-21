(()=>{'use strict';
const form=document.querySelector('body.article-editor form');
const editor=form?.querySelector('[data-rich-editor]');
const code=form?.querySelector('[data-html-source]');
const source=form?.querySelector('[name="source_json"]');
const format=form?.querySelector('[data-rich-format]');
const color=form?.querySelector('[data-rich-color]');
const visualButton=form?.querySelector('[data-mode-visual]');
const codeButton=form?.querySelector('[data-mode-code]');
if(!form||!editor||!code||!source)return;
let savedRange=null;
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
const currentHtml=()=>code.hidden?editor.innerHTML:code.value;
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
const setMode=mode=>{
 const visual=mode==='visual';
 if(visual){editor.innerHTML=code.value;editor.hidden=false;code.hidden=true;sync();}
 else{code.value=editor.innerHTML;editor.hidden=true;code.hidden=false;code.focus();}
 visualButton?.setAttribute('aria-pressed',String(visual));
 codeButton?.setAttribute('aria-pressed',String(!visual));
};
visualButton?.addEventListener('click',()=>setMode('visual'));
codeButton?.addEventListener('click',()=>setMode('code'));
editor.addEventListener('keyup',rememberSelection);
editor.addEventListener('mouseup',rememberSelection);
editor.addEventListener('input',()=>{rememberSelection();sync();});
editor.addEventListener('blur',sync);
code.addEventListener('input',sync);
form.addEventListener('submit',sync);
format?.addEventListener('change',()=>command('formatBlock','<'+format.value+'>'));
color?.addEventListener('input',()=>command('foreColor',color.value));
form.querySelectorAll('[data-rich-command]').forEach(button=>{
 button.addEventListener('mousedown',event=>event.preventDefault());
 button.addEventListener('click',()=>command(button.dataset.richCommand));
});
form.querySelector('[data-rich-link]')?.addEventListener('mousedown',event=>event.preventDefault());
form.querySelector('[data-rich-link]')?.addEventListener('click',()=>{
 restoreSelection();
 const current=window.getSelection()?.toString()||'';
 const address=window.prompt('نشانی پیوند را وارد کن:','https://');
 if(address===null)return;
 const url=address.trim();
 if(!url||url.length>2048||/[\u0000-\u0020\u007f\\]/.test(url)||(!url.startsWith('/')&&!/^https:\/\//i.test(url)&&!/^mailto:/i.test(url))){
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
  parsed.querySelectorAll('script,style,iframe,object,embed,form,meta,link').forEach(node=>node.remove());
  parsed.querySelectorAll('*').forEach(node=>Array.from(node.attributes).forEach(attribute=>{
   const name=attribute.name.toLowerCase(),value=attribute.value.trim();
   if(name.startsWith('on')||name==='class'||name==='id'||name==='srcdoc'||/^javascript:/i.test(value))node.removeAttribute(attribute.name);
  }));
  document.execCommand('insertHTML',false,parsed.body.innerHTML);
 }else document.execCommand('insertText',false,plain);
 rememberSelection();sync();
});
})();