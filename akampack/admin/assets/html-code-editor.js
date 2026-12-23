(()=>{'use strict';
const base='https://cdnjs.cloudflare.com/ajax/libs/';
const files={
 core:base+'codemirror/5.65.16/codemirror.min.js',
 mode:base+'codemirror/5.65.16/mode/xml/xml.min.js',
 fold:base+'codemirror/5.65.16/addon/fold/foldcode.min.js',
 gutter:base+'codemirror/5.65.16/addon/fold/foldgutter.min.js',
 xml:base+'codemirror/5.65.16/addon/fold/xml-fold.min.js',
 close:base+'codemirror/5.65.16/addon/edit/closetag.min.js',
 match:base+'codemirror/5.65.16/addon/edit/matchtags.min.js',
 beautify:base+'js-beautify/1.15.1/beautify-html.min.js'
};
let ready=null,instance=null;
const loadStyle=url=>new Promise((resolve,reject)=>{if(document.querySelector('link[data-html-editor-style="'+url+'"]')){resolve();return;}const link=document.createElement('link');link.rel='stylesheet';link.href=url;link.dataset.htmlEditorStyle=url;link.onload=resolve;link.onerror=()=>reject(new Error('بارگذاری استایل ویرایشگر انجام نشد.'));document.head.append(link);});
const loadScript=url=>new Promise((resolve,reject)=>{if(document.querySelector('script[data-html-editor-script="'+url+'"]')){resolve();return;}const script=document.createElement('script');script.src=url;script.async=false;script.dataset.htmlEditorScript=url;script.onload=resolve;script.onerror=()=>reject(new Error('بارگذاری کتابخانه ویرایشگر انجام نشد.'));document.head.append(script);});
const ensure=()=>{if(ready)return ready;ready=(async()=>{
 await Promise.all([
  loadStyle(base+'codemirror/5.65.16/codemirror.min.css'),
  loadStyle(base+'codemirror/5.65.16/addon/fold/foldgutter.min.css'),
  loadStyle(new URL('html-code-editor.css?v=2',document.querySelector('script[src*="html-code-editor.js"]')?.src||location.href).href)
 ]);
 for(const key of ['core','mode','fold','gutter','xml','close','match','beautify'])await loadScript(files[key]);
 if(!window.CodeMirror||typeof window.html_beautify!=='function')throw new Error('کتابخانه ویرایشگر کامل بارگذاری نشد.');
})();return ready;};
const fallbackBeautify=value=>{
 const tokens=String(value??'').match(/<!--[\\s\\S]*?-->|<\\?[\\s\\S]*?\\?>|<![\\s\\S]*?>|<[^>]+>|[^<]+/g)||[];
 const voidTags=new Set(['area','base','br','col','embed','hr','img','input','link','meta','param','source','track','wbr']);
 const rawTags=new Set(['script','style','pre','textarea']);
 const lines=[];let depth=0,raw=null;
 const add=(text,level=depth)=>{const t=text.trim();if(t)lines.push('  '.repeat(Math.max(0,level))+t);};
 for(const token of tokens){
  if(raw){if(new RegExp('^<\\\\/'+raw+'\\\\s*>
const mount=async textarea=>{
 await ensure();
 if(instance&&instance.getTextArea()===textarea)return instance;
 if(textarea.__htmlCodeEditor)return textarea.__htmlCodeEditor;
 const editor=window.CodeMirror.fromTextArea(textarea,{
  mode:'xml',lineNumbers:true,lineWrapping:false,indentUnit:2,tabSize:2,indentWithTabs:false,
  autoCloseTags:true,matchTags:{bothTags:true},foldGutter:true,gutters:['CodeMirror-linenumbers','CodeMirror-foldgutter'],
  foldOptions:{rangeFinder:window.CodeMirror.fold.xml},
  extraKeys:{'Ctrl-Q':cm=>cm.foldCode(cm.getCursor()),'Tab':cm=>cm.execCommand('indentMore'),'Shift-Tab':cm=>cm.execCommand('indentLess')}
 });
 editor.on('change',cm=>{textarea.value=cm.getValue();textarea.dispatchEvent(new Event('input',{bubbles:true}));});
 const api={getValue:()=>editor.getValue(),setValue:value=>{editor.setValue(String(value??''));textarea.value=editor.getValue();},focus:()=>editor.focus(),refresh:()=>editor.refresh(),show:()=>{editor.getWrapperElement().hidden=false;editor.refresh();},hide:()=>{editor.getWrapperElement().hidden=true;},getWrapperElement:()=>editor.getWrapperElement(),getTextArea:()=>textarea,foldAll:()=>{for(let line=0;line<editor.lineCount();line++)editor.foldCode({line,ch:0});},editor};
 textarea.__htmlCodeEditor=api;instance=api;return api;
};
window.CMSHtmlCodeEditor=Object.freeze({ensure,mount,beautify});
})();,'i').test(token)){depth=Math.max(0,depth-1);add(token);raw=null;}else add(token);continue;}
  if(/^<\\//.test(token)){depth=Math.max(0,depth-1);add(token);continue;}
  if(/^<([a-z][\\w:-]*)\\b/i.test(token)){
   const name=(token.match(/^<([a-z][\\w:-]*)/i)||[])[1]?.toLowerCase();
   add(token);
   if(name&&!voidTags.has(name)&&!/^<\\s*[!?]/.test(token)&&!/\\/\\s*>$/.test(token)){
    depth++;
    if(rawTags.has(name))raw=name;
   }
   continue;
  }
  if(/^\\s+$/.test(token))continue;
  add(token);
 }
 return lines.join('\\n').trimEnd()+'\\n';
};
const beautify=value=>{
 const input=String(value??'');
 if(typeof window.html_beautify==='function')return window.html_beautify(input,{indent_size:2,indent_char:' ',indent_inner_html:true,preserve_newlines:true,max_preserve_newlines:1,wrap_line_length:0,end_with_newline:true,extra_liners:[],templating:['php','erb','handlebars']}).trimEnd()+'\\n';
 return fallbackBeautify(input);
};
const mount=async textarea=>{
 await ensure();
 if(instance&&instance.getTextArea()===textarea)return instance;
 if(textarea.__htmlCodeEditor)return textarea.__htmlCodeEditor;
 const editor=window.CodeMirror.fromTextArea(textarea,{
  mode:'xml',lineNumbers:true,lineWrapping:false,indentUnit:2,tabSize:2,indentWithTabs:false,
  autoCloseTags:true,matchTags:{bothTags:true},foldGutter:true,gutters:['CodeMirror-linenumbers','CodeMirror-foldgutter'],
  foldOptions:{rangeFinder:window.CodeMirror.fold.xml},
  extraKeys:{'Ctrl-Q':cm=>cm.foldCode(cm.getCursor()),'Tab':cm=>cm.execCommand('indentMore'),'Shift-Tab':cm=>cm.execCommand('indentLess')}
 });
 editor.on('change',cm=>{textarea.value=cm.getValue();textarea.dispatchEvent(new Event('input',{bubbles:true}));});
 const api={getValue:()=>editor.getValue(),setValue:value=>{editor.setValue(String(value??''));textarea.value=editor.getValue();},focus:()=>editor.focus(),refresh:()=>editor.refresh(),show:()=>{editor.getWrapperElement().hidden=false;editor.refresh();},hide:()=>{editor.getWrapperElement().hidden=true;},getWrapperElement:()=>editor.getWrapperElement(),getTextArea:()=>textarea,foldAll:()=>{for(let line=0;line<editor.lineCount();line++)editor.foldCode({line,ch:0});},editor};
 textarea.__htmlCodeEditor=api;instance=api;return api;
};
window.CMSHtmlCodeEditor=Object.freeze({ensure,mount,beautify});
})();