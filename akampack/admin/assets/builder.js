(() => {
'use strict';
const root=document.querySelector('[data-content-builder]'),source=document.querySelector('[name="source_json"]'),titleInput=document.querySelector('[name="title"]');
if(!root||!source||!source.form)return;
const canvas=root.querySelector('[data-builder-canvas]'),outline=root.querySelector('[data-builder-outline]'),status=root.querySelector('[data-builder-status]'),htmlEditor=root.querySelector('[data-html-source]'),visualMode=root.querySelector('[data-mode-visual]'),codeMode=root.querySelector('[data-mode-code]');
const buttons=root.querySelectorAll('[data-add-section]'),allowed=new Set(['hero','text','image_text','cards','html']);
const utf8Bytes=value=>new TextEncoder().encode(value).length,maxSourceBytes=5242880;
const utf8Prefix=(value,maxBytes)=>{let result='',bytes=0;for(const character of value){const size=utf8Bytes(character);if(bytes+size>maxBytes)break;result+=character;bytes+=size;}return result;};
let data={},selected=-1,previewSequence=0,draggedSectionIndex=-1,importedStyles='';
const el=(tag,cls,txt)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(txt!==undefined)n.textContent=txt;return n;};
const validImage=value=>{
 if(typeof value!=='string'||value.length>2048||/[\u0000-\u0020\u007f\\]/.test(value))return '';
 if(value.startsWith('/')&&!value.startsWith('//')){
  let decoded=value.split(/[?#]/,1)[0];
  if(/%(?![0-9a-fA-F]{2})/.test(decoded))return '';
  try{
   for(let pass=0;pass<8;pass++){const next=decodeURIComponent(decoded);if(next===decoded)break;decoded=next;}
   if(decodeURIComponent(decoded)!==decoded||/[\u0000-\u0020\u007f\\]/.test(decoded))return '';
   if(decoded.split('/').some(part=>part==='.'||part==='..'))return '';
   return value;
  }catch(_){return '';}
 }
 try{const u=new URL(value);return u.protocol==='https:'&&!u.username&&!u.password?u.href:'';}catch(_){return '';}
};
const normalize=value=>{
 if(!value||typeof value!=='object'||Array.isArray(value))throw new Error('ساختار ریشه باید یک شیء JSON باشد.');
 const sections=Object.prototype.hasOwnProperty.call(value,'sections')?value.sections:[];
 if(!Array.isArray(sections))throw new Error('فهرست سکشن‌ها باید آرایه باشد.');
 if(sections.length>50)throw new Error('حداکثر ۵۰ سکشن مجاز است.');
 const keys=new Set(['type','eyebrow','heading','body','image_url','image_alt','image_caption','image_position','palette','items','columns','html']);
 const normalized=sections.map(s=>{
  if(!s||typeof s!=='object'||Array.isArray(s)||!allowed.has(s.type))throw new Error('نوع یا ساختار یکی از سکشن‌ها معتبر نیست.');
  if(Object.keys(s).some(k=>!keys.has(k)))throw new Error('یکی از سکشن‌ها دارای فیلد پشتیبانی‌نشده است.');
  if(s.type==='html'){if(Object.keys(s).some(k=>!['type','html'].includes(k))||typeof s.html!=='string'||!s.html.trim()||utf8Bytes(s.html)>1048576)throw new Error('کد HTML سکشن نامعتبر یا بیش از یک مگابایت است.');return {type:'html',html:s.html};}
  if(Object.prototype.hasOwnProperty.call(s,'html'))throw new Error('فیلد HTML فقط برای سکشن HTML مجاز است.');
  for(const [key,limit] of [['eyebrow',120],['heading',360],['body',20000],['image_url',2048],['image_alt',500],['image_caption',1000]]){
   if(Object.prototype.hasOwnProperty.call(s,key)&&(typeof s[key]!=='string'||utf8Bytes(s[key])>limit))throw new Error('یکی از فیلدهای متنی سکشن نامعتبر یا بیش از حد طولانی است.');
  }
  const image=typeof s.image_url==='string'?s.image_url:'';
  if(image&&validImage(image)!==image)throw new Error('نشانی تصویر باید مسیر داخلی یا HTTPS معتبر باشد.');
  const caption=Object.prototype.hasOwnProperty.call(s,'image_caption')?s.image_caption:'';
  if(caption!==''&&(s.type!=='image_text'||!image))throw new Error('برای ثبت زیرنویس، ابتدا یک تصویر به سکشن تصویری اضافه کنید.');
  if(s.palette!==undefined&&!['light','muted','dark'].includes(s.palette))throw new Error('رنگ زمینه سکشن پشتیبانی نمی‌شود.');
  if(s.image_position!==undefined&&!['left','right'].includes(s.image_position))throw new Error('جایگاه تصویر پشتیبانی نمی‌شود.');
  let items=[],columns=3;
  if(s.type==='cards'){
   columns=s.columns??3;if(![2,3,4].includes(columns))throw new Error('تعداد ستون‌های کارت پشتیبانی نمی‌شود.');
   if(!Array.isArray(s.items)||s.items.length<1||s.items.length>6)throw new Error('بخش کارت‌ها باید بین یک تا شش کارت داشته باشد.');
   items=s.items.map(item=>{if(!item||typeof item!=='object'||Array.isArray(item)||Object.keys(item).some(k=>!['title','body'].includes(k))||typeof item.title!=='string'||typeof item.body!=='string'||utf8Bytes(item.title)>240||utf8Bytes(item.body)>3000)throw new Error('متن یکی از کارت‌ها معتبر یا در محدوده مجاز نیست.');return {title:item.title,body:item.body};});
  }else if(Object.prototype.hasOwnProperty.call(s,'items')||Object.prototype.hasOwnProperty.call(s,'columns'))throw new Error('تنظیمات کارت فقط برای سکشن کارت‌ها مجاز است.');
  return {type:s.type,eyebrow:s.eyebrow||'',heading:s.heading??'عنوان بخش',body:s.body||'',image_url:image,image_alt:Object.prototype.hasOwnProperty.call(s,'image_alt')?s.image_alt:(s.heading||''),image_caption:caption,image_position:s.image_position||'right',palette:s.palette||'light',...(s.type==='cards'?{items,columns}: {})};
 });
 if(normalized.length===0&&!Object.prototype.hasOwnProperty.call(value,'sections')&&typeof value.body==='string'&&value.body!=='')normalized.push({type:'text',eyebrow:'',heading:typeof value.heading==='string'?value.heading:(typeof value.title==='string'?value.title:'متن'),body:value.body,image_url:'',image_alt:'',image_caption:'',image_position:'right',palette:'light'});
 return Object.assign({},value,{title:typeof value.title==='string'?value.title:(titleInput?.value||'عنوان محتوا'),sections:normalized});
};
let sourceInvalid=false,previewTimer=0,previewController=null;
const previewDetails=root.querySelector('.builder-server-preview'),previewContent=root.querySelector('[data-builder-preview-content]'),previewStatus=root.querySelector('[data-builder-preview-status]');
const stopServerPreview=message=>{previewSequence++;window.clearTimeout(previewTimer);previewController?.abort();previewContent?.removeAttribute('aria-busy');if(previewStatus)previewStatus.textContent=message;};
const maxPreviewBytes=33554432;
const readPreviewHtml=async response=>{
 const declaredLength=response.headers.get('content-length');
 if(declaredLength!==null&&/^\d+$/.test(declaredLength)&&Number(declaredLength)>maxPreviewBytes)throw new Error('preview response exceeds the 32 MiB display limit');
 if(!response.body||typeof response.body.getReader!=='function')throw new Error('streaming preview response reading is unavailable');
 const reader=response.body.getReader(),decoder=new TextDecoder('utf-8',{fatal:true}),parts=[];
 let total=0;
 try{
  while(true){
   const {done,value}=await reader.read();
   if(done)break;
   total+=value.byteLength;
   if(total>maxPreviewBytes){
    try{await reader.cancel();}catch(_){}
    throw new Error('preview response exceeds the 32 MiB display limit');
   }
   parts.push(decoder.decode(value,{stream:true}));
  }
  parts.push(decoder.decode());
  return parts.join('');
 }catch(error){
  try{await reader.cancel();}catch(_){}
  throw error;
 }finally{
  reader.releaseLock();
 }
};
const scheduleServerPreview=()=>{
 if(!previewDetails||!previewDetails.open||!previewContent||!previewStatus||!root.dataset.previewUrl||sourceInvalid)return;
 const sequence=++previewSequence;
 window.clearTimeout(previewTimer);
 previewController?.abort();
 previewContent.setAttribute('aria-busy','true');
 previewStatus.textContent='پیش‌نمایش در صف به‌روزرسانی است…';
 previewTimer=window.setTimeout(async()=>{
  const csrf=root.closest('form')?.querySelector('[name="csrf"]')?.value||'';
  const type=root.closest('form')?.querySelector('[name="content_type"]')?.value||'';
  const body=new FormData();body.append('preview_fragment','1');body.append('csrf',csrf);body.append('content_type',type);body.append('source_json',source.value);
  const controller=new AbortController();previewController=controller;
  previewStatus.textContent='در حال ساخت پیش‌نمایش با رندر سرور…';
  previewContent.replaceChildren();
  try{
   const response=await fetch(root.dataset.previewUrl,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{'X-Requested-With':'XMLHttpRequest'},body});
   if(!response.ok||response.redirected)throw new Error('preview request failed or redirected');
   if(response.headers.get('X-CMS-Preview-Fragment')!=='1')throw new Error('unexpected preview response marker');
   if((response.headers.get('content-type')||'').split(';',1)[0].trim().toLowerCase()!=='text/html')throw new Error('unexpected preview content type');
   const html=await readPreviewHtml(response);
   if(controller.signal.aborted||sequence!==previewSequence)return;
   previewContent.innerHTML=html;
   previewContent.removeAttribute('aria-busy');
   previewStatus.textContent='این بخش با رندر مشترک سمت سرور ساخته شده است.';
  }catch(error){
   if(error.name==='AbortError'||sequence!==previewSequence)return;
   previewContent.removeAttribute('aria-busy');
   previewStatus.textContent='پیش‌نمایش سرور در دسترس نیست؛ تغییرات فرم همچنان حفظ شده‌اند.';
  }
 },350);
};
const sync=()=>{if(sourceInvalid)return;source.value=JSON.stringify(data,null,2);status.textContent='تغییرات در فرم آماده ثبت است؛ برای ذخیره نهایی دکمه ذخیره را بزنید.';scheduleServerPreview();};
const fieldByteLimits={eyebrow:120,heading:360,body:20000,image_url:2048,image_alt:500,image_caption:1000};
const setField=(i,k,v,node)=>{if(!data.sections[i])return false;const limit=fieldByteLimits[k];if(limit&&utf8Bytes(v)>limit){status.textContent='حداکثر حجم این فیلد '+limit+' بایت UTF-8 است؛ متن قبلی حفظ شد.';if(node){if('value' in node)node.value=data.sections[i][k]||'';else node.textContent=data.sections[i][k]||'';}return false;}data.sections[i][k]=v;sync();return true;};
const mediaPicker=(()=>{
 const dialog=el('dialog','builder-media-dialog'),heading=el('h2','','انتخاب از کتابخانه رسانه'),form=el('form','builder-media-filter'),search=el('input',''),type=el('select',''),list=el('div','builder-media-list'),message=el('p','builder-media-status','برای انتخاب تصویر، کتابخانه را جست‌وجو کنید.'),pages=el('div','builder-media-pages'),close=el('button','builder-media-close','بستن');
 heading.id='builder-media-title';message.id='builder-media-description';dialog.setAttribute('aria-labelledby',heading.id);dialog.setAttribute('aria-describedby',message.id);
 search.type='search';search.maxLength=200;search.placeholder='جست‌وجو در نام یا متن جایگزین';search.setAttribute('aria-label','جست‌وجو در کتابخانه رسانه');
 [['','همه تصویرها'],['image/jpeg','JPEG'],['image/png','PNG'],['image/webp','WebP']].forEach(([value,label])=>{const option=el('option','',label);option.value=value;type.append(option);});
 type.setAttribute('aria-label','نوع تصویر');
 const submit=el('button','','جست‌وجو');submit.type='submit';form.append(search,type,submit);
 close.type='button';close.addEventListener('click',()=>dialog.close());
 dialog.append(heading,form,message,list,pages,close);
 document.body.append(dialog);
 let onSelect=null,opener=null,restoreFocus=true,requestSequence=0,searchTimer=0,requestController=null;
 const mediaEndpoint=(()=>{try{const endpoint=new URL(root.dataset.mediaPickerUrl,window.location.href);if(endpoint.origin!==window.location.origin||!endpoint.pathname.endsWith('/admin/media-picker.php')||endpoint.username||endpoint.password||endpoint.search||endpoint.hash)return null;return {origin:endpoint.origin,path:endpoint.pathname.replace(/\/admin\/media-picker\.php$/,'/media.php'),requestUrl:endpoint.href};}catch(_){return null;}})();
 const validMediaItem=item=>{
  if(!item||typeof item.id!=='string'||item.id.length<1||item.id.length>128||typeof item.url!=='string'||!mediaEndpoint||!['image/jpeg','image/png','image/webp'].includes(item.mime_type)||typeof item.name!=='string'||item.name.length>255||typeof item.alt_text!=='string'||item.alt_text.length>500||!Number.isSafeInteger(item.width)||item.width<0||item.width>100000||!Number.isSafeInteger(item.height)||item.height<0||item.height>100000)return false;
  try{const url=new URL(item.url,window.location.href);return url.origin===mediaEndpoint.origin&&url.pathname===mediaEndpoint.path&&url.searchParams.size===1&&url.searchParams.getAll('id').length===1&&url.searchParams.get('id')===item.id&&!url.hash;}catch(_){return false;}
 };
 const load=async(page=1)=>{
  window.clearTimeout(searchTimer);searchTimer=0;
  if(!mediaEndpoint){message.textContent='مسیر امن کتابخانه رسانه پیکربندی نشده است.';return;}
  const sequence=++requestSequence;requestController?.abort();requestController=new AbortController();message.textContent='در حال دریافت تصاویر…';list.replaceChildren();pages.replaceChildren();
  const params=new URLSearchParams({page:String(Number.isSafeInteger(page)&&page>0?Math.min(page,100000):1),q:utf8Prefix(search.value,200),type:type.value});
  try{
   const response=await fetch(mediaEndpoint.requestUrl+'?'+params.toString(),{credentials:'same-origin',cache:'no-store',signal:requestController.signal,headers:{Accept:'application/json'}});
   if(!response.ok||response.redirected)throw new Error('media picker request failed or redirected');
   if((response.headers.get('content-type')||'').split(';',1)[0].trim().toLowerCase()!=='application/json')throw new Error('unexpected media picker content type');
   const result=await response.json();
   if(sequence!==requestSequence)return;
   if(!result||!Array.isArray(result.items)||result.items.length>36||!result.items.every(validMediaItem)||!Number.isSafeInteger(result.total)||result.total<0||!Number.isSafeInteger(result.page)||result.page<1||!Number.isSafeInteger(result.total_pages)||result.total_pages!==Math.max(1,Math.ceil(result.total/36))||result.page>result.total_pages||result.items.length>result.total)throw new Error('invalid media picker response');
   message.textContent=result.total?result.total+' تصویر در کتابخانه':'تصویری مطابق جست‌وجو پیدا نشد.';
   result.items.forEach(item=>{
    const nameText=typeof item.name==='string'?item.name.slice(0,255):'تصویر بدون نام';
    const width=Number.isSafeInteger(item.width)&&item.width>=0&&item.width<=100000?item.width:0;
    const height=Number.isSafeInteger(item.height)&&item.height>=0&&item.height<=100000?item.height:0;
    const card=el('article','builder-media-item'),image=el('img',''),name=el('p','builder-media-name',nameText),meta=el('p','builder-media-meta',width&&height?width+' × '+height+' پیکسل':'');image.src=item.url;image.alt=typeof item.alt_text==='string'?item.alt_text.slice(0,500):'';image.loading='lazy';
    image.addEventListener('error',()=>{image.hidden=true;image.alt='پیش‌نمایش تصویر در دسترس نیست';});
    const choose=el('button','','انتخاب تصویر');choose.type='button';choose.addEventListener('click',()=>{restoreFocus=false;dialog.close();onSelect?.(item);});
    card.append(image,name,meta,choose);list.append(card);
   });
   if(result.total_pages>1){
    const previous=el('button','','صفحه قبل');previous.type='button';previous.disabled=result.page<=1;previous.addEventListener('click',()=>load(result.page-1));
    const current=el('span','',result.page+' از '+result.total_pages);
    const next=el('button','','صفحه بعد');next.type='button';next.disabled=result.page>=result.total_pages;next.addEventListener('click',()=>load(result.page+1));
    pages.append(previous,current,next);
   }
  }catch(error){if(sequence!==requestSequence||error.name==='AbortError')return;message.textContent='دریافت کتابخانه رسانه ناموفق بود. دسترسی و اتصال را بررسی کنید.';}
 };
 form.addEventListener('submit',event=>{event.preventDefault();load(1);});
 search.addEventListener('input',()=>{window.clearTimeout(searchTimer);searchTimer=window.setTimeout(()=>load(1),250);});
 type.addEventListener('change',()=>load(1));
 dialog.addEventListener('close',()=>{requestSequence++;requestController?.abort();window.clearTimeout(searchTimer);if(restoreFocus&&opener?.isConnected)opener.focus();restoreFocus=true;opener=null;});
 return callback=>{onSelect=callback;opener=document.activeElement instanceof HTMLElement?document.activeElement:null;restoreFocus=true;search.value='';type.value='';dialog.showModal();load(1);search.focus();};
})();
const chooseMediaForSection=i=>mediaPicker(item=>{
 if(!data.sections[i])return;
 const image=validImage(item?.url);
 if(!image){status.textContent='نشانی تصویر انتخاب‌شده معتبر نیست؛ تصویر قبلی حفظ شد.';return;}
 data.sections[i].image_url=image;
 data.sections[i].image_alt=typeof item.alt_text==='string'?item.alt_text.slice(0,500):'';
 sync();render();canvas.querySelector('[data-section-index="'+i+'"] img')?.focus();
});
const renderOutline=()=>{
 outline.replaceChildren();
 data.sections.forEach((s,i)=>{
  const li=el('li',i===selected?'builder-outline-item is-selected':'builder-outline-item');
  const b=el('button','builder-outline-link',(i+1)+'. '+(s.heading||'بدون عنوان'));b.type='button';b.setAttribute('aria-pressed',String(i===selected));b.setAttribute('aria-label','انتخاب سکشن '+(i+1)+': '+(s.heading||'بدون عنوان'));
  b.addEventListener('click',()=>{selected=i;render();canvas.querySelector('[data-section-index="'+i+'"]')?.scrollIntoView({behavior:'smooth',block:'center'});});
  li.append(b);outline.append(li);
 });
};
const reorder=(from,to)=>{if(from<0||from>=data.sections.length||to<0||to>=data.sections.length||from===to)return;const [item]=data.sections.splice(from,1);data.sections.splice(to,0,item);selected=to;sync();render();canvas.querySelector('[data-section-index="'+to+'"]')?.focus();};
const move=(i,d)=>reorder(i,i+d);
let contextMenu=null,contextMenuCleanup=null,contextInvoker=null,longPressTimer=0,longPressTriggered=false,longPressPointerId=null,longPressStartX=0,longPressStartY=0;
const cancelLongPress=()=>{window.clearTimeout(longPressTimer);longPressTimer=0;longPressPointerId=null;longPressTriggered=false;};
window.addEventListener('blur',cancelLongPress);
document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='hidden')cancelLongPress();});
const closeContextMenu=(restoreFocus=true)=>{if(contextMenuCleanup){contextMenuCleanup();contextMenuCleanup=null;}contextMenu?.remove();contextMenu=null;if(restoreFocus&&contextInvoker?.isConnected)contextInvoker.focus();contextInvoker=null;longPressTriggered=false;};
const openContextMenu=(index,x,y)=>{
 if(!data.sections[index])return;
 closeContextMenu(false);contextInvoker=canvas.querySelector('[data-section-index="'+index+'"]');selected=index;renderOutline();
 const menu=el('div','builder-context-menu');menu.setAttribute('role','menu');menu.setAttribute('aria-label','عملیات سکشن');
 const actions=[
  ['تکثیر سکشن',()=>{if(data.sections.length>=50){status.textContent='حداکثر ۵۰ سکشن مجاز است.';return;}data.sections.splice(index+1,0,JSON.parse(JSON.stringify(data.sections[index])));selected=index+1;sync();render();canvas.querySelector('[data-section-index="'+selected+'"]')?.focus();}],
  ['انتقال به بالا',()=>{if(index>0)reorder(index,index-1);}],
  ['انتقال به پایین',()=>{if(index<data.sections.length-1)reorder(index,index+1);}],
  ['حذف سکشن',()=>{if(confirm('این سکشن حذف شود؟')){data.sections.splice(index,1);selected=Math.min(index,data.sections.length-1);sync();render();const next=canvas.querySelector('[data-section-index="'+selected+'"]');if(next)next.focus();else buttons[0]?.focus();}}]
 ];
 actions.forEach(([label,action],i)=>{const button=el('button',i===3?'is-danger':'',label);button.type='button';button.setAttribute('role','menuitem');button.disabled=(i===1&&index===0)||(i===2&&index===data.sections.length-1)||(i===3&&data.sections.length===0);button.addEventListener('click',()=>{closeContextMenu();action();});menu.append(button);});
 document.body.append(menu);contextMenu=menu;
 const left=Math.max(8,Math.min(x,window.innerWidth-menu.offsetWidth-8)),top=Math.max(8,Math.min(y,window.innerHeight-menu.offsetHeight-8));
 menu.style.left=left+'px';menu.style.top=top+'px';
 const first=menu.querySelector('button');first?.focus();
 const outside=event=>{if(!menu.contains(event.target))closeContextMenu(false);};
 const keydown=event=>{
  if(event.key==='Escape'){event.preventDefault();closeContextMenu();return;}
  const items=Array.from(menu.querySelectorAll('button:not(:disabled)'));
  if(!items.length)return;
  const current=items.indexOf(document.activeElement);
  if(event.key==='Tab'){
   if(current===-1){event.preventDefault();(event.shiftKey?items[items.length-1]:items[0]).focus();}
   else if(event.shiftKey&&current===0){event.preventDefault();items[items.length-1].focus();}
   else if(!event.shiftKey&&current===items.length-1){event.preventDefault();items[0].focus();}
   return;
  }
  if(!['ArrowDown','ArrowUp','Home','End'].includes(event.key))return;
  event.preventDefault();
  const target=event.key==='Home'?0:event.key==='End'?items.length-1:event.key==='ArrowDown'?(current+1+items.length)%items.length:(current-1+items.length)%items.length;
  items[target].focus();
 };
 const cleanup=()=>{document.removeEventListener('pointerdown',outside,true);document.removeEventListener('keydown',keydown,true);};
 contextMenuCleanup=cleanup;
 document.addEventListener('pointerdown',outside,true);document.addEventListener('keydown',keydown,true);
};
const render=()=>{
 canvas.replaceChildren();
 if(!data.sections.length){const empty=el('div','builder-empty');empty.append(el('strong','','صفحه هنوز سکشنی ندارد.'),el('p','','از دکمه‌های بالا یک سکشن اضافه کنید؛ پیش‌نمایش بلافاصله ساخته می‌شود.'));canvas.append(empty);}
 let hasPrimaryHeading=false;
 data.sections.forEach((s,i)=>{
  const card=el('section','builder-section palette-'+s.palette+(s.type==='hero'?' is-hero':'')+(s.type==='image_text'?' image-'+s.image_position:'')+(s.type==='cards'?' is-cards':''));card.dataset.sectionIndex=String(i);card.setAttribute('aria-label','سکشن '+(i+1));card.setAttribute('aria-haspopup','menu');card.tabIndex=0;
  const tools=el('div','builder-section-tools');tools.append(el('span','builder-section-name',(i+1)+' · '+(s.type==='hero'?'معرفی':s.type==='image_text'?'متن و تصویر':s.type==='cards'?'کارت‌ها':s.type==='html'?'HTML واردشده':'متن')));
  const drag=el('button','builder-tool-button builder-drag-handle','جابجایی');drag.type='button';drag.draggable=true;drag.setAttribute('aria-label','کشیدن برای جابه‌جایی سکشن '+(i+1));drag.title='برای جابه‌جایی، بکشید و رها کنید';
  drag.addEventListener('dragstart',event=>{if(!event.dataTransfer){draggedSectionIndex=-1;return;}draggedSectionIndex=i;event.dataTransfer.setData('text/plain',String(i));event.dataTransfer.effectAllowed='move';card.classList.add('is-dragging');});
  drag.addEventListener('dragend',()=>{draggedSectionIndex=-1;card.classList.remove('is-dragging');canvas.querySelectorAll('.is-drop-target').forEach(node=>node.classList.remove('is-drop-target'));});
  card.addEventListener('dragover',event=>{if(draggedSectionIndex<0||!Array.from(event.dataTransfer?.types||[]).includes('text/plain'))return;event.preventDefault();event.dataTransfer.dropEffect='move';card.classList.add('is-drop-target');});
  card.addEventListener('dragleave',event=>{if(!card.contains(event.relatedTarget))card.classList.remove('is-drop-target');});
  card.addEventListener('drop',event=>{if(draggedSectionIndex<0)return;event.preventDefault();card.classList.remove('is-drop-target');const from=Number(event.dataTransfer?.getData('text/plain'));if(Number.isInteger(from)&&from===draggedSectionIndex&&from!==i)reorder(from,i);draggedSectionIndex=-1;});
  drag.addEventListener('click',()=>{selected=i;renderOutline();status.textContent='برای جابه‌جایی، دکمه‌های بالا و پایین یا کشیدن این دستگیره را استفاده کنید.';});
  tools.append(drag);
  card.addEventListener('contextmenu',event=>{event.preventDefault();openContextMenu(i,event.clientX,event.clientY);});
  card.addEventListener('pointerdown',event=>{if(event.pointerType!=='touch'||event.target.closest('button,input,select,a'))return;longPressTriggered=false;longPressPointerId=event.pointerId;longPressStartX=event.clientX;longPressStartY=event.clientY;window.clearTimeout(longPressTimer);longPressTimer=window.setTimeout(()=>{openContextMenu(i,longPressStartX,longPressStartY);longPressTriggered=true;},550);});
  card.addEventListener('pointermove',event=>{if(event.pointerType!=='touch'||event.pointerId!==longPressPointerId)return;if(Math.hypot(event.clientX-longPressStartX,event.clientY-longPressStartY)>10){window.clearTimeout(longPressTimer);longPressPointerId=null;}});
  ['pointerup','pointercancel','pointerleave'].forEach(name=>card.addEventListener(name,()=>{window.clearTimeout(longPressTimer);longPressTimer=0;longPressPointerId=null;if(name==='pointercancel')longPressTriggered=false;}));
  card.addEventListener('click',event=>{if(longPressTriggered){event.preventDefault();event.stopPropagation();longPressTriggered=false;}});
  card.addEventListener('keydown',event=>{if((event.shiftKey&&event.key==='F10')||event.key==='ContextMenu'){event.preventDefault();const rect=card.getBoundingClientRect();openContextMenu(i,rect.left+24,rect.top+24);}});

  [['بالا',-1],['پایین',1]].forEach(([label,delta])=>{const b=el('button','builder-tool-button',label);b.type='button';b.disabled=i+delta<0||i+delta>=data.sections.length;b.setAttribute('aria-label','انتقال سکشن '+(i+1)+(delta<0?' به بالا':' به پایین'));b.addEventListener('click',()=>move(i,delta));tools.append(b);});
  const remove=el('button','builder-tool-button is-danger','حذف');remove.type='button';remove.setAttribute('aria-label','حذف سکشن '+(i+1));remove.addEventListener('click',()=>{if(confirm('این سکشن حذف شود؟')){data.sections.splice(i,1);selected=Math.min(i,data.sections.length-1);sync();render();const next=canvas.querySelector('[data-section-index="'+selected+'"]');(next||buttons[0])?.focus();}});tools.append(remove);card.append(tools);
  if(s.type==='html'){
   const frame=el('iframe','builder-html-preview');frame.setAttribute('sandbox','allow-same-origin');frame.setAttribute('title','پیش‌نمایش و ویرایش دیداری سکشن '+(i+1));frame.srcdoc='<!doctype html><html><head>'+importedStyles+'</head><body>'+s.html+'</body></html>';
   frame.addEventListener('load',()=>{try{const doc=frame.contentDocument;if(!doc)return;doc.querySelectorAll('h1,h2,h3,h4,h5,h6,p,span,strong,b,em,li,button,a,figcaption,small').forEach(node=>{node.contentEditable='true';node.addEventListener('input',()=>{const updated=doc.body.innerHTML;if(utf8Bytes(updated)<=1048576){s.html=updated;sync();}else status.textContent='حجم کد سکشن بیش از یک مگابایت است.';});});doc.addEventListener('click',event=>{const image=event.target instanceof Element?event.target.closest('img'):null;if(!image)return;event.preventDefault();mediaPicker(item=>{const url=validImage(item?.url);if(!url){status.textContent='نشانی تصویر انتخاب‌شده معتبر نیست.';return;}image.src=url;image.alt=typeof item.alt_text==='string'?item.alt_text:'';const updated=doc.body.innerHTML;if(utf8Bytes(updated)<=1048576){s.html=updated;sync();}});});}catch(_){status.textContent='ویرایش دیداری این سکشن در مرورگر در دسترس نیست؛ از ویرایش کد سکشن استفاده کنید.';}});
   const details=el('details','builder-html-edit'),summary=el('summary','','ویرایش کد همین سکشن'),code=el('textarea','builder-html-code');code.value=s.html;code.spellcheck=false;code.addEventListener('input',()=>{if(utf8Bytes(code.value)>1048576){status.textContent='حجم کد سکشن بیش از یک مگابایت است.';return;}s.html=code.value;frame.srcdoc='<!doctype html><html><head>'+importedStyles+'</head><body>'+s.html+'</body></html>';sync();});details.append(summary,code);card.append(frame,details);canvas.append(card);return;
  }
  const body=el('div','builder-section-body');
  const eyebrow=el('div','builder-eyebrow',s.eyebrow||'عنوان کوچک');eyebrow.contentEditable='true';eyebrow.setAttribute('role','textbox');eyebrow.setAttribute('aria-multiline','true');eyebrow.setAttribute('aria-label','عنوان کوچک سکشن');eyebrow.dataset.field='eyebrow';
  const headingTag=s.heading&&!hasPrimaryHeading?'h1':'h2';if(s.heading)hasPrimaryHeading=true;const heading=el(headingTag,'builder-heading',s.heading);heading.contentEditable='true';heading.setAttribute('role','textbox');heading.setAttribute('aria-multiline','true');heading.setAttribute('aria-label','عنوان سکشن');heading.dataset.field='heading';
  const copy=el('p','builder-copy',s.body);copy.contentEditable='true';copy.setAttribute('role','textbox');copy.setAttribute('aria-multiline','true');copy.setAttribute('aria-label','متن سکشن');copy.dataset.field='body';
  [eyebrow,heading,copy].forEach(n=>{n.addEventListener('focus',()=>{selected=i;renderOutline();});n.addEventListener('input',()=>setField(i,n.dataset.field,n.textContent||'',n));n.addEventListener('keydown',event=>{if(event.key!=='Enter'||event.isComposing)return;const selection=window.getSelection();if(!selection||!selection.rangeCount)return;const range=selection.getRangeAt(0);if(!n.contains(range.startContainer)||!n.contains(range.endContainer))return;event.preventDefault();range.deleteContents();const node=document.createTextNode('\n');range.insertNode(node);range.setStartAfter(node);range.collapse(true);selection.removeAllRanges();selection.addRange(range);n.dispatchEvent(new InputEvent('input',{bubbles:true,inputType:'insertLineBreak',data:'\n'}));});n.addEventListener('paste',event=>{const selection=window.getSelection();if(!selection||!selection.rangeCount)return;const range=selection.getRangeAt(0);if(!n.contains(range.startContainer)||!n.contains(range.endContainer))return;const text=event.clipboardData?.getData('text/plain')||'';event.preventDefault();range.deleteContents();const node=document.createTextNode(text);range.insertNode(node);range.setStartAfter(node);range.collapse(true);selection.removeAllRanges();selection.addRange(range);n.dispatchEvent(new InputEvent('input',{bubbles:true,inputType:'insertFromPaste',data:text}));});n.addEventListener('drop',event=>{const selection=window.getSelection();if(!selection||!selection.rangeCount)return;const range=selection.getRangeAt(0);if(!n.contains(range.startContainer)||!n.contains(range.endContainer))return;const transfer=event.dataTransfer;if(!transfer)return;if(!Array.from(transfer.types||[]).includes('text/plain')){if(transfer.files?.length)event.preventDefault();return;}const text=transfer.getData('text/plain');event.preventDefault();range.deleteContents();const node=document.createTextNode(text);range.insertNode(node);range.setStartAfter(node);range.collapse(true);selection.removeAllRanges();selection.addRange(range);n.dispatchEvent(new InputEvent('input',{bubbles:true,inputType:'insertFromDrop',data:text}));});});
  body.append(eyebrow,heading,copy);
  if(s.type==='cards'){
   card.append(body);
   const grid=el('div','builder-cards columns-'+s.columns);
   s.items.forEach((item,j)=>{
    const article=el('article','builder-card'),cardHeading=el('h3','builder-card-heading',item.title),cardCopy=el('p','builder-card-copy',item.body);
    [[cardHeading,'title',240],[cardCopy,'body',3000]].forEach(([node,key,limit])=>{node.contentEditable='true';node.setAttribute('role','textbox');node.setAttribute('aria-multiline','true');node.setAttribute('aria-label',(key==='title'?'عنوان':'متن')+' کارت '+(j+1));node.addEventListener('input',()=>{const value=node.textContent||'';if(utf8Bytes(value)>limit){node.textContent=item[key];status.textContent='حجم متن کارت از حد مجاز بیشتر است؛ مقدار قبلی حفظ شد.';return;}item[key]=value;sync();});});
    const removeCard=el('button','builder-card-remove','حذف کارت');removeCard.type='button';removeCard.disabled=s.items.length<=1;removeCard.addEventListener('click',()=>{if(s.items.length<=1)return;s.items.splice(j,1);sync();render();});
    article.append(cardHeading,cardCopy,removeCard);grid.append(article);
   });
   const addCard=el('button','builder-card-add','افزودن کارت');addCard.type='button';addCard.disabled=s.items.length>=6;addCard.addEventListener('click',()=>{if(s.items.length>=6)return;s.items.push({title:'عنوان کارت جدید',body:'توضیح این کارت را وارد کنید.'});sync();render();});
   card.append(grid,addCard);
  }else if(s.type==='image_text'){
   const wrap=el('div','builder-image-wrap'),src=validImage(s.image_url);
   if(src){const img=el('img','builder-image');img.src=src;img.alt=s.image_alt||'';img.loading='lazy';img.tabIndex=0;img.setAttribute('role','button');img.setAttribute('aria-label','جایگزینی تصویر از کتابخانه رسانه');const editImageUrl=()=>chooseMediaForSection(i);img.addEventListener('click',editImageUrl);img.addEventListener('keydown',event=>{if(event.key==='Enter'||event.key===' '){event.preventDefault();editImageUrl();}});img.addEventListener('error',()=>{img.hidden=true;if(!wrap.querySelector('.builder-image-error')){const fallback=el('button','builder-image-error','تصویر بارگذاری نشد؛ برای انتخاب تصویر جایگزین کلیک کنید');fallback.type='button';fallback.setAttribute('aria-live','polite');fallback.setAttribute('aria-atomic','true');fallback.addEventListener('click',editImageUrl);wrap.insertBefore(fallback,img.nextSibling);}});img.addEventListener('load',()=>{img.hidden=false;wrap.querySelector('.builder-image-error')?.remove();});wrap.append(img);if(s.image_caption!=='')wrap.append(el('figcaption','builder-image-caption',s.image_caption));}
   else{const placeholder=el('button','builder-image-placeholder','برای افزودن تصویر از کتابخانه کلیک کنید');placeholder.type='button';placeholder.addEventListener('click',()=>chooseMediaForSection(i));wrap.append(placeholder);}
   const altLabel=el('label','builder-image-alt-label','متن جایگزین تصویر'),altInput=el('input','builder-image-input');altInput.type='text';altInput.maxLength=500;altInput.value=s.image_alt;altInput.placeholder='توضیح کوتاه و معنادار برای تصویر';altInput.setAttribute('aria-label','متن جایگزین تصویر');altInput.addEventListener('input',()=>{if(!setField(i,'image_alt',altInput.value,altInput))return;const imageNode=wrap.querySelector('img');if(imageNode)imageNode.alt=altInput.value;});altLabel.append(altInput);
   const captionLabel=el('label','builder-image-alt-label','زیرنویس تصویر'),captionInput=el('input','builder-image-input');captionInput.type='text';captionInput.maxLength=1000;captionInput.value=s.image_caption;captionInput.placeholder='زیرنویس نمایشی تصویر (اختیاری)';captionInput.setAttribute('aria-label','زیرنویس تصویر');captionInput.addEventListener('input',()=>{const value=captionInput.value;if(!setField(i,'image_caption',value,captionInput))return;let captionNode=wrap.querySelector('.builder-image-caption');if(value===''){captionNode?.remove();}else if(captionNode){captionNode.textContent=value;}else if(wrap.querySelector('img')){captionNode=el('figcaption','builder-image-caption',value);wrap.insertBefore(captionNode,altLabel);}});captionLabel.append(captionInput);
   const chooseImage=el('button','builder-image-choose','انتخاب از کتابخانه رسانه');chooseImage.type='button';chooseImage.addEventListener('click',()=>{if(!sourceInvalid)chooseMediaForSection(i);});
   wrap.append(chooseImage,altLabel,captionLabel);card.append(wrap,body);
  }else if(s.type!=='cards')card.append(body);
  const options=el('div','builder-section-options'),paletteLabel=el('label','','زمینه'),palette=el('select','');
  [['light','روشن'],['muted','خاکستری روشن'],['dark','تیره']].forEach(pair=>{const o=el('option','',pair[1]);o.value=pair[0];palette.append(o);});
  palette.value=s.palette;palette.addEventListener('change',()=>{setField(i,'palette',palette.value);render();});paletteLabel.append(palette);options.append(paletteLabel);
  if(s.type==='image_text'){const label=el('label','','جایگاه تصویر'),position=el('select','');[['right','راست'],['left','چپ']].forEach(pair=>{const o=el('option','',pair[1]);o.value=pair[0];position.append(o);});position.value=s.image_position;position.addEventListener('change',()=>{setField(i,'image_position',position.value);render();});label.append(position);options.append(label);}
  if(s.type==='cards'){const label=el('label','','تعداد ستون‌ها'),columns=el('select','');[[2,'دو ستون'],[3,'سه ستون'],[4,'چهار ستون']].forEach(([value,text])=>{const option=el('option','',text);option.value=String(value);columns.append(option);});columns.value=String(s.columns);columns.addEventListener('change',()=>{s.columns=Number(columns.value);sync();render();});label.append(columns);options.append(label);}
  card.append(options);card.addEventListener('click',()=>{if(selected!==i){selected=i;renderOutline();}});card.addEventListener('keydown',event=>{if(event.target!==card)return;if(event.key==='Enter'||event.key===' '){event.preventDefault();selected=i;renderOutline();}});canvas.append(card);
 });
 renderOutline();
};
canvas.addEventListener('focusout',event=>{if(!canvas.contains(event.relatedTarget))render();});
try{if(utf8Bytes(source.value)>maxSourceBytes)throw new Error('حجم محتوای JSON از پنج مگابایت بیشتر است.');data=normalize(JSON.parse(source.value));}catch(error){data=normalize({sections:[]});sourceInvalid=true;status.textContent=error instanceof Error?error.message:'ساختار JSON معتبر نیست؛ ابتدا آن را اصلاح کنید.';stopServerPreview('برای نمایش پیش‌نمایش، ابتدا ساختار JSON را اصلاح کنید.');}
if(!sourceInvalid){const firstHtml=data.sections.find(section=>section.type==='html');if(firstHtml){const styleDoc=new DOMParser().parseFromString(firstHtml.html,'text/html');importedStyles=Array.from(styleDoc.head.querySelectorAll('link[rel="stylesheet"][href]')).map(node=>node.outerHTML).join('\\n');}}
titleInput?.addEventListener('input',()=>{if(sourceInvalid)return;data.title=titleInput.value;sync();});
buttons.forEach(b=>b.addEventListener('click',()=>{if(sourceInvalid){status.textContent='ابتدا ساختار JSON نامعتبر را اصلاح کنید.';return;}if(data.sections.length>=50){status.textContent='حداکثر ۵۰ سکشن در هر محتوا مجاز است.';return;}const type=b.dataset.addSection;if(!allowed.has(type))return;const section={type,eyebrow:type==='hero'?'معرفی':'',heading:type==='hero'?'عنوان اصلی صفحه':'عنوان بخش',body:'متن این بخش را انتخاب کنید و همین‌جا ویرایش کنید.',image_url:'',image_alt:'',image_position:'right',palette:'light'};if(type==='cards'){section.columns=3;section.items=[{title:'عنوان اول',body:'توضیح کارت اول.'},{title:'عنوان دوم',body:'توضیح کارت دوم.'},{title:'عنوان سوم',body:'توضیح کارت سوم.'}];}data.sections.push(section);selected=data.sections.length-1;sync();render();canvas.lastElementChild?.scrollIntoView({behavior:'smooth',block:'center'});}));
source.addEventListener('change',()=>{try{if(utf8Bytes(source.value)>maxSourceBytes)throw new Error('حجم محتوای JSON از پنج مگابایت بیشتر است.');data=normalize(JSON.parse(source.value));sourceInvalid=false;status.textContent='ساختار پیشرفته بارگذاری شد.';sync();render();}catch(error){sourceInvalid=true;status.textContent=error instanceof Error?error.message:'ساختار JSON معتبر نیست؛ قبل از ذخیره آن را اصلاح کنید.';stopServerPreview('پیش‌نمایش متوقف شد؛ ابتدا خطای ساختار JSON را اصلاح کنید.');}});
source.form.addEventListener('submit',event=>{try{if(htmlEditor&&!htmlEditor.closest('.builder-html-label').hidden){const parsed=new DOMParser().parseFromString(htmlEditor.value,'text/html');const styleNodes=Array.from(parsed.head.querySelectorAll('link[rel="stylesheet"][href]'));importedStyles=styleNodes.map(node=>node.outerHTML).join('\n');const nodes=[];const collect=node=>{const tag=node.tagName?.toLowerCase();if(!tag||['script','noscript'].includes(tag))return;if(['section','header','footer','nav'].includes(tag)){nodes.push(node);return;}const children=Array.from(node.children||[]);if(children.some(child=>['section','header','footer','nav'].includes(child.tagName.toLowerCase())||child.querySelector('section,header,footer,nav'))){children.forEach(collect);}else{nodes.push(node);}};Array.from(parsed.body.children).forEach(collect);if(!nodes.length||nodes.length>50)throw new Error('تعداد سکشن‌های HTML باید بین ۱ تا ۵۰ باشد.');data.sections=nodes.map((node,index)=>({type:'html',html:(index===0?importedStyles:'')+node.outerHTML}));source.value=JSON.stringify(data,null,2);}if(utf8Bytes(source.value)>maxSourceBytes)throw new Error('حجم محتوای JSON از پنج مگابایت بیشتر است.');data=normalize(JSON.parse(source.value));sourceInvalid=false;sync();stopServerPreview('فرم در حال ارسال است؛ پیش‌نمایش زنده متوقف شد.');}catch(error){event.preventDefault();sourceInvalid=true;status.textContent=error instanceof Error?error.message:'ساختار JSON معتبر نیست؛ ابتدا آن را اصلاح کنید.';stopServerPreview('پیش‌نمایش متوقف شد؛ ابتدا خطای ساختار JSON را اصلاح کنید.');}});
if(!sourceInvalid)source.value=JSON.stringify(data,null,2);
const htmlFromSections=()=>data.sections.map(section=>section.type==='html'?section.html:'<section><h2>'+String(section.heading||'').replace(/[&<>\"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','\"':'&quot;'}[c]))+'</h2><p>'+String(section.body||'').replace(/[&<>]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;'}[c]))+'</p></section>').join('\\n');
const setMode=mode=>{const code=mode==='code';canvas.hidden=code;outline.hidden=code;root.querySelector('.builder-toolbar').hidden=code;htmlEditor.closest('.builder-html-label').hidden=!code;htmlEditor.hidden=false;visualMode?.setAttribute('aria-pressed',String(!code));codeMode?.setAttribute('aria-pressed',String(code));if(code){htmlEditor.value=htmlFromSections();htmlEditor.focus();status.textContent='کد کامل HTML را ویرایش کنید؛ سپس برای تفکیک سکشن‌ها به حالت دیداری برگردید.';}else{try{const raw=htmlEditor.value;if(utf8Bytes(raw)>maxSourceBytes)throw new Error('حجم HTML از پنج مگابایت بیشتر است.');const parsed=new DOMParser().parseFromString(raw,'text/html');if(parsed.querySelector('parsererror'))throw new Error('ساختار HTML قابل‌خواندن نیست.');const styleNodes=Array.from(parsed.head.querySelectorAll('link[rel="stylesheet"][href]'));importedStyles=styleNodes.map(node=>node.outerHTML).join('\n');
const nodes=[];const collect=node=>{const tag=node.tagName?.toLowerCase();if(!tag||['script','noscript'].includes(tag))return;if(['section','header','footer','nav'].includes(tag)){nodes.push(node);return;}const children=Array.from(node.children||[]);if(children.some(child=>['section','header','footer','nav'].includes(child.tagName.toLowerCase())||child.querySelector('section,header,footer,nav'))){children.forEach(collect);}else{nodes.push(node);}};Array.from(parsed.body.children).forEach(collect);
if(!nodes.length)throw new Error('HTML شامل سکشن یا عنصر قابل‌نمایشی نیست.');
const sections=nodes.map((node,index)=>({type:'html',html:(index===0?importedStyles:'')+node.outerHTML}));if(sections.length>50)throw new Error('حداکثر ۵۰ سکشن مجاز است.');data.sections=sections;sourceInvalid=false;selected=0;sync();render();status.textContent='HTML به '+sections.length+' سکشن مستقل تقسیم شد. هر سکشن پیش‌نمایش و کادر ویرایش کد جداگانه دارد.';}catch(error){status.textContent=error instanceof Error?error.message:'HTML معتبر نیست.';setMode('code');}}};
visualMode?.addEventListener('click',()=>setMode('visual'));codeMode?.addEventListener('click',()=>setMode('code'));
render();
previewDetails?.addEventListener('toggle',()=>{if(previewDetails.open){scheduleServerPreview();}else{stopServerPreview('پیش‌نمایش بسته است؛ برای کاهش درخواست‌ها هنگام بازکردن دوباره به‌روزرسانی می‌شود.');}});
if(previewDetails?.open)scheduleServerPreview();
})();