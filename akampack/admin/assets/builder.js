(() => {
'use strict';
// Background controls use a single media element and report the active section background explicitly.
const root=document.querySelector('[data-content-builder]'),source=document.querySelector('[name="source_json"]'),titleInput=document.querySelector('[name="title"]');
if(!root||!source||!source.form)return;
const canvas=root.querySelector('[data-builder-canvas]'),outline=root.querySelector('[data-builder-outline]'),structure=root.querySelector('.builder-structure'),status=root.querySelector('[data-builder-status]')||document.createElement('p'),htmlEditor=root.querySelector('[data-html-source]'),visualMode=document.querySelector('[data-mode-visual]'),codeMode=document.querySelector('[data-mode-code]');
const buttons=root.querySelectorAll('[data-add-section]'),allowed=new Set(['hero','text','image_text','cards','html']);
const utf8Bytes=value=>new TextEncoder().encode(value).length,maxSourceBytes=5242880;
const utf8Prefix=(value,maxBytes)=>{let result='',bytes=0;for(const character of value){const size=utf8Bytes(character);if(bytes+size>maxBytes)break;result+=character;bytes+=size;}return result;};
let data={},selected=-1,importedStyles='';
const sectionKeys=new WeakMap();let sectionKeySequence=0;
const sectionRegistry=window.CMSVisualPreview.createSectionRegistry();
const sectionKey=section=>{if(!section||typeof section!=='object')return '';let key=sectionKeys.get(section);if(!key){key='section-'+(++sectionKeySequence);sectionKeys.set(section,key);}return key;};
const el=(tag,cls,txt)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(txt!==undefined)n.textContent=txt;return n;};
const collectHeadStyles=doc=>Array.from(doc.head.querySelectorAll('link[rel="stylesheet"][href],style')).map(node=>node.outerHTML).join('\n');
const previewMarkup=raw=>{
 const parsed=new DOMParser().parseFromString('<!doctype html><html><head></head><body>'+raw+'</body></html>','text/html');
 parsed.querySelectorAll('script,noscript,iframe,frame,frameset,object,embed,portal,form,meta,base').forEach(node=>node.remove());
 parsed.querySelectorAll('link').forEach(node=>{
  const href=node.getAttribute('href')||'';
  try{const url=new URL(href,window.location.href);if(node.rel.toLowerCase()!=='stylesheet'||url.origin!==window.location.origin||url.username||url.password||url.hash)node.remove();else node.setAttribute('href',url.pathname+url.search);}catch(_){node.remove();}
 });
 parsed.querySelectorAll('*').forEach(node=>{
  Array.from(node.attributes).forEach(attribute=>{
   const name=attribute.name.toLowerCase(),value=attribute.value.trim();
   if(name.startsWith('on')||['srcdoc','action','formaction','target','ping','autofocus'].includes(name)||/^javascript:/i.test(value)||/^data:/i.test(value)&&!['src'].includes(name))node.removeAttribute(attribute.name);
  });
 });
 return parsed.body.innerHTML;
};
const parsePageSections=raw=>{
 if(typeof raw!=='string'||utf8Bytes(raw)>maxSourceBytes)throw new Error('حجم HTML از پنج مگابایت بیشتر است.');
 const parsed=new DOMParser().parseFromString(raw,'text/html');
 if(parsed.querySelector('parsererror'))throw new Error('ساختار HTML قابل‌خواندن نیست.');
 const bodyStyles=Array.from(parsed.body.children).filter(node=>['style','link'].includes(node.tagName.toLowerCase())&&(node.tagName.toLowerCase()==='style'||node.getAttribute('rel')==='stylesheet')).map(node=>node.outerHTML).join('\n');
 const styles=[collectHeadStyles(parsed),bodyStyles].filter(Boolean).join('\n'),roots=[];
 const collect=node=>{
  if(!(node instanceof Element))return;
  const tag=node.tagName.toLowerCase();
  if(['script','noscript','iframe','object','embed'].includes(tag))return;
  if(tag==='section'){roots.push(node);return;}
  Array.from(node.children).forEach(collect);
 };
 Array.from(parsed.body.children).forEach(collect);
 if(!roots.length){
  const meaningful=Array.from(parsed.body.children).filter(node=>!['script','noscript','style','link','meta','base'].includes(node.tagName.toLowerCase()));
  meaningful.forEach(node=>{const section=parsed.createElement('section');section.append(node.cloneNode(true));roots.push(section);});
 }
 if(!roots.length)return [];
 /* Keep large hand-written HTML documents intact as one editable section. */
 if(roots.length>50)return [{type:'html',html:raw}];
 return roots.map((node,index)=>({type:'html',html:(index===0&&styles?styles+'\n':'')+node.outerHTML}));
};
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
 let featuredImage=null;
 if(value.featured_image!==undefined&&value.featured_image!==null){const item=value.featured_image;if(!item||typeof item!=='object'||Array.isArray(item)||Object.keys(item).some(key=>!['id','url','alt_text'].includes(key))||typeof item.id!=='string'||item.id.length<1||item.id.length>128||typeof item.url!=='string'||validImage(item.url)!==item.url||typeof item.alt_text!=='string'||utf8Bytes(item.alt_text)>500)throw new Error('اطلاعات تصویر شاخص معتبر نیست.');featuredImage={id:item.id,url:item.url,alt_text:item.alt_text};}
 const templateAssets=value.template_assets??null;
 if(templateAssets!==null&&templateAssets!=='akampack-home')throw new Error('قالب یا دارایی اختصاصی محتوا پشتیبانی نمی‌شود.');
 const sections=Object.prototype.hasOwnProperty.call(value,'sections')?value.sections:[];
 if(!Array.isArray(sections))throw new Error('فهرست سکشن‌ها باید آرایه باشد.');
 if(sections.length>50)throw new Error('حداکثر ۵۰ سکشن مجاز است.');
 const keys=new Set(['type','eyebrow','heading','body','image_url','image_alt','image_caption','video_url','video_poster','image_position','palette','items','columns','html']);
 const normalized=sections.map(s=>{
  if(!s||typeof s!=='object'||Array.isArray(s)||!allowed.has(s.type))throw new Error('نوع یا ساختار یکی از سکشن‌ها معتبر نیست.');
  if(Object.keys(s).some(k=>!keys.has(k)))throw new Error('یکی از سکشن‌ها دارای فیلد پشتیبانی‌نشده است.');
  if(s.type==='html'){if(Object.keys(s).some(k=>!['type','html'].includes(k))||typeof s.html!=='string'||!s.html.trim()||utf8Bytes(s.html)>maxSourceBytes)throw new Error('کد HTML سکشن نامعتبر یا بیش از پنج مگابایت است.');return {type:'html',html:s.html};}
  if(Object.prototype.hasOwnProperty.call(s,'html'))throw new Error('فیلد HTML فقط برای سکشن HTML مجاز است.');
  for(const [key,limit] of [['eyebrow',120],['heading',360],['body',20000],['image_url',2048],['image_alt',500],['image_caption',1000],['video_url',2048],['video_poster',2048]]){
   if(Object.prototype.hasOwnProperty.call(s,key)&&(typeof s[key]!=='string'||utf8Bytes(s[key])>limit))throw new Error('یکی از فیلدهای متنی سکشن نامعتبر یا بیش از حد طولانی است.');
  }
  const image=typeof s.image_url==='string'?s.image_url:'';
  const video=typeof s.video_url==='string'?s.video_url:'';
  const poster=typeof s.video_poster==='string'?s.video_poster:'';
  const caption=Object.prototype.hasOwnProperty.call(s,'image_caption')?s.image_caption:'';
  if(image&&validImage(image)!==image)throw new Error('نشانی تصویر باید مسیر داخلی یا HTTPS معتبر باشد.');
  if(video&&validImage(video)!==video)throw new Error('نشانی ویدئو باید مسیر داخلی یا HTTPS معتبر باشد.');
  if(poster&&validImage(poster)!==poster)throw new Error('نشانی کاور ویدئو باید مسیر داخلی یا HTTPS معتبر باشد.');
  if(poster&&!video)throw new Error('برای ثبت کاور، ابتدا ویدئو را انتخاب کنید.');
  if(!['hero','image_text'].includes(s.type)&&(image||video||poster||caption))throw new Error('رسانه فقط برای سکشن معرفی یا تصویر و متن پشتیبانی می‌شود.');
  if(caption!==''&&(s.type!=='image_text'||!image))throw new Error('برای ثبت زیرنویس، ابتدا یک تصویر به سکشن تصویری اضافه کنید.');
  if(s.palette!==undefined&&!['light','muted','dark'].includes(s.palette))throw new Error('رنگ زمینه سکشن پشتیبانی نمی‌شود.');
  if(s.image_position!==undefined&&!['left','right'].includes(s.image_position))throw new Error('جایگاه تصویر پشتیبانی نمی‌شود.');
  let items=[],columns=3;
  if(s.type==='cards'){
   columns=s.columns??3;if(![2,3,4].includes(columns))throw new Error('تعداد ستون‌های کارت پشتیبانی نمی‌شود.');
   if(!Array.isArray(s.items)||s.items.length<1||s.items.length>6)throw new Error('بخش کارت‌ها باید بین یک تا شش کارت داشته باشد.');
   items=s.items.map(item=>{if(!item||typeof item!=='object'||Array.isArray(item)||Object.keys(item).some(k=>!['title','body'].includes(k))||typeof item.title!=='string'||typeof item.body!=='string'||utf8Bytes(item.title)>240||utf8Bytes(item.body)>3000)throw new Error('متن یکی از کارت‌ها معتبر یا در محدوده مجاز نیست.');return {title:item.title,body:item.body};});
  }else if(Object.prototype.hasOwnProperty.call(s,'items')||Object.prototype.hasOwnProperty.call(s,'columns'))throw new Error('تنظیمات کارت فقط برای سکشن کارت‌ها مجاز است.');
  return {type:s.type,eyebrow:s.eyebrow||'',heading:s.heading??'عنوان بخش',body:s.body||'',image_url:image,image_alt:Object.prototype.hasOwnProperty.call(s,'image_alt')?s.image_alt:(s.heading||''),image_caption:caption,video_url:video,video_poster:poster,image_position:s.image_position||'right',palette:s.palette||'light',...(s.type==='cards'?{items,columns}: {})};
 });
  if(normalized.length===0&&typeof value.body==='string'&&value.body.trim()!=='')normalized.push(...parsePageSections(value.body));
 return Object.assign({},value,{title:typeof value.title==='string'?value.title:(titleInput?.value||'عنوان محتوا'),featured_image:featuredImage,sections:normalized});
};
let sourceInvalid=false,syncFailed=false;
let lastSyncedValue=source.value;
const sync=()=>{
 const serialized=JSON.stringify(data,null,2);
 if(utf8Bytes(serialized)>maxSourceBytes)throw new Error('حجم محتوای JSON از پنج مگابایت بیشتر است.');
 source.value=serialized;lastSyncedValue=serialized;syncFailed=false;
 if(titleInput&&typeof data.title==='string'&&titleInput.value!==data.title)titleInput.value=data.title;
};
let syncTimer=0;
const scheduleSync=()=>{if(syncTimer)clearTimeout(syncTimer);syncTimer=setTimeout(()=>{syncTimer=0;try{sync();}catch(error){syncFailed=true;status.classList.add('is-error');status.textContent=error instanceof Error?error.message:'ذخیره موقت ساختار انجام نشد.';}},160);};
const flushSync=()=>{if(syncTimer){clearTimeout(syncTimer);syncTimer=0;}sync();};
const fieldByteLimits={eyebrow:120,heading:360,body:20000,image_url:2048,image_alt:500,image_caption:1000,video_url:2048,video_poster:2048};
const setField=(i,k,v,node)=>{if(!data.sections[i])return false;const limit=fieldByteLimits[k];if(limit&&utf8Bytes(v)>limit){status.textContent='حداکثر حجم این فیلد '+limit+' بایت UTF-8 است؛ متن قبلی حفظ شد.';if(node){if('value' in node)node.value=data.sections[i][k]||'';else node.textContent=data.sections[i][k]||'';}return false;}data.sections[i][k]=v;sync();return true;};
const mediaPicker=(()=>{
 const dialog=el('dialog','builder-media-dialog'),heading=el('h2','','انتخاب از کتابخانه رسانه'),search=el('input','builder-media-search'),list=el('div','builder-media-list'),message=el('p','builder-media-status','تصویر یا ویدئو را از کتابخانه انتخاب کنید.'),pages=el('div','builder-media-pages'),close=el('button','builder-media-close','×');
 search.type='search';search.maxLength=200;search.placeholder='جست‌وجوی نام فایل یا متن جایگزین…';search.setAttribute('aria-label','جست‌وجوی نام فایل یا متن جایگزین');
 heading.id='builder-media-title';message.id='builder-media-description';dialog.setAttribute('aria-labelledby',heading.id);dialog.setAttribute('aria-describedby',message.id);
 close.type='button';close.setAttribute('aria-label','بستن پنجره انتخاب رسانه');close.title='بستن';close.addEventListener('click',()=>dialog.close());dialog.addEventListener('click',event=>{if(event.target===dialog)dialog.close();});
 const multiLabel=el('label','builder-media-multi-label'),multiToggle=el('input','');multiToggle.type='checkbox';multiLabel.append(multiToggle,el('span','','انتخاب چند تصویر'));
 const confirm=el('button','builder-media-confirm','تأیید انتخاب‌ها');confirm.type='button';confirm.hidden=true;confirm.addEventListener('click',()=>{if(!selectedItems.size)return;const chosen=Array.from(selectedItems.values());restoreFocus=false;dialog.close();onSelect?.(chosen);});
 dialog.append(close,heading,search,multiLabel,message,list,pages,confirm);document.body.append(dialog);
 let onSelect=null,opener=null,restoreFocus=true,requestSequence=0,requestController=null,multiple=false,selectedItems=new Map(),lastFocusedIndex=-1,scrollSnapshot=null,activeSearch='',searchTimer=0;
 const mediaEndpoint=(()=>{try{const endpoint=new URL(root.dataset.mediaPickerUrl,window.location.href);if(endpoint.origin!==window.location.origin||!endpoint.pathname.endsWith('/admin/media-picker.php')||endpoint.username||endpoint.password||endpoint.search||endpoint.hash)return null;return {origin:endpoint.origin,path:endpoint.pathname.replace('/admin/media-picker.php','/media.php'),requestUrl:endpoint.href};}catch(_){return null;}})();
 const mediaItemError=(item,filter='')=>{
  if(!item||typeof item!=='object')return 'ساختار رکورد فایل';
  if(typeof item.id!=='string'||item.id.length<1||item.id.length>128)return 'شناسه فایل';
  if(typeof item.url!=='string'||!mediaEndpoint)return 'نشانی فایل یا مسیر کتابخانه';
  if(typeof item.mime_type!=='string'||!['image/jpeg','image/png','image/webp','video/mp4','video/webm'].includes(item.mime_type))return 'نوع فایل';
  if(typeof item.name!=='string'||item.name.length>255)return 'نام فایل';
  if(typeof item.alt_text!=='string'||item.alt_text.length>500)return 'متن جایگزین';
  // Dimensions are optional metadata. Older records may contain NULL, zero, or only one dimension.
  for(const key of ['width','height']){
   const value=item[key];
   if(value!==null&&(!Number.isSafeInteger(value)||value<0||value>100000))return 'مقدار '+(key==='width'?'عرض':'ارتفاع')+' تصویر';
  }
  try{
   const url=new URL(item.url,window.location.href);
   const legacyPath=url.origin===mediaEndpoint.origin&&url.pathname===mediaEndpoint.path&&url.searchParams.size===1&&url.searchParams.getAll('id').length===1&&url.searchParams.get('id')===item.id&&!url.hash;
   const publicPrefix=mediaEndpoint.path.replace(/\/media\.php$/,'/media/');
   let publicPath=false;
   if(url.origin===mediaEndpoint.origin&&url.pathname.startsWith(publicPrefix)&&!url.search&&!url.hash){
    const filename=decodeURIComponent(url.pathname.slice(publicPrefix.length));
    publicPath=filename!==''&&!filename.includes('/')&&filename!=='.'&&filename!=='..'&&!/[\u0000-\u001f\u007f\\]/.test(filename);
   }
   if(!legacyPath&&!publicPath)return 'نشانی فایل با شناسه آن مطابقت ندارد';
   const mediaUrl=new URL(item.media_url,window.location.href);
   if(mediaUrl.origin!==mediaEndpoint.origin||mediaUrl.pathname!==mediaEndpoint.path||mediaUrl.searchParams.size!==1||mediaUrl.searchParams.getAll('id').length!==1||mediaUrl.searchParams.get('id')!==item.id||mediaUrl.hash)return 'نشانی داخلی رسانه معتبر نیست';
  }catch(_){return 'قالب نشانی فایل';}
  if(filter==='image'&&!item.mime_type.startsWith('image/'))return 'نوع فایل با فیلتر تصویر سازگار نیست';
  if(filter==='video'&&!item.mime_type.startsWith('video/'))return 'نوع فایل با فیلتر ویدئو سازگار نیست';
  return '';
 };
 const validMediaItem=(item,filter)=>mediaItemError(item,filter)==='';

 const load=async(page=1)=>{
  if(!mediaEndpoint){message.textContent='مسیر امن کتابخانه رسانه پیکربندی نشده است.';return;}
  const sequence=++requestSequence;requestController?.abort();requestController=new AbortController();message.textContent='در حال دریافت فایل‌ها…';list.replaceChildren();pages.replaceChildren();
  const params=new URLSearchParams({page:String(Number.isSafeInteger(page)&&page>0?Math.min(page,100000):1)});if(['image','video'].includes(activeMimeType))params.set('mime_type',activeMimeType);if(activeSearch)params.set('search',activeSearch);
  let failureMessage='اتصال به کتابخانه رسانه برقرار نشد؛ اتصال و نشانی سایت را بررسی کنید.';
  try{
   const response=await fetch(mediaEndpoint.requestUrl+'?'+params.toString(),{credentials:'same-origin',cache:'no-store',signal:requestController.signal,headers:{Accept:'application/json'}});
   if(!response.ok){failureMessage='دریافت کتابخانه رسانه ناموفق بود (HTTP '+response.status+'). '+(response.status===401||response.status===403?'نشست ورود یا دسترسی کاربر را بررسی کنید.':response.status>=500?'خطای داخلی PHP رخ داده است؛ گزارش خطای PHP را بررسی کنید.':'پاسخ سرور نامعتبر است.');throw new Error('media picker HTTP '+response.status);}
   if(response.redirected){failureMessage='درخواست کتابخانه به صفحه دیگری منتقل شد؛ احتمالاً نشست مدیریت منقضی شده است.';throw new Error('media picker redirected');}
   if((response.headers.get('content-type')||'').split(';',1)[0].trim().toLowerCase()!=='application/json'){failureMessage='سرور به‌جای اطلاعات JSON، صفحه یا پاسخ دیگری فرستاد؛ مسیر و خطای PHP را بررسی کنید.';throw new Error('unexpected media picker content type');}
   const declaredLength=Number(response.headers.get('content-length')||0);
   if(declaredLength>2*1024*1024)throw new Error('invalid media picker response: پاسخ بیش از دو مگابایت است');
   if(!response.body)throw new Error('invalid media picker response: بدنه پاسخ در دسترس نیست');
   const reader=response.body.getReader(),decoder=new TextDecoder('utf-8',{fatal:true});let responseText='',received=0;
   try{while(true){const part=await reader.read();if(part.done)break;received+=part.value.byteLength;if(received>2*1024*1024){await reader.cancel();throw new Error('invalid media picker response: پاسخ بیش از دو مگابایت است');}responseText+=decoder.decode(part.value,{stream:true});}responseText+=decoder.decode();}finally{reader.releaseLock();}
   const result=JSON.parse(responseText);
   if(sequence!==requestSequence)return;
   if(!result||typeof result!=='object')throw new Error('invalid media picker response: پاسخ خالی یا غیرشیء');
   if(!Array.isArray(result.items))throw new Error('invalid media picker response: فهرست فایل‌ها آرایه نیست');
   if(result.items.length>36)throw new Error('invalid media picker response: تعداد فایل‌های صفحه بیشتر از ۳۶ است');
   const invalidItemIndex=result.items.findIndex(item=>!validMediaItem(item,activeMimeType));
   if(invalidItemIndex!==-1)throw new Error('invalid media picker response: فایل شماره '+(invalidItemIndex+1)+'؛ '+mediaItemError(result.items[invalidItemIndex],activeMimeType));
   if(!Number.isSafeInteger(result.total)||result.total<0)throw new Error('invalid media picker response: تعداد کل فایل‌ها معتبر نیست');
   if(!Number.isSafeInteger(result.page)||result.page<1)throw new Error('invalid media picker response: شماره صفحه معتبر نیست');
   if(!Number.isSafeInteger(result.total_pages)||result.total_pages!==Math.max(1,Math.ceil(result.total/36)))throw new Error('invalid media picker response: تعداد صفحات با تعداد کل فایل‌ها سازگار نیست');
   if(result.page>result.total_pages)throw new Error('invalid media picker response: شماره صفحه از تعداد صفحات بیشتر است');
   if(result.items.length>result.total)throw new Error('invalid media picker response: تعداد فایل‌های این صفحه از تعداد کل بیشتر است');
   message.textContent=result.total?result.total+' فایل در کتابخانه':(activeSearch?'فایلی با این عبارت جست‌وجو پیدا نشد.':'هنوز فایلی در کتابخانه نیست.');
   result.items.forEach(item=>{
    const card=el('article','builder-media-item'),preview=item.mime_type.startsWith('video/')?el('video','builder-media-preview'):el('img','builder-media-preview');
    preview.src=item.url;
    if(preview.tagName==='IMG'){preview.alt=item.alt_text;preview.loading='lazy';}
    else{preview.muted=true;preview.preload='metadata';preview.playsInline=true;}
    preview.addEventListener('error',()=>{preview.hidden=true;card.classList.add('is-unavailable');card.setAttribute('aria-disabled','true');card.tabIndex=-1;card.title='فایل در دسترس نیست؛ امکان انتخاب آن وجود ندارد.';});
    card.dataset.mediaId=item.id;card.tabIndex=0;card.setAttribute('role','button');card.setAttribute('aria-label','انتخاب '+(item.mime_type.startsWith('video/')?'ویدئو':'تصویر'));
    const toggleItem=()=>{
     if(selectedItems.has(item.id))selectedItems.delete(item.id);else selectedItems.set(item.id,item);
     card.classList.toggle('is-selected',selectedItems.has(item.id));
     confirm.textContent='تأیید '+selectedItems.size+' تصویر';confirm.disabled=selectedItems.size===0;
    };
    const selectItem=event=>{
     if(card.classList.contains('is-unavailable'))return;
     if(multiple){
      const current=result.items.indexOf(item);
      if(event?.shiftKey&&lastFocusedIndex>=0){
       const cards=Array.from(list.querySelectorAll('.builder-media-item')),from=Math.min(lastFocusedIndex,current),to=Math.max(lastFocusedIndex,current);
       cards.slice(from,to+1).forEach(entry=>{
        const id=entry.dataset.mediaId,match=result.items.find(candidate=>candidate.id===id);
        if(id&&match&&!selectedItems.has(id)){selectedItems.set(id,match);entry.classList.add('is-selected');}
       });
       confirm.textContent='تأیید '+selectedItems.size+' تصویر';confirm.disabled=selectedItems.size===0;
      }else toggleItem();
      lastFocusedIndex=current;return;
     }
     restoreFocus=false;dialog.close();onSelect?.(item);
    };
    card.addEventListener('click',event=>selectItem(event));
    card.addEventListener('keydown',event=>{if(event.target!==card||!['Enter',' '].includes(event.key))return;event.preventDefault();selectItem(event);});
    card.addEventListener('focus',()=>{if(multiple)lastFocusedIndex=result.items.indexOf(item);});
    preview.addEventListener('click',event=>{event.stopPropagation();selectItem(event);});
    if(multiple&&selectedItems.has(item.id))card.classList.add('is-selected');
    card.append(preview);list.append(card);
   });
   if(result.total_pages>1){const previous=el('button','','صفحه قبل');previous.type='button';previous.disabled=result.page<=1;previous.addEventListener('click',()=>load(result.page-1));const current=el('span','',result.page+' از '+result.total_pages);const next=el('button','','صفحه بعد');next.type='button';next.disabled=result.page>=result.total_pages;next.addEventListener('click',()=>load(result.page+1));pages.append(previous,current,next);}
  }catch(error){if(sequence!==requestSequence||error.name==='AbortError')return;const detail=error&&typeof error.message==='string'?error.message.slice(0,160):'خطای نامشخص';message.textContent=failureMessage+' (جزئیات: '+detail+')';}
 };
 search.addEventListener('input',()=>{
  activeSearch=search.value.trim();
  if(utf8Bytes(activeSearch)>200){message.textContent='عبارت جست‌وجو حداکثر ۲۰۰ بایت UTF-8 باشد.';return;}
  if(searchTimer)clearTimeout(searchTimer);
  searchTimer=setTimeout(()=>{searchTimer=0;load(1);},250);
 });
 multiToggle.addEventListener('change',()=>{multiple=multiToggle.checked;selectedItems.clear();confirm.hidden=!multiple;confirm.disabled=true;confirm.textContent='تأیید انتخاب‌ها';load(1);});

 const restorePageScroll=()=>{if(!scrollSnapshot)return;window.scrollTo({top:scrollSnapshot.top,left:scrollSnapshot.left,behavior:'instant'});if(scrollSnapshot.frame?.isConnected&&scrollSnapshot.frameView)scrollSnapshot.frameView.scrollTo({top:scrollSnapshot.frameTop,left:scrollSnapshot.frameLeft,behavior:'instant'});};dialog.addEventListener('close',()=>{requestSequence++;requestController?.abort();if(searchTimer)clearTimeout(searchTimer);searchTimer=0;if(restoreFocus&&opener?.isConnected)opener.focus({preventScroll:true});restorePageScroll();scrollSnapshot=null;restoreFocus=true;opener=null;});
 let activeMimeType='';
  return (callback,options={})=>{onSelect=callback;activeMimeType=['image','video'].includes(options.mimeType)?options.mimeType:'';activeSearch='';search.value='';if(searchTimer)clearTimeout(searchTimer);searchTimer=0;multiple=options.multiple===true;selectedItems.clear();multiToggle.checked=multiple;multiLabel.hidden=options.allowMultiple===false;multiToggle.disabled=options.allowMultiple===false;confirm.hidden=!multiple;confirm.disabled=true;confirm.textContent='تأیید انتخاب‌ها';opener=document.activeElement instanceof HTMLElement?document.activeElement:null;const frame=opener?.tagName==='IFRAME'?opener:null,frameView=frame?.contentWindow||null;scrollSnapshot={top:window.scrollY,left:window.scrollX,frame,frameView,frameTop:frameView?.scrollY||0,frameLeft:frameView?.scrollX||0};restoreFocus=true;dialog.showModal();requestAnimationFrame(restorePageScroll);load(1);};
})();
const safeLink=value=>{
 if(typeof value!=='string'||value.length>2048||/[\\u0000-\\u0020\\u007f\\\\]/.test(value)||value.startsWith('//'))return '';
 if(value.startsWith('#'))return /^#[A-Za-z0-9_.:-]+$/.test(value)?value:'';
 if(/^(mailto|tel):/i.test(value))return /^(mailto|tel):[^\\s]+$/i.test(value)?value:'';
 if(/^[a-z][a-z0-9+.-]*:/i.test(value)){try{const url=new URL(value);return url.protocol==='https:'&&!url.username&&!url.password?url.href:'';}catch(_){return '';}}
 return value;
};
const iconPicker=(()=>{
 const dialog=el('dialog','builder-icon-dialog'),heading=el('h2','','انتخاب آیکون'),search=el('input','builder-icon-search'),message=el('p','builder-icon-status','در حال دریافت آیکون‌ها…'),list=el('div','builder-icon-list'),close=el('button','builder-icon-close','×');
 heading.id='builder-icon-title';dialog.setAttribute('aria-labelledby',heading.id);search.type='search';search.maxLength=100;search.placeholder='جست‌وجوی آیکون…';search.setAttribute('aria-label','جست‌وجوی آیکون‌ها');close.type='button';close.setAttribute('aria-label','بستن پنجره انتخاب آیکون');close.title='بستن';close.addEventListener('click',()=>dialog.close());dialog.addEventListener('click',event=>{if(event.target===dialog)dialog.close();});
 dialog.append(close,heading,search,message,list);document.body.append(dialog);
 let entries=[],loaded=false,loading=null,activeTarget=null,activeDocument=null,saveCallback=null,opener=null,sequence=0,allEntries=[],scrollSnapshot=null;const restorePageScroll=()=>{if(!scrollSnapshot)return;window.scrollTo({top:scrollSnapshot.top,left:scrollSnapshot.left,behavior:'instant'});if(scrollSnapshot.frame?.isConnected&&scrollSnapshot.frameView)scrollSnapshot.frameView.scrollTo({top:scrollSnapshot.frameTop,left:scrollSnapshot.frameLeft,behavior:'instant'});};
 const endpoint=(()=>{try{const url=new URL(root.dataset.iconPickerUrl,window.location.href);return url.origin===window.location.origin&&url.pathname.endsWith('/admin/icon-picker.php')&&!url.username&&!url.password&&!url.search&&!url.hash?url.href:null;}catch(_){return null;}})();
 const load=async()=>{if(loaded)return true;if(loading)return loading;if(!endpoint){message.textContent='مسیر کتابخانه آیکون‌ها معتبر نیست.';return false;}loading=(async()=>{try{
  const response=await fetch(endpoint,{credentials:'same-origin',cache:'no-store',redirect:'error',headers:{Accept:'application/json'}});
  if(!response.ok||response.redirected||!response.body||(response.headers.get('content-type')||'').split(';',1)[0].trim().toLowerCase()!=='application/json')throw new Error('icon index unavailable');
  const length=Number(response.headers.get('content-length')||0);if(length>2*1024*1024)throw new Error('icon index too large');
  const reader=response.body.getReader(),decoder=new TextDecoder('utf-8',{fatal:true});let raw='',received=0;
  try{while(true){const part=await reader.read();if(part.done)break;received+=part.value.byteLength;if(received>2*1024*1024){await reader.cancel();throw new Error('icon index too large');}raw+=decoder.decode(part.value,{stream:true});}raw+=decoder.decode();}finally{reader.releaseLock();}
  const result=JSON.parse(raw),names=new Set();
  if(!Array.isArray(result.icons)||result.icons.length<1||result.icons.length>5000)throw new Error('invalid icon index');
  allEntries=result.icons.map(item=>{
   if(!item||typeof item.name!=='string'||!/^[a-z0-9-]{1,80}$/.test(item.name)||names.has(item.name)||typeof item.url!=='string')throw new Error('invalid icon item');
   const url=new URL(item.url,window.location.href);
   if(url.origin!==window.location.origin||url.username||url.password||url.search||url.hash||!url.pathname.toLowerCase().endsWith('.svg'))throw new Error('unsafe icon URL');
   names.add(item.name);return {name:item.name,url:url.href};
  });
  loaded=true;return true;
 }catch(_){allEntries=[];message.textContent='دریافت کتابخانه آیکون‌ها ناموفق بود.';return false;}finally{loading=null;}})();return loading;};
 const render=()=>{
  const query=search.value.trim().toLowerCase();const filtered=allEntries.filter(item=>item.name.includes(query));list.replaceChildren();message.textContent=filtered.length?filtered.length+' آیکون':'آیکونی با این نام پیدا نشد.';
  filtered.forEach(item=>{const button=el('button','builder-icon-item'),preview=el('img','builder-icon-preview'),name=el('span','builder-icon-name',item.name);button.type='button';preview.src=item.url;preview.alt='';preview.loading='lazy';button.append(preview,name);button.addEventListener('click',async()=>{const current=++sequence;button.disabled=true;message.textContent='در حال جایگزینی آیکون…';try{const response=await fetch(item.url,{credentials:'same-origin',cache:'force-cache',headers:{Accept:'image/svg+xml'}});if(!response.ok||response.redirected||(response.headers.get('content-type')||'').split(';',1)[0].trim().toLowerCase()!=='image/svg+xml')throw new Error('icon file unavailable');const markup=await response.text();if(markup.length>30000)throw new Error('icon file too large');const parsed=new DOMParser().parseFromString(markup,'image/svg+xml');const source=parsed.documentElement;if(source.localName!=='svg'||parsed.querySelector('parsererror'))throw new Error('invalid svg');const svgNodes=[source,...source.querySelectorAll('*')],allowedElements=new Set(['svg','g','path','circle','rect','line','polyline','polygon','ellipse','defs','lineargradient','radialgradient','stop','clippath','mask','symbol','use','title','desc']);const allowedAttributes=new Set(['xmlns','xmlns:xlink','viewbox','width','height','fill','stroke','stroke-width','stroke-linecap','stroke-linejoin','stroke-miterlimit','stroke-dasharray','stroke-dashoffset','stroke-opacity','fill-opacity','fill-rule','clip-rule','opacity','transform','d','x','y','cx','cy','r','rx','ry','x1','x2','y1','y2','points','offset','stop-color','stop-opacity','gradientunits','gradienttransform','spreadmethod','preserveaspectratio','vector-effect','shape-rendering','id','class','role','aria-label','aria-hidden','focusable','href','xlink:href','clip-path','mask']);if(svgNodes.length>500||svgNodes.some(node=>!allowedElements.has(node.localName.toLowerCase())))throw new Error('invalid svg elements');for(const node of svgNodes){let depth=0,parent=node;while(parent&&parent!==source){depth++;parent=parent.parentElement;}if(depth>20)throw new Error('svg nesting too deep');for(const attr of Array.from(node.attributes)){const name=attr.name.toLowerCase(),value=attr.value.trim(),localReference=/^url\(\s*#[A-Za-z_][\w:.-]*\s*\)$/i.test(value);if(!allowedAttributes.has(name)||/^on/i.test(name)||/javascript:/i.test(value)||(/url\s*\(/i.test(value)&&!localReference)||(['href','xlink:href'].includes(name)&&!/^#[A-Za-z_][\w:.-]*$/.test(value)))node.removeAttribute(attr.name);}}const replacement=activeDocument.importNode(source,true);for(const attr of ['class','width','height','role','aria-label','aria-hidden','focusable']){const value=activeTarget?.getAttribute(attr);if(value!==null&&value!==undefined)replacement.setAttribute(attr,value);}if(!replacement.hasAttribute('width'))replacement.setAttribute('width','24');if(!replacement.hasAttribute('height'))replacement.setAttribute('height','24');if(current!==sequence||!activeTarget?.isConnected)return;activeTarget.replaceWith(replacement);saveCallback?.();dialog.close();}catch(_){message.textContent='جایگزینی آیکون انجام نشد؛ آیکون قبلی حفظ شد.';button.disabled=false;}});
  list.append(button);});
 };
 search.addEventListener('input',render);
 dialog.addEventListener('close',()=>{sequence++;if(opener?.isConnected)opener.focus({preventScroll:true});restorePageScroll();scrollSnapshot=null;activeTarget=null;activeDocument=null;saveCallback=null;opener=null;});
 return async(target,doc,onSave)=>{activeTarget=target;activeDocument=doc;saveCallback=onSave;opener=document.activeElement instanceof HTMLElement?document.activeElement:null;const frame=opener?.tagName==='IFRAME'?opener:null,frameView=frame?.contentWindow||null;scrollSnapshot={top:window.scrollY,left:window.scrollX,frame,frameView,frameTop:frameView?.scrollY||0,frameLeft:frameView?.scrollX||0};search.value='';dialog.showModal();requestAnimationFrame(restorePageScroll);if(await load())render();search.focus({preventScroll:true});requestAnimationFrame(restorePageScroll);};
})();
const linkPicker=(()=>{
 const dialog=el('dialog','builder-link-dialog'),heading=el('h2','','ویرایش متن و پیوند'),textLabel=el('label','builder-link-label','متن نمایشی'),textInput=el('input','builder-link-input'),urlLabel=el('label','builder-link-label','نشانی مقصد'),urlInput=el('input','builder-link-input'),message=el('p','builder-link-message','متن و مقصد را ویرایش کنید.'),actions=el('div','builder-link-actions'),save=el('button','','ذخیره تغییرات'),remove=el('button','','حذف پیوند'),close=el('button','','انصراف');
 heading.id='builder-link-title';dialog.setAttribute('aria-labelledby',heading.id);
 textInput.type='text';textInput.maxLength=500;textInput.autocomplete='off';textInput.placeholder='متن عنوان یا دکمه';
 urlInput.type='url';urlInput.inputMode='url';urlInput.maxLength=2048;urlInput.placeholder='https://example.com یا /contact/';
 textLabel.append(textInput);urlLabel.append(urlInput);
 save.type=remove.type=close.type='button';save.className='is-primary';actions.append(save,remove,close);
 dialog.append(heading,textLabel,urlLabel,message,actions);document.body.append(dialog);
 let target=null,onSave=null,opener=null,isButton=false;
 const readText=node=>node?.textContent?.replace(/\\s+/g,' ').trim()||'';
 const finish=()=>{dialog.close();target=null;onSave=null;};
 save.addEventListener('click',()=>{
  const textValue=textInput.value.trim();
  if(!textValue){message.textContent='متن عنوان یا دکمه نمی‌تواند خالی باشد.';textInput.focus();return;}
  if(isButton){onSave?.('',textValue);finish();return;}
  const value=safeLink(urlInput.value.trim());
  if(!value){message.textContent='نشانی واردشده معتبر یا امن نیست.';urlInput.focus();return;}
  onSave?.(value,textValue);finish();
 });
 remove.addEventListener('click',()=>{
  if(target&&!isButton){const parent=target.parentNode;while(target.firstChild)parent.insertBefore(target.firstChild,target);target.remove();onSave?.('',readText(target));}
  finish();
 });
 close.addEventListener('click',finish);
 dialog.addEventListener('click',event=>{if(event.target===dialog)finish();});
 dialog.addEventListener('close',()=>{if(opener?.isConnected)opener.focus({preventScroll:true});opener=null;target=null;onSave=null;});
 return (node,callback)=>{
  target=node;onSave=callback;isButton=node?.matches?.('button,[role="button"]')&&!node?.matches?.('a');
  opener=document.activeElement instanceof HTMLElement?document.activeElement:null;
  textInput.value=readText(node);
  urlLabel.hidden=isButton;urlInput.value=isButton?'':node?.getAttribute('href')||'';
  remove.hidden=isButton;remove.disabled=!node||isButton;
  message.textContent=isButton?'متن دکمه را تغییر دهید.':'متن نمایشی و نشانی مقصد را ویرایش کنید.';
  dialog.showModal();textInput.focus();textInput.select();
 };
})();
const chooseMediaForSection=i=>mediaPicker(item=>{
 if(!data.sections[i])return;
 if(!item?.mime_type?.startsWith('image/')){status.textContent='برای جایگاه تصویر سکشن فقط فایل تصویری انتخاب کن.';return;}
 const image=validImage(item?.url);
 if(!image){status.textContent='نشانی تصویر انتخاب‌شده معتبر نیست؛ تصویر قبلی حفظ شد.';return;}
 data.sections[i].image_url=image;data.sections[i].image_alt=typeof item.alt_text==='string'?item.alt_text.slice(0,500):'';
 data.sections[i].video_url='';data.sections[i].video_poster='';
 sync();render();canvas.querySelector('[data-section-index="'+i+'"] img')?.focus();
},{mimeType:'image',allowMultiple:false});
const chooseVideoForSection=i=>mediaPicker(item=>{
 if(!data.sections[i])return;
 if(!item?.mime_type?.startsWith('video/')){status.textContent='برای ویدئوی سکشن فقط فایل ویدئویی انتخاب کن.';return;}
 const video=validImage(item.url);if(!video){status.textContent='نشانی ویدئوی انتخاب‌شده معتبر نیست؛ ویدئوی قبلی حفظ شد.';return;}
 data.sections[i].video_url=video;data.sections[i].image_url='';data.sections[i].image_alt='';data.sections[i].image_caption='';
 sync();render();status.textContent='ویدئوی سکشن انتخاب شد.';
},{mimeType:'video',allowMultiple:false});
const chooseVideoPosterForSection=i=>mediaPicker(item=>{
 if(!data.sections[i]?.video_url){status.textContent='ابتدا ویدئوی سکشن را انتخاب کن.';return;}
 if(!item?.mime_type?.startsWith('image/')){status.textContent='کاور ویدئو باید فایل تصویری باشد.';return;}
 const poster=validImage(item.url);if(!poster){status.textContent='نشانی کاور معتبر نیست؛ کاور قبلی حفظ شد.';return;}
 data.sections[i].video_poster=poster;sync();render();status.textContent='کاور ویدئو به‌روزرسانی شد.';
},{mimeType:'image',allowMultiple:false});
const removeVideoPosterForSection=i=>{if(!data.sections[i]?.video_url)return;data.sections[i].video_poster='';sync();render();status.textContent='کاور ویدئو حذف شد.';};
const removeVideoForSection=i=>{if(!data.sections[i])return;data.sections[i].video_url='';data.sections[i].video_poster='';sync();render();status.textContent='ویدئو و کاور آن از سکشن حذف شدند.';};
const renderOutline=()=>{
 outline.replaceChildren();
 const summary=structure?.querySelector('summary');if(summary)summary.textContent='ساختار صفحه · '+data.sections.length;
 if(!data.sections.length){outline.append(el('li','builder-outline-empty','هنوز سکشنی اضافه نشده است.'));return;}
 data.sections.forEach((s,i)=>{
  const li=el('li',i===selected?'builder-outline-item is-selected':'builder-outline-item');
  const b=el('button','builder-outline-link',(i+1)+'. '+(s.heading||'بدون عنوان'));b.type='button';b.setAttribute('aria-pressed',String(i===selected));b.setAttribute('aria-label','انتخاب سکشن '+(i+1)+': '+(s.heading||'بدون عنوان'));
  b.addEventListener('click',()=>{selected=i;render();canvas.querySelector('[data-section-index="'+i+'"]')?.scrollIntoView({behavior:'smooth',block:'center'});});
  li.append(b);outline.append(li);
 });
};
const reorder=(from,to)=>{const result=window.CMSVisualPreview.sectionOperation(data.sections,'move',from,to);if(!result.changed)return;selected=result.index;sync();render();canvas.querySelector('[data-section-index="'+result.index+'"]')?.focus();};
let draggedSectionIndex=-1;
let sectionPointerDrag=null;
const clearSectionDrag=restore=>{
 if(!sectionPointerDrag)return;
 const drag=sectionPointerDrag;sectionPointerDrag=null;
 document.removeEventListener('pointermove',moveSectionDrag,true);
 document.removeEventListener('pointerup',finishSectionDrag,true);
 document.removeEventListener('pointercancel',cancelSectionDrag,true);
 document.removeEventListener('wheel',refreshSectionDrag);
 window.removeEventListener('blur',cancelSectionDrag);
 if(restore&&drag.card.isConnected&&drag.marker.isConnected)drag.marker.replaceWith(drag.card);
 drag.card.classList.remove('is-dragging');drag.marker.remove();
 ['position','top','left','width','height','z-index','margin','pointer-events'].forEach(name=>drag.card.style.removeProperty(name));
};
const placeSectionMarker=(x,y)=>{
 const drag=sectionPointerDrag;if(!drag)return;
 const target=document.elementFromPoint(x,y)?.closest?.('.builder-section');
 if(target&&target!==drag.card&&canvas.contains(target)){
  const rect=target.getBoundingClientRect(),after=y>rect.top+rect.height/2;
  const reference=after?target.nextSibling:target;
  if(reference!==drag.marker&&reference!==drag.card)canvas.insertBefore(drag.marker,reference);
  drag.marker.classList.add('is-active');return;
 }
 const bounds=canvas.getBoundingClientRect();
 if(y<bounds.top){const first=Array.from(canvas.children).find(node=>node.classList?.contains('builder-section'));if(first&&first!==drag.marker)canvas.insertBefore(drag.marker,first);}
 else if(y>bounds.bottom)canvas.append(drag.marker);
 drag.marker.classList.add('is-active');
};
const moveSectionDrag=event=>{
 const drag=sectionPointerDrag;if(!drag||event.pointerId!==drag.pointerId)return;
 event.preventDefault();drag.x=event.clientX;drag.y=event.clientY;
 drag.card.style.left=(event.clientX-drag.offsetX)+'px';drag.card.style.top=(event.clientY-drag.offsetY)+'px';
 placeSectionMarker(event.clientX,event.clientY);
};
const refreshSectionDrag=()=>{const drag=sectionPointerDrag;if(drag)requestAnimationFrame(()=>placeSectionMarker(drag.x,drag.y));};
const finishSectionDrag=event=>{
 const drag=sectionPointerDrag;if(!drag||event.pointerId!==drag.pointerId)return;
 const children=Array.from(canvas.children),markerIndex=children.indexOf(drag.marker);
 const to=children.slice(0,markerIndex).filter(node=>node.classList?.contains('builder-section')).length;
 const from=drag.index;clearSectionDrag(true);
 if(from!==to)reorder(from,to);else render();
};
const cancelSectionDrag=()=>{if(sectionPointerDrag)clearSectionDrag(true);};
const startSectionDrag=(event,index,card)=>{
 if(event.button!==0||sectionPointerDrag)return;
 event.preventDefault();
 const rect=card.getBoundingClientRect(),marker=el('div','builder-drop-marker');
 marker.style.height=rect.height+'px';marker.setAttribute('aria-hidden','true');
 card.before(marker);card.classList.add('is-dragging');
 Object.assign(card.style,{position:'fixed',top:rect.top+'px',left:rect.left+'px',width:rect.width+'px',height:rect.height+'px',zIndex:'10001',margin:'0',pointerEvents:'none'});
 document.body.append(card);
 sectionPointerDrag={index,card,marker,pointerId:event.pointerId,offsetX:event.clientX-rect.left,offsetY:event.clientY-rect.top,x:event.clientX,y:event.clientY};
 document.addEventListener('pointermove',moveSectionDrag,true);
 document.addEventListener('pointerup',finishSectionDrag,true);
 document.addEventListener('pointercancel',cancelSectionDrag,true);
 document.addEventListener('wheel',refreshSectionDrag,{passive:true});
 window.addEventListener('blur',cancelSectionDrag);
};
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
  ['حذف سکشن',()=>{if(confirm('این سکشن حذف شود؟')){data.sections.splice(index,1);selected=Math.min(index,data.sections.length-1);sync();render();const next=canvas.querySelector('[data-section-index="'+selected+'"]');if(next)next.focus();else buttons[0]?.focus();}}]
 ];
 actions.forEach(([label,action],i)=>{const button=el('button',i===3?'is-danger':'',label);button.type='button';button.setAttribute('role','menuitem');button.disabled=(i===1&&data.sections.length===0);button.addEventListener('click',()=>{closeContextMenu();action();});menu.append(button);});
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
const libraryPicker=(()=>{
 const dialog=el('dialog','builder-library-dialog'),heading=el('h2','','کتابخانه سکشن‌ها'),statusText=el('p','builder-library-status','در حال دریافت سکشن‌های آماده…'),list=el('div','builder-library-list'),actions=el('div','builder-library-actions'),close=el('button','builder-library-close','بستن');
 heading.id='builder-library-title';dialog.setAttribute('aria-labelledby',heading.id);list.setAttribute('aria-label','گالری سکشن‌ها');close.type='button';close.addEventListener('click',()=>dialog.close());
 const add=el('button','builder-library-add','افزودن سکشن انتخاب‌شده');add.type='button';add.disabled=true;actions.append(add,close);dialog.append(heading,statusText,list,actions);document.body.append(dialog);
 let templates=[],insertAt=0,active=null;
 const previewUrl=id=>{const base=(root.dataset.themeBase||'/theme/').replace(/\/?$/,'/');return base+'sections/previews.svg#'+encodeURIComponent(id);};
 const load=async()=>{if(templates.length)return true;try{
   const url=new URL(root.dataset.sectionLibraryUrl,window.location.href);
   if(url.origin!==window.location.origin||!url.pathname.endsWith('/admin/section-library.php')||url.username||url.password||url.search||url.hash)throw new Error('invalid library endpoint');
   const response=await fetch(url.href,{credentials:'same-origin',cache:'no-store',redirect:'error',headers:{Accept:'text/html'}});
   if(!response.ok||response.redirected||!response.body)throw new Error('library unavailable');
   if((response.headers.get('content-type')||'').split(';',1)[0].trim().toLowerCase()!=='text/html')throw new Error('unexpected library response type');
   const declaredLength=Number(response.headers.get('content-length')||0);
   if(declaredLength>2*1024*1024)throw new Error('library too large');
   const reader=response.body.getReader(),decoder=new TextDecoder('utf-8',{fatal:true});let html='',received=0;
   try{while(true){const part=await reader.read();if(part.done)break;received+=part.value.byteLength;if(received>2*1024*1024){await reader.cancel();throw new Error('library too large');}html+=decoder.decode(part.value,{stream:true});}html+=decoder.decode();}finally{reader.releaseLock();}
   if(utf8Bytes(html)>2*1024*1024)throw new Error('library too large');
   const doc=new DOMParser().parseFromString(html,'text/html'),seen=new Set(),entries=Array.from(doc.querySelectorAll('template[data-section-template]'));
   if(entries.length>100)throw new Error('too many library sections');
   templates=entries.map(template=>{
    const id=template.dataset.sectionTemplate,node=template.content.firstElementChild;
    if(!/^[a-z0-9][a-z0-9_-]{0,79}$/i.test(id)||seen.has(id)||!node||template.content.children.length!==1)throw new Error('invalid section template');
    seen.add(id);
    const title=node.querySelector('h1,h2,h3')?.textContent?.trim()||node.getAttribute('class')||id,markup=node.outerHTML;
    if(!title||utf8Bytes(markup)>1048576||template.content.querySelector('script,iframe,object,embed,form'))throw new Error('invalid section markup');
    return {id,title:title.replace(/\s+/g,' ').slice(0,120),html:markup};
   });
   if(!templates.length)throw new Error('empty library');
   return true;
  }catch(_){templates=[];statusText.textContent='کتابخانه سکشن‌ها بارگذاری نشد. مسیر فایل library.html را بررسی کنید.';return false;}};const select=(item,button)=>{active=item;list.querySelectorAll('.is-active').forEach(node=>{node.classList.remove('is-active');node.setAttribute('aria-pressed','false');});button.classList.add('is-active');button.setAttribute('aria-pressed','true');add.disabled=false;statusText.textContent='انتخاب شد: '+item.title;};
 const open=async(index)=>{insertAt=index;active=null;dialog.showModal();list.replaceChildren();add.disabled=true;statusText.textContent='در حال دریافت کتابخانه…';if(!await load())return;statusText.textContent=templates.length+' سکشن آماده انتخاب است.';const fragment=document.createDocumentFragment();templates.forEach(item=>{const button=el('button','builder-library-item');button.type='button';button.setAttribute('aria-pressed','false');button.setAttribute('aria-label','انتخاب سکشن: '+item.title);const graphic=document.createElementNS('http://www.w3.org/2000/svg','svg');graphic.setAttribute('viewBox','0 0 240 144');graphic.setAttribute('role','img');graphic.setAttribute('aria-hidden','true');const use=document.createElementNS('http://www.w3.org/2000/svg','use');use.setAttribute('href',previewUrl(item.id));graphic.append(use);button.append(graphic,el('strong','',item.title));button.addEventListener('click',()=>select(item,button));fragment.append(button);});list.append(fragment);};
 add.addEventListener('click',()=>{if(!active||data.sections.length>=50){status.textContent='حداکثر ۵۰ سکشن در هر صفحه مجاز است.';return;}data.sections.splice(insertAt,0,{type:'html',html:active.html});selected=insertAt;sync();render();dialog.close();canvas.querySelector('[data-section-index="'+selected+'"]')?.scrollIntoView({behavior:'smooth',block:'center'});});
 return open;
})();
const makeInsertButton=index=>{const button=el('button','builder-insert','+');button.type='button';button.setAttribute('aria-label','افزودن سکشن در این قسمت');button.title='افزودن سکشن از کتابخانه';button.addEventListener('click',()=>libraryPicker(index));return button;};
const clearBackgroundMediaForDocument=target=>{
 if(!target)return;
 target.querySelectorAll(':scope > .cms-section-background__media,:scope > video.cms-video-background__media,:scope > .hero-media').forEach(media=>{if(media.tagName==='VIDEO'){media.pause();media.removeAttribute('src');media.querySelectorAll('source').forEach(source=>source.remove());media.load();}media.remove();});
 target.classList.remove('cms-section-media-background','cms-video-background','cms-image-background','background-dark','background-dark2','background-light');
 target.style.setProperty('background-image','none','important');target.style.removeProperty('background-size');target.style.removeProperty('background-position');
};
const imagePickerForDocument=(element,activeDoc,onSave,allowVideo=false)=>{
      const backgroundVideo=element.matches?.('.cms-video-background')?element.querySelector('video.cms-video-background__media'):element.querySelector?.(':scope > video.cms-video-background__media');
      const isBackgroundVideo=!!backgroundVideo;
      const sliderSelector='[data-slider],[data-carousel],[data-gallery],.gallery,.image-gallery,.swiper,.swiper-wrapper,.slick-slider,.slick-track,.splide,.splide__list,[class*="carousel"],[class*="gallery"],[class~="slider"],[class*="-slider"],[class*="slider-"]';
      let candidate=element.parentElement;while(candidate&&candidate!==activeDoc.body){if(candidate.matches(sliderSelector)&&candidate.querySelectorAll('img').length>1)break;candidate=candidate.parentElement;}if(!candidate||candidate===activeDoc.body)candidate=null;
      const sliderImages=candidate?Array.from(candidate.querySelectorAll('img')):[];
      const isSlider=element.matches('img')&&sliderImages.length>1;
      const isInlineImage=element.matches('img,svg');
      const isVideoElement=element.matches('video');
      const applyImage=(target,item)=>{if(!target||!item||typeof item.alt_text!=='string'||typeof item.url!=='string')return false;const mediaUrl=validImage(item.url);if(!mediaUrl)return false;if(item.mime_type?.startsWith('video/')){if(!target.matches('img'))return false;const video=activeDoc.createElement('video');video.src=mediaUrl;video.controls=true;video.preload='metadata';video.playsInline=true;video.className=target.getAttribute('class')||'';if(target.hasAttribute('style'))video.setAttribute('style',target.getAttribute('style'));for(const name of ['width','height'])if(target.hasAttribute(name))video.setAttribute(name,target.getAttribute(name));target.replaceWith(video);return true;}const url=mediaUrl;const alt=item.alt_text.slice(0,500);if(target.matches('img')){const picture=target.closest('picture');target.removeAttribute('srcset');target.removeAttribute('sizes');target.removeAttribute('title');target.src=url;target.setAttribute('alt',alt);picture?.querySelectorAll('source').forEach(source=>{source.removeAttribute('srcset');source.removeAttribute('sizes');});}else if(target.matches('svg')){const image=activeDoc.createElement('img');image.src=url;image.setAttribute('alt',alt);image.className=target.getAttribute('class')||'';target.replaceWith(image);}else return applyBackgroundImage(target,{url,alt_text:alt});return true;};
       const applyBackgroundImage=(target,item)=>{const url=validImage(item?.url);if(!target||!url||typeof item?.alt_text!=='string')return false;clearBackgroundMediaForDocument(target);target.classList.add('cms-section-media-background');const image=activeDoc.createElement('img');image.className='cms-section-background__media';image.src=url;image.alt=item.alt_text.slice(0,500);target.prepend(image);return true;};
      const convertBackgroundToVideo=(target,item)=>{
       if(!target||target.matches('img')||!item?.mime_type?.startsWith('video/'))return false;
       const videoUrl=validImage(item.url);if(!videoUrl)return false;
       const background=target.style.backgroundImage||activeDoc.defaultView.getComputedStyle(target).backgroundImage;
       const match=background.match(/url\\((?:"|')?(.*?)(?:"|')?\\)/);let poster=match?validImage(match[1]):'';
       if(!poster&&match){try{const parsed=new URL(match[1],activeDoc.baseURI);if(parsed.origin===activeDoc.location.origin)poster=validImage(parsed.pathname+parsed.search);}catch(_){}}
       clearBackgroundMediaForDocument(target);
       const video=activeDoc.createElement('video');video.src=videoUrl;if(poster)video.poster=poster;video.className='cms-video-background__media';video.autoplay=true;video.muted=true;video.loop=true;video.playsInline=true;video.preload='metadata';video.setAttribute('aria-hidden','true');target.classList.add('cms-video-background');target.prepend(video);return true;
      };
      mediaPicker(selection=>{
       const items=Array.isArray(selection)?selection:[selection],item=items[0];
       if(isSlider){let changed=0;items.slice(0,sliderImages.length).forEach((entry,index)=>{if(applyImage(sliderImages[index],entry))changed++;});status.textContent=changed+' تصویر اسلایدر جایگزین شد.';}
       else if(isVideoElement){
        if(item?.mime_type?.startsWith('video/')){const url=validImage(item.url);if(!url)return;element.src=url;element.load();status.textContent='ویدئو جایگزین شد.';}
        else if(item?.mime_type?.startsWith('image/')){const url=validImage(item.url);if(!url)return;const image=activeDoc.createElement('img');image.src=url;image.alt=item.alt_text.slice(0,500);image.className=element.getAttribute('class')||'';element.replaceWith(image);status.textContent='ویدئو با تصویر جایگزین شد.';}
        else return;
       }
       else if(isBackgroundVideo){
        if(item?.mime_type?.startsWith('video/')){const url=validImage(item.url);if(!url)return;backgroundVideo.src=url;backgroundVideo.load();status.textContent='ویدئوی پس‌زمینه جایگزین شد.';}
        else if(item?.mime_type?.startsWith('image/')){if(!applyBackgroundImage(element,item))return;backgroundVideo.pause();backgroundVideo.remove();status.textContent='پس‌زمینه به تصویر تغییر کرد.';}
        else return;
       }
       else if(item?.mime_type?.startsWith('video/')){if(!convertBackgroundToVideo(element,item)){status.textContent='ویدئو فقط برای پس‌زمینه تصویری قابل انتخاب است.';return;}status.textContent='ویدئوی پس‌زمینه انتخاب شد.';}
       else if(!applyImage(element,item)){status.textContent='نشانی تصویر انتخاب‌شده معتبر نیست؛ تصویر قبلی حفظ شد.';return;}
       onSave?.();
      },{multiple:isSlider,allowMultiple:isSlider,mimeType:(isSlider||isInlineImage&&!allowVideo)?'image':''});
     };
const htmlPreviewCleanups=new Set();
const unifiedPreviewButton=root.querySelector('[data-unified-preview]');
const unifiedPreviewContainer=root.querySelector('[data-unified-preview-container]');
const unifiedPreviewFrame=root.querySelector('[data-unified-preview-frame]');
let unifiedPreviewOpen=false,unifiedHeightObserver=null,stopUnifiedInput=null,stopUnifiedClicks=null;
const syncUnifiedSection=(activeDoc,owner)=>{
 if(!activeDoc||!owner?.section)return false;
 const section=owner.section,region=window.CMSVisualPreview.sectionRoot(activeDoc,owner.key);
 if(!region)return false;
 if(section.type==='html'){
  const updated=window.CMSVisualPreview.serializeSection(unifiedPreviewFrame,owner.key,{removeAttributes:['data-builder-image-target','data-builder-tools-root'],removeSelectors:['[data-builder-ui]']});
  if(typeof updated!=='string'||utf8Bytes(updated)>1048576){status.textContent='حجم کد این سکشن از یک مگابایت بیشتر است.';return false;}
  section.html=updated;scheduleSync();return true;
 }
 const readText=node=>node?(typeof node.innerText==='string'?node.innerText.replace(/\r\n|\r/g,'\n'):node.textContent||''):'';
 const heading=region.querySelector('.content-section__heading'),eyebrow=region.querySelector('.content-section__eyebrow'),copy=region.querySelector('.content-section__copy');
 if(heading)section.heading=readText(heading);
 if(eyebrow)section.eyebrow=readText(eyebrow);
 if(copy)section.body=readText(copy);
 const image=region.querySelector('.content-section__media img'),video=region.querySelector('.content-section__media video');
 if(image){const url=validImage(image.getAttribute('src')||'');if(url){section.image_url=url;section.image_alt=(image.getAttribute('alt')||'').slice(0,500);section.video_url='';section.video_poster='';}}
 if(video){const url=validImage(video.getAttribute('src')||'');if(url){section.video_url=url;section.video_poster=validImage(video.getAttribute('poster')||'');section.image_url='';section.image_alt='';}}
 const caption=region.querySelector('.content-section__caption');if(caption)section.image_caption=readText(caption);
 if(region.classList.contains('content-section--dark'))section.palette='dark';else if(region.classList.contains('content-section--muted'))section.palette='muted';else section.palette='light';
 if(region.classList.contains('content-section--image-left'))section.image_position='left';else if(region.classList.contains('content-section--image-right'))section.image_position='right';
 if(section.type==='cards')section.items=Array.from(region.querySelectorAll('.content-section__card')).slice(0,6).map(card=>({title:readText(card.querySelector('h3')),body:readText(card.querySelector('p'))}));
 scheduleSync();return true;
};
const handleUnifiedPreviewClick=(activeDoc,event)=>{
 const rawTarget=event.composedPath?.()[0]||event.target;const target=rawTarget?.nodeType===1?rawTarget:rawTarget?.parentElement;if(!target||target.closest('[data-builder-ui]'))return;
 const owner=resolveUnifiedOwner(activeDoc,target);if(!owner)return;
 selected=owner.index;renderOutline();refreshUnifiedTools();
 const save=()=>syncUnifiedSection(activeDoc,owner);
 const video=target.closest('video');
 if(video){event.preventDefault();event.stopPropagation();imagePickerForDocument(video.closest('.cms-video-background')||video,activeDoc,save);return;}
 const anchor=target.closest('a');
 if(anchor&&target.closest('svg')){
  event.preventDefault();event.stopPropagation();linkPicker(anchor,(value,textValue)=>{
   if(textValue!==undefined){const walker=activeDoc.createTreeWalker(anchor,activeDoc.defaultView.NodeFilter.SHOW_TEXT),nodes=[];let node;while((node=walker.nextNode()))nodes.push(node);if(nodes.length){nodes[0].nodeValue=textValue;nodes.slice(1).forEach(item=>{item.nodeValue='';});}else anchor.appendChild(activeDoc.createTextNode(textValue));}
   if(value)anchor.setAttribute('href',value);else anchor.removeAttribute('href');save();
  });return;
 }
 const vector=target.closest('svg,i[class],span.material-icons,span.material-symbols-outlined,[class~="icon"],[class^="icon-"],[class*=" icon-"],[class~="fa"],[class^="fa-"],[class*=" fa-"],[class~="bi"],[class^="bi-"],[class*=" bi-"],[class^="ri-"],[class*=" ri-"],[class~="material-icons"],[data-icon]');
 if(vector){event.preventDefault();event.stopPropagation();iconPicker(vector,activeDoc,save);return;}
 const image=target.closest('img');
 if(image){event.preventDefault();event.stopPropagation();imagePickerForDocument(image,activeDoc,save,true);return;}
 if(anchor&&!target.closest('svg,img')){
  event.preventDefault();event.stopPropagation();linkPicker(anchor,(value,textValue)=>{
   if(textValue!==undefined){const walker=activeDoc.createTreeWalker(anchor,activeDoc.defaultView.NodeFilter.SHOW_TEXT),nodes=[];let node;while((node=walker.nextNode()))nodes.push(node);if(nodes.length){nodes[0].nodeValue=textValue;nodes.slice(1).forEach(item=>{item.nodeValue='';});}else anchor.appendChild(activeDoc.createTextNode(textValue));}
   if(value)anchor.setAttribute('href',value);else anchor.removeAttribute('href');save();
  });return;
 }
 let background=target;
 while(background&&background!==activeDoc.body){
  if(background.classList?.contains('cms-video-background')||activeDoc.defaultView.getComputedStyle(background).backgroundImage!=='none')break;
  background=background.parentElement;
 }
 if(background&&background!==activeDoc.body){event.preventDefault();event.stopPropagation();imagePickerForDocument(background,activeDoc,save);return;}
 const button=target.closest('button,[role="button"]');
 if(button){event.preventDefault();event.stopPropagation();linkPicker(button,(_value,textValue)=>{
  if(textValue!==undefined){const walker=activeDoc.createTreeWalker(button,activeDoc.defaultView.NodeFilter.SHOW_TEXT),nodes=[];let node;while((node=walker.nextNode()))nodes.push(node);if(nodes.length){nodes[0].nodeValue=textValue;nodes.slice(1).forEach(item=>{item.nodeValue='';});}else button.appendChild(activeDoc.createTextNode(textValue));}save();
 });}
};
const unifiedPaletteButtons=Array.from(root.querySelectorAll('[data-unified-palette]'));
const unifiedBackgroundMediaButton=root.querySelector('[data-unified-background-media]');
const unifiedPosterButton=root.querySelector('[data-unified-poster]');
const unifiedMoveUpButton=root.querySelector('[data-unified-move-up]'),unifiedMoveDownButton=root.querySelector('[data-unified-move-down]'),unifiedDuplicateButton=root.querySelector('[data-unified-duplicate]'),unifiedRemoveButton=root.querySelector('[data-unified-remove]'),unifiedAddButtons=Array.from(root.querySelectorAll('[data-unified-add]'));
const unifiedOwner=()=>{const section=data.sections[selected]||data.sections[0];return section?sectionRegistry.get(sectionKey(section)):null;};
const unifiedRoots=(activeDoc,owner)=>Array.from(activeDoc.querySelectorAll('[data-section-key]')).filter(node=>node.getAttribute('data-section-key')===owner?.key);
const unifiedBackgroundTarget=(activeDoc,owner)=>{
 const roots=unifiedRoots(activeDoc,owner);
 for(const rootNode of roots){if(rootNode.matches('.hero,section.hero'))return rootNode;const nested=rootNode.querySelector('.hero,section.hero');if(nested)return nested;}
 for(const rootNode of roots){if(rootNode.matches('section'))return rootNode;const nested=rootNode.querySelector('section');if(nested)return nested;}
 return roots[0]||null;
};
const refreshUnifiedTools=()=>{
 const owner=unifiedOwner(),section=owner?.section,active=unifiedPreviewOpen&&!!section;
 unifiedPaletteButtons.forEach(button=>button.disabled=!active);
 if(unifiedBackgroundMediaButton){unifiedBackgroundMediaButton.disabled=!active||section.type==='text'||section.type==='cards';unifiedBackgroundMediaButton.textContent=section?.type==='html'?'تصویر/ویدئوی پس‌زمینه':'تصویر/ویدئوی محتوای سکشن';}
 if(unifiedPosterButton){const activeDoc=unifiedPreviewFrame?.contentDocument;const hasHtmlVideo=owner&&activeDoc?unifiedRoots(activeDoc,owner).some(node=>node.matches('video')||node.querySelector('video')):false;unifiedPosterButton.disabled=!active||(section.type==='html'?!hasHtmlVideo:!section.video_url);}
 if(unifiedMoveUpButton)unifiedMoveUpButton.disabled=!active||owner.index<=0;
 if(unifiedMoveDownButton)unifiedMoveDownButton.disabled=!active||owner.index>=data.sections.length-1;
 if(unifiedDuplicateButton)unifiedDuplicateButton.disabled=!active||data.sections.length>=50;
 if(unifiedRemoveButton)unifiedRemoveButton.disabled=!active;
 unifiedAddButtons.forEach(button=>button.disabled=!unifiedPreviewOpen||data.sections.length>=50);
};
const clearUnifiedBackground=target=>{
 if(!target)return;
 target.querySelectorAll(':scope > .cms-section-background__media,:scope > video.cms-video-background__media,:scope > .hero-media').forEach(media=>{if(media.tagName==='VIDEO'){media.pause();media.removeAttribute('src');media.querySelectorAll('source').forEach(source=>source.remove());media.load();}media.remove();});
 target.classList.remove('cms-section-media-background','cms-video-background','cms-image-background','background-dark','background-dark2','background-light');
 target.style.setProperty('background-image','none','important');target.style.removeProperty('background-size');target.style.removeProperty('background-position');
};
const applyUnifiedPalette=variant=>{
 const owner=unifiedOwner(),section=owner?.section,doc=unifiedPreviewFrame?.contentDocument;if(!owner||!section||!doc)return;
 if(section.type!=='html'){
  section.palette=variant;
  const region=window.CMSVisualPreview.sectionRoot(doc,owner.key);if(region){region.classList.remove('content-section--light','content-section--muted','content-section--dark');region.classList.add('content-section--'+variant);}
 }else{
  const target=unifiedBackgroundTarget(doc,owner);if(!target)return;
  clearUnifiedBackground(target);
  target.classList.add(variant==='dark'?'background-dark':variant==='muted'?'background-dark2':'background-light');
  const html=window.CMSVisualPreview.serializeSection(unifiedPreviewFrame,owner.key,{removeAttributes:['data-builder-tools-root'],removeSelectors:['[data-builder-ui]']});
  if(typeof html!=='string'||utf8Bytes(html)>1048576){status.textContent='حجم کد این سکشن از یک مگابایت بیشتر است.';return;}
  section.html=html;
 }
 scheduleSync();status.textContent='زمینه سکشن انتخاب‌شده تغییر کرد.';
};
const openUnifiedBackgroundMedia=()=>{
 const owner=unifiedOwner(),section=owner?.section,doc=unifiedPreviewFrame?.contentDocument;if(!owner||!section||!doc)return;
 if(section.type==='html'){
  const target=unifiedBackgroundTarget(doc,owner);if(!target)return;
  imagePickerForDocument(target,doc,()=>syncUnifiedSection(doc,owner));return;
 }
 if(!['hero','image_text'].includes(section.type))return;
 mediaPicker(selection=>{
  const item=Array.isArray(selection)?selection[0]:selection;if(!item||typeof item.url!=='string')return;
  const url=validImage(item.url);if(!url){status.textContent='نشانی رسانه معتبر نیست.';return;}
  if(item.mime_type?.startsWith('video/')){section.video_url=url;section.video_poster='';section.image_url='';section.image_alt='';}
  else if(item.mime_type?.startsWith('image/')){section.image_url=url;section.image_alt=(item.alt_text||'').slice(0,500);section.video_url='';section.video_poster='';}
  else return;
  scheduleSync();updateUnifiedPreview();refreshUnifiedTools();
 },{multiple:false,allowMultiple:false});
};
const openUnifiedPosterPicker=()=>{
 const owner=unifiedOwner(),section=owner?.section,doc=unifiedPreviewFrame?.contentDocument;if(!owner||!section)return;
 const htmlVideo=section.type==='html'?unifiedRoots(doc,owner).map(node=>node.matches('video')?node:node.querySelector('video')).find(Boolean):null;
 if(section.type==='html'&&!htmlVideo||section.type!=='html'&&!section.video_url)return;
 mediaPicker(selection=>{
  const item=Array.isArray(selection)?selection[0]:selection;if(!item?.mime_type?.startsWith('image/')){status.textContent='برای کاور ویدئو فقط تصویر انتخاب کنید.';return;}
  const url=validImage(item.url);if(!url){status.textContent='نشانی کاور معتبر نیست.';return;}
  if(htmlVideo){htmlVideo.poster=url;syncUnifiedSection(doc,owner);}
  else{section.video_poster=url;scheduleSync();updateUnifiedPreview();}
  refreshUnifiedTools();
 },{mimeType:'image',multiple:false,allowMultiple:false});
};
unifiedPaletteButtons.forEach(button=>button.addEventListener('click',()=>applyUnifiedPalette(button.dataset.unifiedPalette)));
unifiedBackgroundMediaButton?.addEventListener('click',openUnifiedBackgroundMedia);
unifiedPosterButton?.addEventListener('click',openUnifiedPosterPicker);
unifiedMoveUpButton?.addEventListener('click',()=>{const owner=unifiedOwner();if(owner&&owner.index>0)reorder(owner.index,owner.index-1);});
unifiedMoveDownButton?.addEventListener('click',()=>{const owner=unifiedOwner();if(owner&&owner.index<data.sections.length-1)reorder(owner.index,owner.index+1);});
unifiedDuplicateButton?.addEventListener('click',()=>{
 const owner=unifiedOwner();if(!owner)return;
 const result=window.CMSVisualPreview.sectionOperation(data.sections,'duplicate',owner.index);
 if(!result.changed)return;
 selected=result.index;sync();render();status.textContent='یک نسخه از سکشن انتخاب‌شده ساخته شد.';
});
unifiedRemoveButton?.addEventListener('click',()=>{
 const owner=unifiedOwner();if(!owner||!confirm('سکشن انتخاب‌شده حذف شود؟'))return;
 const result=window.CMSVisualPreview.sectionOperation(data.sections,'remove',owner.index);
 if(!result.changed)return;
 selected=result.index;sync();render();status.textContent='سکشن انتخاب‌شده حذف شد.';
});
const makeUnifiedSection=type=>{
 const section={type,eyebrow:type==='hero'?'معرفی':'',heading:type==='hero'?'عنوان اصلی صفحه':'عنوان بخش',body:'متن این بخش را ویرایش کنید.',image_url:'',image_alt:'',video_url:'',video_poster:'',image_position:'right',palette:'light'};
 if(type==='cards'){section.columns=3;section.items=[{title:'عنوان اول',body:'توضیح کارت اول.'},{title:'عنوان دوم',body:'توضیح کارت دوم.'},{title:'عنوان سوم',body:'توضیح کارت سوم.'}];}
 return section;
};
unifiedAddButtons.forEach(button=>button.addEventListener('click',()=>{
 if(data.sections.length>=50)return;
 const type=button.dataset.unifiedAdd;if(!['text','hero','image_text','cards'].includes(type))return;
 const owner=unifiedOwner(),insertAt=owner?owner.index+1:data.sections.length;
 const result=window.CMSVisualPreview.sectionOperation(data.sections,'insert',insertAt,makeUnifiedSection(type));if(!result.changed)return;selected=result.index;sync();render();status.textContent='سکشن جدید اضافه شد.';
}));

const registerUnifiedSections=()=>{sectionRegistry.clear();data.sections.forEach((section,index)=>sectionRegistry.register(sectionKey(section),section,index));};
const resolveUnifiedOwner=(activeDoc,target)=>{let element=target;if(element?.nodeType===3)element=element.parentElement;if(!element||element.ownerDocument!==activeDoc)return null;const region=element.closest?.('[data-section-key]');if(!region)return null;const key=region.getAttribute('data-section-key');if(!key)return null;let owner=sectionRegistry.get(key);if(!owner){const index=data.sections.findIndex(section=>sectionKey(section)===key);if(index>=0){sectionRegistry.register(key,data.sections[index],index);owner=sectionRegistry.get(key);}}return owner;};
const updateUnifiedPreview=()=>{
 if(!unifiedPreviewFrame)return;
 registerUnifiedSections();
 const sections=[];let hasPrimaryHeading=false;
 data.sections.forEach(section=>{
  const key=sectionKey(section);
  if(section.type==='html'){sections.push({key,html:section.html});return;}
  const hasHeading=typeof section.heading==='string'&&section.heading.trim()!=='';
  sections.push({key,section,primaryHeading:hasHeading&&!hasPrimaryHeading});
  if(hasHeading)hasPrimaryHeading=true;
 });
 const body=window.CMSVisualPreview.composeSections(sections)||'<p>هنوز سکشنی برای نمایش وجود ندارد.</p>';
 const base=(root.dataset.themeBase||'/theme/').replace(/\/?$/,'/');
 const assetBase=(root.dataset.cmsBase||'').replace(/\/$/,'')+'/assets/';
 const head=importedStyles+'<style>html,body{margin:0!important;padding:0!important;min-height:0!important}body{overflow:hidden!important}img,svg{cursor:pointer!important}[data-builder-tools-root]{touch-action:pan-y}@media (min-width:851px){.hero.top{height:auto!important;min-height:0!important;block-size:auto!important;min-block-size:0!important}}[data-builder-tools-root]{position:relative!important}[data-builder-tools]{position:absolute;top:12px;inset-inline-start:12px;z-index:2147483000;display:flex;align-items:flex-start;gap:6px;direction:ltr;opacity:0;visibility:hidden;pointer-events:none;transition:opacity .15s ease,visibility .15s ease}[data-builder-tools-root]:hover>[data-builder-tools],[data-builder-tools-root]:focus-within>[data-builder-tools],[data-builder-tools].is-open{opacity:1;visibility:visible;pointer-events:auto}[data-builder-tool]{touch-action:none;user-select:none;display:grid;place-items:center;width:34px;height:34px;padding:0;border:1px solid rgba(85,112,124,.35);border-radius:8px;background:rgba(255,255,255,.96);color:#294653;font:600 19px/1 sans-serif;cursor:pointer;box-shadow:0 1px 5px rgba(20,40,50,.12)}[data-builder-tool]:hover,[data-builder-tool][aria-expanded=true]{border-color:#5b9b91;background:#eaf5f2;color:#245e58}[data-builder-tool][data-action=remove]:hover{border-color:#d88f8f;background:#fff0f0;color:#a33b3b}[data-builder-popover]{position:absolute;top:40px;inset-inline-start:38px;z-index:1;display:grid;gap:5px;min-width:150px;padding:8px;border:1px solid #dce5e8;border-radius:9px;background:#fff;box-shadow:0 8px 24px rgba(20,40,50,.16);direction:rtl}[data-builder-popover][hidden]{display:none!important}[data-builder-popover] button{min-height:32px;padding:6px 9px;border:1px solid #e4eaec;border-radius:6px;background:#f8fafb;color:#34535f;font:12px sans-serif;text-align:right;cursor:pointer}[data-builder-popover] button:hover{background:#edf6f3;border-color:#c4ddd7}[data-builder-tools-root].is-builder-drop-target{outline:2px dashed #438b80!important;outline-offset:-3px!important}</style>';
 unifiedPreviewFrame.srcdoc=window.CMSVisualPreview.document({base,styles:[assetBase+'typography.css',assetBase+'style.css?v=background-picker-2',assetBase+'rtl.css',assetBase+'content-renderer.css?v=video-3'],head,body});
};
const installUnifiedSectionTools=doc=>{
 const roots=Array.from(doc.querySelectorAll('[data-section-key]')).filter(node=>!['STYLE','LINK','META','TITLE','SCRIPT'].includes(node.tagName)),seen=new Set();
 roots.forEach(region=>{
  const key=region.getAttribute('data-section-key');if(!key||seen.has(key))return;seen.add(key);
  region.setAttribute('data-builder-tools-root','');
  const owner=resolveUnifiedOwner(doc,region);if(!owner)return;
  const toolbar=doc.createElement('div');toolbar.setAttribute('data-builder-ui','');toolbar.setAttribute('data-builder-tools','');toolbar.setAttribute('contenteditable','false');toolbar.setAttribute('role','toolbar');toolbar.setAttribute('aria-label','ابزارهای سکشن '+(owner.index+1));
  const makeButton=(action,glyph,label)=>{const button=doc.createElement('button');button.type='button';button.textContent=glyph;button.setAttribute('data-builder-tool','');button.setAttribute('data-action',action);button.setAttribute('aria-label',label);button.title=label;button.tabIndex=0;return button;};
  const drag=makeButton('drag','⠿','گرفتن و جابه‌جایی سکشن'),background=makeButton('background','◐','تنظیم پس‌زمینه سکشن'),remove=makeButton('remove','×','حذف سکشن');
  const popover=doc.createElement('div');popover.setAttribute('data-builder-ui','');popover.setAttribute('data-builder-popover','');popover.hidden=true;
  const palette=[['dark','زمینه تیره'],['muted','زمینه ملایم'],['light','زمینه روشن']];
  palette.forEach(([variant,label])=>{const button=doc.createElement('button');button.type='button';button.textContent=label;button.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();const current=sectionRegistry.get(key);if(!current)return;selected=current.index;applyUnifiedPalette(variant);popover.hidden=true;background.setAttribute('aria-expanded','false');toolbar.classList.remove('is-open');});popover.append(button);});
  const media=doc.createElement('button');media.type='button';media.textContent='تصویر/ویدئوی پس‌زمینه';media.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();const current=sectionRegistry.get(key);if(!current)return;selected=current.index;openUnifiedBackgroundMedia();popover.hidden=true;background.setAttribute('aria-expanded','false');toolbar.classList.remove('is-open');});popover.append(media);
  toolbar.append(drag,background,remove,popover);region.append(toolbar);
  background.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();const open=popover.hidden;popover.hidden=!open;background.setAttribute('aria-expanded',String(open));toolbar.classList.toggle('is-open',open);});
  remove.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();const current=sectionRegistry.get(key);if(!current||!confirm('سکشن انتخاب‌شده حذف شود؟'))return;const result=window.CMSVisualPreview.sectionOperation(data.sections,'remove',current.index);if(!result.changed)return;selected=result.index;sync();render();status.textContent='سکشن حذف شد.';});
  let dragging=false,dragIndex=-1,dragPointerId=null;
  const clearDropTarget=()=>doc.querySelectorAll('[data-builder-tools-root].is-builder-drop-target').forEach(node=>node.classList.remove('is-builder-drop-target'));
  const findDropTarget=(x,y)=>{
   const stack=typeof doc.elementsFromPoint==='function'?doc.elementsFromPoint(x,y):[doc.elementFromPoint?.(x,y)];
   for(const element of stack){const candidate=element?.closest?.('[data-section-key]');if(candidate&&candidate.getAttribute('data-section-key')!==key)return candidate;}
   return null;
  };
  const removeDragListeners=()=>{
   doc.removeEventListener('pointermove',moveDrag,true);doc.removeEventListener('pointerup',finishDrag,true);doc.removeEventListener('pointercancel',cancelDrag,true);
  };
  const moveDrag=event=>{
   if(!dragging||event.pointerId!==dragPointerId)return;
   event.preventDefault();clearDropTarget();
   const target=findDropTarget(event.clientX,event.clientY);target?.classList.add('is-builder-drop-target');
  };
  const finishDrag=event=>{
   if(!dragging||event.pointerId!==dragPointerId)return;
   event.preventDefault();const target=findDropTarget(event.clientX,event.clientY),destination=target?resolveUnifiedOwner(doc,target):null;
   dragging=false;dragPointerId=null;removeDragListeners();clearDropTarget();
   if(destination){
    const rect=target.getBoundingClientRect();let to=destination.index+(event.clientY>rect.top+rect.height/2?1:0);
    if(dragIndex<to)to--;to=Math.max(0,Math.min(data.sections.length-1,to));
    if(to!==dragIndex)reorder(dragIndex,to);
   }
  };
  const cancelDrag=event=>{
   if(!dragging||event.pointerId!==dragPointerId)return;
   dragging=false;dragPointerId=null;removeDragListeners();clearDropTarget();
  };
  drag.addEventListener('pointerdown',event=>{
   if(event.button!==0||dragging)return;
   event.preventDefault();event.stopPropagation();
   const current=sectionRegistry.get(key);if(!current)return;
   dragging=true;dragIndex=current.index;dragPointerId=event.pointerId;
   try{drag.setPointerCapture(event.pointerId);}catch(_){}
   region.classList.add('is-builder-drop-target');
   doc.addEventListener('pointermove',moveDrag,true);doc.addEventListener('pointerup',finishDrag,true);doc.addEventListener('pointercancel',cancelDrag,true);
  });
  toolbar.addEventListener('click',event=>{event.stopPropagation();const current=sectionRegistry.get(key);if(current){selected=current.index;renderOutline();refreshUnifiedTools();}});
 });
};
unifiedPreviewFrame?.addEventListener('load',()=>{
 unifiedHeightObserver?.dispose();unifiedHeightObserver=null;stopUnifiedInput?.();stopUnifiedInput=null;stopUnifiedClicks?.();stopUnifiedClicks=null;
 const doc=unifiedPreviewFrame.contentDocument;
 if(!doc)return;
 installUnifiedSectionTools(doc);
 unifiedHeightObserver=window.CMSVisualPreview.observeHeight(unifiedPreviewFrame,doc);
 doc.body.contentEditable='true';doc.body.spellcheck=true;
 stopUnifiedClicks=window.CMSVisualPreview.bindDocumentEvent(unifiedPreviewFrame,'click',activeDoc=>event=>handleUnifiedPreviewClick(activeDoc,event),true);
 stopUnifiedInput=window.CMSVisualPreview.bindDocumentEvent(unifiedPreviewFrame,'input',activeDoc=>event=>{
  const target=event.target&&event.target.nodeType===1?event.target:null;
  if(!target||target.closest('[data-builder-ui]'))return;
  const owner=sectionRegistry.resolve(activeDoc,target);
  if(!owner)return;
  const section=owner.section;
  if(section.type==='html'){
   const updated=window.CMSVisualPreview.serializeSection(unifiedPreviewFrame,owner.key,{removeAttributes:['data-builder-image-target','data-builder-tools-root'],removeSelectors:['[data-builder-ui]']});
   if(typeof updated!=='string'||utf8Bytes(updated)>1048576){status.textContent='حجم کد این سکشن از یک مگابایت بیشتر است.';return;}
   section.html=updated;scheduleSync();return;
  }
  const region=window.CMSVisualPreview.sectionRoot(activeDoc,owner.key);
  if(!region)return;
  const readText=node=>node?(typeof node.innerText==='string'?node.innerText.replace(/\\r\\n|\\r/g,'\\n'):node.textContent||''):'';
  const heading=region.querySelector('.content-section__heading');
  const eyebrow=region.querySelector('.content-section__eyebrow');
  const copy=region.querySelector('.content-section__copy');
  if(heading)section.heading=readText(heading);
  if(eyebrow)section.eyebrow=readText(eyebrow);
  if(copy)section.body=readText(copy);
  if(section.type==='cards'){
   section.items=Array.from(region.querySelectorAll('.content-section__card')).slice(0,6).map(card=>({title:readText(card.querySelector('h3')),body:readText(card.querySelector('p'))}));
  }
  scheduleSync();
 });
});
const deactivateLegacyPreviewEditors=()=>{
 htmlPreviewCleanups.forEach(cleanup=>cleanup());
 htmlPreviewCleanups.clear();
};
const setUnifiedPreview=enabled=>{
 unifiedPreviewOpen=!!enabled;
 if(unifiedPreviewButton){unifiedPreviewButton.setAttribute('aria-pressed',String(unifiedPreviewOpen));unifiedPreviewButton.textContent=unifiedPreviewOpen?'بازگشت به ویرایش دیداری':'پیش‌نمایش یکپارچه صفحه';}
 if(unifiedPreviewContainer)unifiedPreviewContainer.hidden=!unifiedPreviewOpen;
 canvas.hidden=unifiedPreviewOpen;
 if(unifiedPreviewOpen){
  // The legacy per-section iframes and the unified iframe must never act as two live editors.
  deactivateLegacyPreviewEditors();
  updateUnifiedPreview();refreshUnifiedTools();
 }
 else{refreshUnifiedTools();stopUnifiedInput?.();stopUnifiedInput=null;stopUnifiedClicks?.();stopUnifiedClicks=null;unifiedHeightObserver?.dispose();unifiedHeightObserver=null;render();}
};
unifiedPreviewButton?.addEventListener('click',()=>setUnifiedPreview(!unifiedPreviewOpen));
const render=()=>{
 sectionRegistry.clear();
 htmlPreviewCleanups.forEach(cleanup=>cleanup());htmlPreviewCleanups.clear();
 canvas.querySelectorAll('video').forEach(video=>{video.pause();video.removeAttribute('src');video.querySelectorAll('source').forEach(source=>source.remove());video.load();});
 canvas.replaceChildren();
 if(!data.sections.length){canvas.append(makeInsertButton(0));renderOutline();if(unifiedPreviewOpen){updateUnifiedPreview();refreshUnifiedTools();}return;}
 let hasPrimaryHeading=false;
 data.sections.forEach((section,index)=>{
  sectionRegistry.register(sectionKey(section),section,index);
  const card=el('section','builder-section');card.dataset.sectionIndex=String(index);card.dataset.sectionKey=sectionKey(section);card.setAttribute('aria-label','سکشن '+(index+1));card.tabIndex=-1;
  const tools=el('div','builder-section-tools');
  const dragHandle=el('button','builder-tool-button builder-drag-handle','⠿');dragHandle.type='button';dragHandle.draggable=false;dragHandle.title='برای جابه‌جایی بگیرید و بکشید؛ هنگام نگه‌داشتن با چرخ موس صفحه را بالا و پایین ببرید';dragHandle.setAttribute('aria-label','دسته جابه‌جایی سکشن '+(index+1));
  dragHandle.addEventListener('pointerdown',event=>startSectionDrag(event,index,card));
  const remove=el('button','builder-tool-button is-danger','×');remove.type='button';remove.title='حذف سکشن';remove.setAttribute('aria-label','حذف سکشن '+(index+1));remove.addEventListener('click',()=>{if(confirm('این سکشن حذف شود؟')){data.sections.splice(index,1);selected=Math.min(index,data.sections.length-1);sync();render();}});
  tools.append(dragHandle,remove);card.append(tools);
  if(section.type==='html'){
   let saveHtmlVisualEdit=null,saveVisualEdit=null,previewDisposed=false,previewDoc=null,stopResize=null,resizePreview=null,stopDelegatedClicks=null,onPreviewLoad=null;
   const frame=el('iframe','builder-html-preview');frame.loading='lazy';frame.referrerPolicy='no-referrer';frame.style.height='1px';frame.setAttribute('sandbox','allow-same-origin');frame.setAttribute('allow','autoplay; fullscreen');frame.title='پیش‌نمایش و ویرایش دیداری سکشن '+(index+1);
   const cleanupEditable=window.CMSVisualPreview.bindEditable(frame,'body',()=>saveVisualEdit?.());
   const cleanupPreview=()=>{if(previewDisposed)return;previewDisposed=true;cleanupEditable();stopDelegatedClicks?.();stopDelegatedClicks=null;stopResize?.();stopResize=null;resizePreview=null;if(previewDoc){previewDoc.querySelectorAll('video').forEach(video=>{video.pause();video.removeAttribute('src');video.querySelectorAll('source').forEach(source=>source.remove());video.load();});}if(onPreviewLoad)frame.removeEventListener('load',onPreviewLoad);};
   htmlPreviewCleanups.add(cleanupPreview);
   let selectedBackgroundTarget=null;
   const backgroundTarget=doc=>(selectedBackgroundTarget?.ownerDocument===doc&&selectedBackgroundTarget.isConnected?selectedBackgroundTarget:null)||doc?.querySelector('section.hero')||doc?.querySelector('section')||Array.from(doc?.body?.children||[]).find(node=>!['STYLE','LINK','META','SCRIPT'].includes(node.tagName))||doc?.body||null;
   const backgroundOptions=[],backgroundMenu=el('div','builder-background-menu'),backgroundTargetSelect=el('select','builder-background-target');
   backgroundTargetSelect.setAttribute('aria-label','انتخاب سکشن برای تنظیم پس‌زمینه');backgroundTargetSelect.title='انتخاب سکشن هدف';backgroundMenu.append(backgroundTargetSelect);
   const backgroundControl=el('details','builder-background-control'),backgroundToggle=el('summary','builder-background-toggle','');backgroundToggle.title='تنظیم پس‌زمینه سکشن';backgroundToggle.setAttribute('aria-label','تنظیم پس‌زمینه سکشن');
   const clearBackgroundMedia=target=>{
    if(!target)return;
    target.querySelectorAll(':scope > .cms-section-background__media,:scope > video.cms-video-background__media,:scope > .hero-media').forEach(media=>{if(media.tagName==='VIDEO'){media.pause();media.removeAttribute('src');media.querySelectorAll('source').forEach(source=>source.remove());media.load();}media.remove();});
    target.classList.remove('cms-section-media-background','cms-video-background','cms-image-background','background-dark','background-dark2','background-light');
    target.style.setProperty('background-image','none','important');target.style.removeProperty('background-size');target.style.removeProperty('background-position');
   };
   const syncBackgroundSelection=()=>{
    const doc=frame.contentDocument,target=backgroundTarget(doc);if(!target)return;
    const hasMedia=!!target.querySelector(':scope > .cms-section-background__media,:scope > .hero-media,:scope > video.cms-video-background__media')||target.classList.contains('cms-video-background')||target.classList.contains('cms-image-background');
    const activeVariant=hasMedia?null:['background-dark','background-dark2','background-light'].find(name=>target.classList.contains(name));
    backgroundOptions.forEach(({button,kind,value})=>{
     const active=kind==='palette'?activeVariant===value:!activeVariant&&hasMedia;
     button.classList.toggle('is-active',active);button.setAttribute('aria-pressed',String(active));
    });
   };
   const closeBackgroundControl=()=>{
    const pageX=window.scrollX,pageY=window.scrollY;
    backgroundToggle.focus({preventScroll:true});
    backgroundControl.open=false;
    const restore=()=>window.scrollTo({left:pageX,top:pageY,behavior:'instant'});
    restore();requestAnimationFrame(()=>{restore();requestAnimationFrame(restore);});
   };
   const applyBackgroundPreset=variant=>{
    const doc=frame.contentDocument,target=backgroundTarget(doc);if(!target){status.textContent='عنصر مناسبی برای پس‌زمینه پیدا نشد.';return;}
    clearBackgroundMedia(target);target.classList.add(variant);syncBackgroundSelection();saveHtmlVisualEdit?.();status.textContent='پس‌زمینه سکشن تغییر کرد.';
   };
   const applyBackgroundMedia=item=>{
    const doc=frame.contentDocument,target=backgroundTarget(doc);if(!target){status.textContent='عنصر مناسبی برای پس‌زمینه پیدا نشد.';return;}
    const url=validImage(item?.url),isVideo=typeof item?.mime_type==='string'&&item.mime_type.startsWith('video/'),isImage=typeof item?.mime_type==='string'&&item.mime_type.startsWith('image/');
    if(!url||(!isImage&&!isVideo)){status.textContent='فقط تصویر یا ویدئوی معتبر از کتابخانه رسانه قابل انتخاب است.';return;}
    const previous=target.querySelector(':scope > .cms-section-background__media,:scope > .hero-media,:scope > video.cms-video-background__media');
    let poster='';
    if(previous){if(previous.tagName==='VIDEO')poster=previous.poster||'';if(previous.tagName==='VIDEO'){previous.pause();previous.removeAttribute('src');previous.querySelectorAll('source').forEach(source=>source.remove());previous.load();}previous.remove();}
    target.classList.remove('cms-video-background','cms-image-background','background-dark','background-dark2','background-light');
    target.style.setProperty('background-image','none','important');target.style.removeProperty('background-size');target.style.removeProperty('background-position');
    target.classList.add('cms-section-media-background');
    const media=doc.createElement(isVideo?'video':'img');
    media.className='cms-section-background__media'+(target.classList.contains('hero')?' hero-media':'');
    if(isVideo){
     media.muted=true;media.defaultMuted=true;media.autoplay=true;media.loop=true;media.playsInline=true;media.preload='auto';media.setAttribute('muted','');media.setAttribute('autoplay','');media.setAttribute('loop','');media.setAttribute('playsinline','');media.setAttribute('aria-hidden','true');
     if(poster)media.poster=poster;
     media.addEventListener('error',()=>{status.textContent='ویدئو انتخاب شد اما مرورگر نتوانست فایل را پخش کند؛ نوع فایل و دسترسی نشانی رسانه را بررسی کنید.';});
     media.addEventListener('loadeddata',()=>{status.textContent='ویدئوی پس‌زمینه بارگذاری شد.';});
     media.src=url;target.prepend(media);media.load();
     const playback=media.play();if(playback&&typeof playback.catch==='function')playback.catch(()=>{status.textContent='ویدئو بارگذاری شد اما پخش خودکار مسدود شد؛ مجوز autoplay مرورگر را بررسی کنید.';});
     status.textContent='در حال بارگذاری ویدئوی پس‌زمینه…';
    }else{
     media.alt=typeof item.alt_text==='string'?item.alt_text.slice(0,500):'';
     media.addEventListener('error',()=>{status.textContent='تصویر انتخاب شد اما مرورگر نتوانست فایل را بارگذاری کند؛ نشانی رسانه را بررسی کنید.';});
     media.addEventListener('load',()=>{status.textContent='تصویر پس‌زمینه بارگذاری شد.';});
     media.src=url;target.prepend(media);status.textContent='در حال بارگذاری تصویر پس‌زمینه…';
    }
    syncBackgroundSelection();saveHtmlVisualEdit?.();
   };
   [['background-dark','بک تیره'],['background-dark2','بک تیره ۲'],['background-light','بک روشن']].forEach(([variant,label])=>{
    const option=el('button','builder-background-option',label);option.type='button';option.setAttribute('aria-pressed','false');
    option.addEventListener('click',()=>{applyBackgroundPreset(variant);closeBackgroundControl();});
    backgroundOptions.push({button:option,kind:'palette',value:variant});backgroundMenu.append(option);
   });
   const mediaOption=el('button','builder-background-option is-media','+ انتخاب عکس یا ویدئو');mediaOption.type='button';mediaOption.setAttribute('aria-pressed','false');
   mediaOption.addEventListener('click',()=>{closeBackgroundControl();mediaPicker(item=>applyBackgroundMedia(item),{multiple:false,allowMultiple:false});});
   backgroundOptions.push({button:mediaOption,kind:'media'});backgroundMenu.append(mediaOption);
   backgroundControl.append(backgroundToggle,backgroundMenu);tools.append(backgroundControl);card.append(tools);

   const base=(root.dataset.themeBase||'/theme/').replace(/\/?$/,'/');
   const assetBase=(root.dataset.cmsBase||'').replace(/\/$/,'')+'/assets/';
    const head='<style>html,body{margin:0!important;padding:0!important;overflow:hidden!important}body{min-height:0!important;cursor:text!important}h1,h2,h3,h4,h5,h6,p,li,span,strong,em,small,blockquote,figcaption,label{cursor:text!important}a,button,[role="button"],img,svg[viewBox="0 0 24 24"],[data-builder-image-target]{cursor:pointer!important}video.cms-video-media{display:block;width:100%;max-width:100%;height:auto;object-fit:cover}.cms-video-background,.cms-section-media-background{position:relative;isolation:isolate}.cms-video-background__media,.cms-section-media-background>.cms-section-background__media{position:absolute!important;inset:0!important;z-index:0!important;width:100%!important;height:100%!important;max-width:none!important;max-height:none!important;object-fit:cover!important;pointer-events:none!important}.cms-section-media-background>.hero-media{z-index:-2!important}.cms-section-media-background>:not(.cms-section-background__media){position:relative;z-index:1}</style>'+importedStyles;
    frame.srcdoc=window.CMSVisualPreview.document({base,styles:[assetBase+'style.css?v=background-picker-2',assetBase+'rtl.css?v=1'],head,body:previewMarkup(section.html)});
   onPreviewLoad=()=>{
    if(previewDisposed||!frame.isConnected)return;
    stopResize?.();stopResize=null;resizePreview=null;
    try{
     const doc=frame.contentDocument;if(!doc)return;previewDoc=doc;doc.body.dataset.sectionKey=sectionKey(section);
     const backgroundCandidates=Array.from(doc.querySelectorAll('section,[data-page-section-id],.hero')).filter((node,index,list)=>list.indexOf(node)===index).slice(0,50);
     backgroundTargetSelect.replaceChildren();
     backgroundCandidates.forEach((node,index)=>{const option=document.createElement('option');option.value=String(index);const label=node.querySelector('h1,h2,h3')?.textContent?.trim()||node.getAttribute('data-page-section-id')||Array.from(node.classList).slice(0,2).join(' ')||'سکشن '+(index+1);option.textContent=(index+1)+'. '+label.replace(/\s+/g,' ').slice(0,80);backgroundTargetSelect.append(option);});
     const preferredBackgroundIndex=backgroundCandidates.findIndex(node=>node.matches('section.hero,.hero'));
     const initialBackgroundIndex=preferredBackgroundIndex>=0?preferredBackgroundIndex:0;
     selectedBackgroundTarget=backgroundCandidates[initialBackgroundIndex]||null;backgroundTargetSelect.value=String(initialBackgroundIndex);backgroundTargetSelect.disabled=backgroundCandidates.length<2;
     backgroundTargetSelect.onchange=()=>{selectedBackgroundTarget=backgroundCandidates[Number(backgroundTargetSelect.value)]||null;syncBackgroundSelection();status.textContent='سکشن هدف پس‌زمینه تغییر کرد.';};
      const heightObserver=window.CMSVisualPreview.observeHeight(frame,doc);resizePreview=heightObserver.resize;stopResize=heightObserver.dispose;
     saveVisualEdit=()=>{const updated=window.CMSVisualPreview.serializeEditable(frame,'body',{removeSelectors:['[data-builder-control]'],removeAttributes:['data-builder-image-target']});if(typeof updated!=='string')return false;if(utf8Bytes(updated)<=maxSourceBytes){section.html=updated;scheduleSync();resizePreview?.();return true;}status.textContent='حجم کد سکشن بیش از یک مگابایت است.';return false;};
     doc.body.contentEditable='true';doc.body.spellcheck=true;
     saveHtmlVisualEdit=saveVisualEdit;
     syncBackgroundSelection();
     const imagePickerForElement=(element,activeDoc=doc)=>imagePickerForDocument(element,activeDoc,saveVisualEdit);
     let removedImageTitles=false;
     doc.querySelectorAll('img').forEach(image=>{image.style.removeProperty('cursor');if(image.hasAttribute('title')){image.removeAttribute('title');removedImageTitles=true;}});
     doc.querySelectorAll('svg[viewBox="0 0 24 24"]').forEach(icon=>{icon.style.removeProperty('cursor');icon.title=icon.getAttribute('aria-label')||'برای تغییر آیکون کلیک کنید';});
     doc.querySelectorAll('[style*="background" i],[class*="hero" i],[class*="background" i],[class*="image" i],[class*="banner" i]').forEach(element=>{if(doc.defaultView.getComputedStyle(element).backgroundImage!=='none'){element.setAttribute('data-builder-image-target','');element.style.removeProperty('cursor');if(element.hasAttribute('title')){element.removeAttribute('title');removedImageTitles=true;}}});
     if(removedImageTitles)saveVisualEdit();
     stopDelegatedClicks=window.CMSVisualPreview.bindDocumentEvent(frame,'click',activeDoc=>event=>{
      const target=event.target&&event.target.nodeType===1?event.target:null;if(!target)return;
      const owner=sectionRegistry.resolve(activeDoc,target);if(!owner||owner.section!==section)return;
      if(target.closest('video')){event.stopPropagation();return;}
      const vector=target.closest('svg');
      if(vector&&vector.getAttribute('viewBox')==='0 0 24 24'){event.preventDefault();event.stopPropagation();iconPicker(vector,activeDoc,saveVisualEdit);return;}
      const image=target.closest('img');
      if(image){event.preventDefault();event.stopPropagation();imagePickerForElement(image,activeDoc);return;}
      let background=target;
      while(background&&background!==activeDoc.body){
       if(background.classList?.contains('cms-video-background')||activeDoc.defaultView.getComputedStyle(background).backgroundImage!=='none')break;
       background=background.parentElement;
      }
      if(background&&background!==activeDoc.body){event.preventDefault();event.stopPropagation();imagePickerForElement(background,activeDoc);return;}
      const anchor=target.closest('a');
      if(anchor){event.preventDefault();event.stopPropagation();linkPicker(anchor,(value,textValue)=>{if(textValue!==undefined){const walker=activeDoc.createTreeWalker(anchor,NodeFilter.SHOW_TEXT),nodes=[];let node;while((node=walker.nextNode()))nodes.push(node);if(nodes.length){nodes[0].nodeValue=textValue;nodes.slice(1).forEach(item=>{item.nodeValue='';});}else anchor.appendChild(activeDoc.createTextNode(textValue));}if(value)anchor.setAttribute('href',value);else anchor.removeAttribute('href');saveVisualEdit();});return;}
      const button=target.closest('button,[role="button"]');
      if(button){event.preventDefault();event.stopPropagation();linkPicker(button,(_value,textValue)=>{if(textValue!==undefined){const walker=activeDoc.createTreeWalker(button,NodeFilter.SHOW_TEXT),nodes=[];let node;while((node=walker.nextNode()))nodes.push(node);if(nodes.length){nodes[0].nodeValue=textValue;nodes.slice(1).forEach(item=>{item.nodeValue='';});}else button.appendChild(activeDoc.createTextNode(textValue));}saveVisualEdit();});}
     },true);
    }catch(_){if(!previewDisposed)status.textContent='ویرایش دیداری این سکشن در دسترس نیست؛ از حالت کد استفاده کن.';}
   };
   frame.addEventListener('load',onPreviewLoad);
   card.append(frame);
  }else{
   const body=el('div','builder-section-body'),heading=el(section.heading&&!hasPrimaryHeading?'h1':'h2','builder-heading',section.heading||'');if(section.heading)hasPrimaryHeading=true;heading.contentEditable='true';heading.style.cursor='text';heading.addEventListener('input',()=>{section.heading=heading.textContent||'';scheduleSync();});
   const copy=el('p','builder-copy',section.body||'');copy.contentEditable='true';copy.style.cursor='text';copy.addEventListener('input',()=>{section.body=copy.textContent||'';scheduleSync();});body.append(heading,copy);
   if(['hero','image_text'].includes(section.type)||section.image_url||section.video_url){
    const imageWrap=el('div','builder-image-wrap');
    if(section.video_url){
     const video=el('video','builder-video-preview');video.src=validImage(section.video_url)||'';video.poster=validImage(section.video_poster)||'';video.controls=true;video.preload='metadata';video.playsInline=true;
     video.addEventListener('error',()=>{if(!imageWrap.querySelector('.builder-media-missing'))imageWrap.prepend(el('p','builder-media-missing','فایل ویدئو در دسترس نیست؛ آن را تعویض کن.'));});
     imageWrap.append(video);
    }else if(section.image_url){
     const choose=el('button','builder-image-choose');choose.type='button';choose.style.cursor='pointer';choose.title='انتخاب یا جایگزینی تصویر از کتابخانه رسانه';choose.setAttribute('aria-label','انتخاب تصویر از کتابخانه رسانه');choose.addEventListener('click',()=>chooseMediaForSection(index));
     const image=el('img','builder-image');image.loading='lazy';image.decoding='async';image.src=validImage(section.image_url)||'';image.alt=section.image_alt||'';image.addEventListener('error',()=>{if(!choose.querySelector('.builder-media-missing'))choose.prepend(el('span','builder-media-missing','فایل تصویر در دسترس نیست؛ برای جایگزینی کلیک کن.'));});choose.append(image,el('span','','تغییر تصویر'));imageWrap.append(choose);
    }else if(section.type==='hero'||section.type==='image_text'){
     const choose=el('button','builder-image-placeholder','＋ انتخاب تصویر از کتابخانه رسانه');choose.type='button';choose.style.cursor='pointer';choose.title='انتخاب تصویر از کتابخانه رسانه';choose.setAttribute('aria-label','انتخاب تصویر از کتابخانه رسانه');choose.addEventListener('click',()=>chooseMediaForSection(index));imageWrap.append(choose);
    }
    if(['hero','image_text'].includes(section.type)){
     const mediaActions=el('div','builder-media-actions');
     const videoButton=el('button','builder-media-action',section.video_url?'تعویض ویدئو':'انتخاب ویدئو');videoButton.type='button';videoButton.addEventListener('click',()=>chooseVideoForSection(index));mediaActions.append(videoButton);
     if(section.video_url){
      const posterButton=el('button','builder-media-action',section.video_poster?'تعویض کاور':'انتخاب کاور');posterButton.type='button';posterButton.addEventListener('click',()=>chooseVideoPosterForSection(index));if(section.video_poster){const removePoster=el('button','builder-media-action is-danger','حذف کاور');removePoster.type='button';removePoster.addEventListener('click',()=>removeVideoPosterForSection(index));mediaActions.append(removePoster);}
      const imageButton=el('button','builder-media-action','تبدیل به تصویر');imageButton.type='button';imageButton.addEventListener('click',()=>chooseMediaForSection(index));
      const removeVideo=el('button','builder-media-action is-danger','حذف ویدئو');removeVideo.type='button';removeVideo.addEventListener('click',()=>removeVideoForSection(index));mediaActions.append(posterButton,imageButton,removeVideo);
     }
     imageWrap.append(mediaActions);
    }
    card.classList.add('image-'+(section.image_position==='left'?'left':'right'));card.append(imageWrap);
   }
   card.append(body);
  }
  canvas.append(card);
 });
 canvas.append(makeInsertButton(data.sections.length));
 renderOutline();
 if(unifiedPreviewOpen){updateUnifiedPreview();refreshUnifiedTools();}
};
canvas.addEventListener('focusout',event=>{if(!canvas.contains(event.relatedTarget))render();});
try{if(utf8Bytes(source.value)>maxSourceBytes)throw new Error('حجم محتوای JSON از پنج مگابایت بیشتر است.');data=normalize(JSON.parse(source.value));}catch(error){data=normalize({sections:[]});sourceInvalid=true;status.classList.add('is-error');status.textContent=error instanceof Error?error.message:'ساختار JSON معتبر نیست؛ ابتدا آن را اصلاح کنید.';}
const featuredField=source.form.querySelector('[data-featured-image]'),featuredPreview=featuredField?.querySelector('[data-featured-image-preview]'),featuredRemove=featuredField?.querySelector('[data-featured-image-remove]');
const renderFeaturedImage=()=>{if(!featuredField)return;featuredPreview.replaceChildren();const item=data.featured_image;if(item){const image=el('img');image.src=item.url;image.alt=item.alt_text;image.loading='lazy';image.decoding='async';image.addEventListener('error',()=>{image.hidden=true;if(!featuredPreview.querySelector('.builder-media-missing'))featuredPreview.append(el('span','builder-media-missing','تصویر شاخص در دسترس نیست؛ برای تعویض کلیک کنید.'));});featuredPreview.append(image);featuredPreview.setAttribute('aria-label','تغییر تصویر شاخص');featuredPreview.classList.add('has-image');featuredRemove.hidden=false;}else{featuredPreview.append(el('span','featured-image-add','+'));featuredPreview.setAttribute('aria-label','انتخاب تصویر شاخص');featuredPreview.classList.remove('has-image');featuredRemove.hidden=true;}};
featuredPreview?.addEventListener('click',()=>mediaPicker(item=>{if(!item?.mime_type?.startsWith('image/')){status.textContent='برای تصویر شاخص فقط فایل تصویری قابل انتخاب است.';return;}const url=validImage(item.url);if(!url){status.textContent='نشانی تصویر شاخص معتبر نیست.';return;}data.featured_image={id:item.id,url:item.media_url,alt_text:typeof item.alt_text==='string'?item.alt_text.slice(0,500):''};sync();renderFeaturedImage();},{mimeType:'image',allowMultiple:false}));
featuredRemove?.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();data.featured_image=null;sync();renderFeaturedImage();});
renderFeaturedImage();
if(!sourceInvalid){const firstHtml=data.sections.find(section=>section.type==='html');if(firstHtml){const styleDoc=new DOMParser().parseFromString(firstHtml.html,'text/html');importedStyles=collectHeadStyles(styleDoc);}}
titleInput?.addEventListener('input',()=>{if(sourceInvalid)return;data.title=titleInput.value;scheduleSync();});
buttons.forEach(b=>b.addEventListener('click',()=>{if(sourceInvalid){status.textContent='ابتدا ساختار JSON نامعتبر را اصلاح کنید.';return;}if(data.sections.length>=50){status.textContent='حداکثر ۵۰ سکشن در هر محتوا مجاز است.';return;}const type=b.dataset.addSection;if(!allowed.has(type))return;const section={type,eyebrow:type==='hero'?'معرفی':'',heading:type==='hero'?'عنوان اصلی صفحه':'عنوان بخش',body:'متن این بخش را انتخاب کنید و همین‌جا ویرایش کنید.',image_url:'',image_alt:'',video_url:'',video_poster:'',image_position:'right',palette:'light'};if(type==='cards'){section.columns=3;section.items=[{title:'عنوان اول',body:'توضیح کارت اول.'},{title:'عنوان دوم',body:'توضیح کارت دوم.'},{title:'عنوان سوم',body:'توضیح کارت سوم.'}];}data.sections.push(section);selected=data.sections.length-1;sync();render();canvas.lastElementChild?.scrollIntoView({behavior:'smooth',block:'center'});}));
source.addEventListener('change',()=>{try{if(utf8Bytes(source.value)>maxSourceBytes)throw new Error('حجم محتوای JSON از پنج مگابایت بیشتر است.');data=normalize(JSON.parse(source.value));sourceInvalid=false;status.classList.remove('is-error');status.textContent='ساختار پیشرفته بارگذاری شد.';sync();render();}catch(error){sourceInvalid=true;status.textContent=error instanceof Error?error.message:'ساختار JSON معتبر نیست؛ قبل از ذخیره آن را اصلاح کنید.';}});
source.form.addEventListener('submit',event=>{
 if(formSubmitting){event.preventDefault();return;}
 try{
  if(sourceInvalid)throw new Error('ساختار JSON نامعتبر است؛ ابتدا خطا را اصلاح کنید.');
  if(source.value!==lastSyncedValue){try{data=normalize(JSON.parse(source.value));sourceInvalid=false;}catch(error){sourceInvalid=true;throw error;}}
  flushSync();
  if(htmlEditor&&!htmlEditor.closest('.builder-html-label').hidden){
   data.sections=parsePageSections(htmlEditor.value);
   source.value=JSON.stringify(data,null,2);
  }
  if(utf8Bytes(source.value)>maxSourceBytes)throw new Error('حجم محتوای JSON از پنج مگابایت بیشتر است.');
  data=normalize(JSON.parse(source.value));sourceInvalid=false;status.classList.remove('is-error');sync();
  if(event.submitter?.formTarget!=='_blank')formSubmitting=true;
 }catch(error){
  event.preventDefault();status.classList.add('is-error');
  status.textContent=error instanceof Error?error.message:'ساختار HTML یا JSON معتبر نیست؛ ابتدا آن را اصلاح کنید.';
 }
});
if(!sourceInvalid){source.value=JSON.stringify(data,null,2);lastSyncedValue=source.value;}
let formSubmitting=false;
const initialSavedValue=source.value;
window.addEventListener('beforeunload',event=>{
 if(formSubmitting)return;
 if(syncTimer||sourceInvalid||source.value!==initialSavedValue){event.preventDefault();event.returnValue='';}
});
const htmlFromSections=()=>data.sections.map(section=>section.type==='html'?section.html:'<section><h2>'+String(section.heading||'').replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]))+'</h2><p>'+String(section.body||'').replace(/[&<>]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;'}[c]))+'</p></section>').join('\n\n');
const setMode=mode=>{
 const code=mode==='code';
 const htmlLabel=htmlEditor?.closest('.builder-html-label');
 if(!htmlEditor||!htmlLabel){status.textContent='ویرایشگر HTML در دسترس نیست.';return;}
 if(code){
  setUnifiedPreview(false);if(unifiedPreviewButton)unifiedPreviewButton.hidden=true;
  htmlEditor.value=htmlFromSections();
  canvas.hidden=true;if(outline)outline.hidden=true;if(structure)structure.hidden=true;
  const toolbar=root.querySelector('.builder-toolbar');if(toolbar)toolbar.hidden=true;
  htmlLabel.hidden=false;htmlEditor.hidden=false;
  visualMode?.setAttribute('aria-pressed','false');codeMode?.setAttribute('aria-pressed','true');
  status.classList.remove('is-error');
  status.textContent='فقط کد سکشن‌ها را وارد کنید؛ برای برگشت، «دیداری» را بزنید.';
  htmlEditor.focus();
  return;
 }
 let parsedSections;
 try{
  parsedSections=parsePageSections(htmlEditor.value);
 }catch(error){
  status.classList.add('is-error');
  status.textContent=error instanceof Error?error.message:'HTML معتبر نیست؛ کد را اصلاح کنید و دوباره «دیداری» را بزنید.';
  htmlEditor.focus();
  return;
 }
 data.sections=parsedSections;
 sourceInvalid=false;selected=parsedSections.length?0:-1;
 if(unifiedPreviewButton)unifiedPreviewButton.hidden=false;
 /* Switch the interface back first so a rendering issue cannot trap the user in code mode. */
 htmlLabel.hidden=true;htmlEditor.hidden=false;
 canvas.hidden=false;if(outline)outline.hidden=false;if(structure)structure.hidden=false;
 const toolbar=root.querySelector('.builder-toolbar');if(toolbar)toolbar.hidden=false;
 visualMode?.setAttribute('aria-pressed','true');codeMode?.setAttribute('aria-pressed','false');
 try{sync();render();}
 catch(error){
  status.classList.add('is-error');
  status.textContent=error instanceof Error?('حالت دیداری فعال شد، اما پیش‌نمایش با خطا روبه‌رو شد: '+error.message):'حالت دیداری فعال شد، اما پیش‌نمایش بارگذاری نشد.';
  return;
 }
 status.classList.remove('is-error');
 status.textContent='کد HTML با موفقیت به '+parsedSections.length+' سکشن تبدیل شد.';
};
visualMode?.addEventListener('click',event=>{event.preventDefault();setMode('visual');});
codeMode?.addEventListener('click',event=>{event.preventDefault();setMode('code');});
const importHomeButton=root.querySelector('[data-import-home]');
importHomeButton?.addEventListener('click',async()=>{
 if(sourceInvalid){status.textContent='ابتدا ساختار فعلی محتوا را اصلاح کنید.';return;}
 if(data.sections.length&&!window.confirm('سکشن‌های فعلی با ۱۰ سکشن صفحه اصلی جایگزین شوند؟'))return;
 importHomeButton.disabled=true;
 status.classList.remove('is-error');
 status.textContent='در حال دریافت و بررسی قالب صفحه اصلی…';
 try{
  const themeBase=root.dataset.themeBase||'';
  const cmsBase=(root.dataset.cmsBase||'').replace(/\/$/,'');
  const cmsVersion=root.dataset.cmsVersion||'';
  if(!themeBase||!/^(?:\/[a-zA-Z0-9._/-]*)?$/.test(cmsBase)||cmsBase.includes('..')||!/^[0-9]+(?:\.[0-9]+){1,2}$/.test(cmsVersion))throw new Error('مسیر قالب یا نسخه دارایی‌های سایت معتبر نیست.');
  const manifestUrl=new URL('sections/home.json',themeBase);
  const sourceUrl=new URL('home.html',themeBase);
  const [manifestResponse,homeResponse]=await Promise.all([
   fetch(manifestUrl,{credentials:'same-origin',headers:{Accept:'application/json'}}),
   fetch(sourceUrl,{credentials:'same-origin',headers:{Accept:'text/html'}})
  ]);
  if(!manifestResponse.ok||!homeResponse.ok)throw new Error('فایل‌های قالب صفحه اصلی از مسیر عمومی قابل دریافت نیستند.');
  const manifest=await manifestResponse.json();
  const homeHtml=await homeResponse.text();
  if(utf8Bytes(homeHtml)>maxSourceBytes)throw new Error('حجم فایل قالب صفحه اصلی از محدوده مجاز بیشتر است.');
  if(!manifest||manifest.version!==1||manifest.source!=='../home.html'||manifest.content_source!=='theme/home.html'||!Array.isArray(manifest.sections)||manifest.sections.length!==10)throw new Error('فهرست سکشن‌های صفحه اصلی معتبر نیست.');
  const entries=manifest.sections.slice().sort((a,b)=>a.source_order-b.source_order);
  if(new Set(entries.map(entry=>entry?.id)).size!==10||!entries.every((entry,index)=>entry&&typeof entry.id==='string'&&/^home-[a-z0-9-]+$/.test(entry.id)&&entry.source_order===index+1&&entry.source_selector==='[data-page-section-id="'+entry.id+'"]'&&entry.editable==='html'))throw new Error('ترتیب یا شناسه سکشن‌های قالب با manifest سازگار نیست.');
  const sourceDoc=new DOMParser().parseFromString(homeHtml,'text/html');
  if(sourceDoc.querySelector('parsererror')||sourceDoc.querySelectorAll('[data-page-section-id]').length!==10)throw new Error('ساختار HTML صفحه اصلی با فهرست ۱۰ سکشن تطبیق ندارد.');
  const selectedSections=entries.map(entry=>{
   const matches=sourceDoc.querySelectorAll(entry.source_selector);
   if(matches.length!==1||matches[0].tagName.toLowerCase()!=='section')throw new Error('یکی از سکشن‌های اصلی پیدا نشد یا یکتا نیست: '+entry.id);
   return matches[0].cloneNode(true);
  });
  const lightbox=sourceDoc.querySelectorAll('.certificate-lightbox');
  if(lightbox.length!==1)throw new Error('ساختار پنجره بزرگ‌نمایی گواهی‌نامه‌ها کامل نیست.');
  selectedSections[selectedSections.length-1].append(lightbox[0].cloneNode(true));
  selectedSections.forEach(section=>{
   section.querySelectorAll('source[src="../eraee/img/header.mp4"],video[src="../eraee/img/header.mp4"]').forEach(node=>{
    node.setAttribute('src','/eraee/img/header.mp4');
   });
  });
  const importDoc=document.implementation.createHTMLDocument('');
  const allowedStyles=new Set(['typography.css','site.css','rtl.css']);
  for(const node of sourceDoc.head.querySelectorAll('link[rel="stylesheet"][href],style')){
   const copy=node.cloneNode(true);
   if(copy.tagName.toLowerCase()==='link'){
    const raw=copy.getAttribute('href')||'';
    const url=new URL(raw,sourceUrl);
    const filename=url.pathname.split('/').pop();
    if(url.origin!==window.location.origin||!url.pathname.includes('/assets/')||!allowedStyles.has(filename))throw new Error('قالب به stylesheet خارج از فهرست مجاز ارجاع می‌دهد.');
    copy.setAttribute('href',cmsBase+'/assets/'+filename+'?v='+encodeURIComponent(cmsVersion));
   }
   importDoc.head.append(copy);
  }
  selectedSections.forEach(section=>importDoc.body.append(section));
  const importedSections=parsePageSections(importDoc.documentElement.outerHTML);
  if(importedSections.length!==10)throw new Error('تبدیل قالب به سکشن‌های قابل ویرایش کامل نشد.');
  data=normalize({...data,sections:importedSections,template_assets:'akampack-home'});
  sourceInvalid=false;selected=0;sync();render();
  status.textContent='۱۰ سکشن صفحه اصلی وارد شد؛ استایل‌های قالب و اسکریپت تعاملی مجاز نیز حفظ می‌شوند.';
 }catch(error){
  status.classList.add('is-error');
  status.textContent=error instanceof Error?error.message:'واردکردن قالب صفحه اصلی ناموفق بود.';
 }finally{
  importHomeButton.disabled=false;
 }
});
render();

})();