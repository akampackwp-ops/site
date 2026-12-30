(() => {
'use strict';
// Background controls use a single media element and report the active section background explicitly.
const root=document.querySelector('[data-content-builder]'),source=document.querySelector('[name="source_json"]'),titleInput=document.getElementById('page-title-input');
if(!root||!source||!source.form)return;
const canvas=root.querySelector('[data-builder-canvas]')||document.createElement('div'),outline=root.querySelector('[data-builder-outline]'),structure=root.querySelector('.builder-structure'),status=root.querySelector('[data-builder-status]')||document.createElement('p'),htmlEditor=root.querySelector('[data-html-source]'),visualMode=document.querySelector('[data-mode-visual]'),codeMode=document.querySelector('[data-mode-code]');
const buttons=root.querySelectorAll('[data-add-section]'),allowed=new Set(['hero','text','image_text','cards','html']);
const utf8Bytes=value=>new TextEncoder().encode(value).length,maxSourceBytes=5242880;
const featuredMediaUrl=id=>(root.dataset.cmsBase||'').replace(/\/$/,'')+'/media.php?id='+encodeURIComponent(id);
const utf8Prefix=(value,maxBytes)=>{let result='',bytes=0;for(const character of value){const size=utf8Bytes(character);if(bytes+size>maxBytes)break;result+=character;bytes+=size;}return result;};
let data={},selected=-1,importedStyles='';
const sectionIdPattern=/^[A-Za-z0-9][A-Za-z0-9_-]{0,79}$/;
const newSectionId=()=>{const bytes=new Uint8Array(16);if(window.crypto?.getRandomValues)window.crypto.getRandomValues(bytes);else for(let i=0;i<bytes.length;i++)bytes[i]=Math.floor(Math.random()*256);return 'sec-'+Array.from(bytes,value=>value.toString(16).padStart(2,'0')).join('');};
const sectionRegistry=window.CMSVisualPreview.createSectionRegistry();
const sectionKey=section=>{if(!section||typeof section!=='object')return '';if(!sectionIdPattern.test(section.section_id||''))section.section_id=newSectionId();return section.section_id;};
const el=(tag,cls,txt)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(txt!==undefined)n.textContent=txt;return n;};
const confirmInBuilder=(message,onConfirm)=>{
 const layer=el('div','builder-confirm-layer'),panel=el('section','builder-confirm-panel'),textNode=el('p','',message),actions=el('div','builder-confirm-actions'),cancel=el('button','builder-confirm-cancel','انصراف'),accept=el('button','builder-confirm-accept','تأیید');
 layer.setAttribute('role','presentation');panel.setAttribute('role','alertdialog');panel.setAttribute('aria-modal','true');panel.setAttribute('aria-label','تأیید عملیات');cancel.type=accept.type='button';
 const close=()=>{layer.remove();document.removeEventListener('keydown',keydown,true);};
 const keydown=event=>{if(event.key==='Escape'){event.preventDefault();close();}};
 cancel.addEventListener('click',close);accept.addEventListener('click',()=>{close();onConfirm?.();});
 actions.append(cancel,accept);panel.append(textNode,actions);layer.append(panel);document.body.append(layer);document.addEventListener('keydown',keydown,true);cancel.focus();
};
status.classList.add('builder-status');status.setAttribute('role','status');status.setAttribute('aria-live','polite');status.setAttribute('aria-atomic','true');status.remove();
const collectHeadStyles=doc=>Array.from(doc.head.querySelectorAll('link[rel="stylesheet"][href],style')).map(node=>node.outerHTML).join('\n');
const rebasePreviewMarkup=raw=>{
 const base=(root.dataset.cmsBase||'').replace(/\/$/,'');
 const parsed=new DOMParser().parseFromString('<!doctype html><html><body>'+raw+'</body></html>','text/html');
 const rewrite=value=>typeof value==='string'?value.replace(/^\/akampack(?=\/|[?#]|$)/i,base):value;
 parsed.querySelectorAll('*').forEach(node=>{
  ['href','src','poster','data-src','data-video-src'].forEach(name=>{
   if(node.hasAttribute(name))node.setAttribute(name,rewrite(node.getAttribute(name)));
  });
  if(node.hasAttribute('style'))node.setAttribute('style',node.getAttribute('style').replace(/url\((\s*["']?)\/akampack(?=\/|[?#])/gi,(match,quote)=>'url('+quote+base));
 });
 parsed.querySelectorAll('style').forEach(node=>{
  node.textContent=(node.textContent||'').replace(/url\((\s*["']?)\/akampack(?=\/|[?#])/gi,(match,quote)=>'url('+quote+base);
 });
 return parsed.body.innerHTML;
};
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
   if(name.startsWith('on')||['srcdoc','action','formaction','ping','autofocus'].includes(name)||/^javascript:/i.test(value)||/^data:/i.test(value)&&!['src'].includes(name))node.removeAttribute(attribute.name);
  });
 });
 parsed.querySelectorAll('a[target]').forEach(node=>{const target=(node.getAttribute('target')||'').trim().toLowerCase();if(!['_blank','_self','_parent','_top'].includes(target)){node.removeAttribute('target');return;}node.setAttribute('target',target);if(target==='_blank')node.setAttribute('rel','noopener noreferrer');});
 return parsed.body.innerHTML;
};
const addSectionIdentityToMarkup=(markup,sectionId)=>{
 if(typeof markup!=='string'||!sectionIdPattern.test(sectionId))return markup;
 const parsed=new DOMParser().parseFromString('<!doctype html><html><body>'+markup+'</body></html>','text/html');
 const roots=Array.from(parsed.body.children).filter(node=>!['STYLE','LINK','META','TITLE','SCRIPT'].includes(node.tagName));
 const target=roots.find(node=>node.tagName==='SECTION')||roots[0];
 if(target)target.setAttribute('data-page-section-id',sectionId);
 return parsed.body.innerHTML;
};
const parsePageSections=raw=>{
 if(typeof raw!=='string'||utf8Bytes(raw)>maxSourceBytes)throw new Error('حجم HTML از پنج مگابایت بیشتر است.');
 if(root.hasAttribute('data-builder-raw-html'))return raw.trim()?[{type:'html',section_id:(()=>{const doc=new DOMParser().parseFromString(raw,'text/html'),node=Array.from(doc.body.children).find(item=>!['STYLE','LINK','META','TITLE','SCRIPT'].includes(item.tagName));const id=node?.getAttribute('data-page-section-id')||'';return sectionIdPattern.test(id)?id:newSectionId();})(),html:raw}]:[];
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
 if(roots.length>50)return [{type:'html',section_id:newSectionId(),html:raw}];
 return roots.map((node,index)=>{const savedId=node.getAttribute('data-page-section-id')||'';return {type:'html',section_id:sectionIdPattern.test(savedId)?savedId:newSectionId(),html:(index===0&&styles?styles+'\n':'')+node.outerHTML};});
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
 if(value.featured_image!==undefined&&value.featured_image!==null){const item=value.featured_image;if(!item||typeof item!=='object'||Array.isArray(item)||Object.keys(item).some(key=>!['id','url','alt_text'].includes(key))||typeof item.id!=='string'||item.id.length<1||item.id.length>128||typeof item.url!=='string'||validImage(item.url)!==item.url||typeof item.alt_text!=='string'||utf8Bytes(item.alt_text)>500)throw new Error('اطلاعات تصویر شاخص معتبر نیست.');featuredImage={id:item.id,url:featuredMediaUrl(item.id),alt_text:item.alt_text};}
 const templateAssets=value.template_assets??null;
 if(templateAssets!==null&&templateAssets!=='akampack-home')throw new Error('قالب یا دارایی اختصاصی محتوا پشتیبانی نمی‌شود.');
 const sections=Object.prototype.hasOwnProperty.call(value,'sections')?value.sections:[];
 if(!Array.isArray(sections))throw new Error('فهرست سکشن‌ها باید آرایه باشد.');
 if(sections.length>50)throw new Error('حداکثر ۵۰ سکشن مجاز است.');
 const keys=new Set(['type','section_id','eyebrow','heading','body','image_url','image_alt','image_caption','video_url','video_poster','image_position','palette','items','columns','html']);
 const seenSectionIds=new Set();
 const normalized=sections.map(s=>{
  if(!s||typeof s!=='object'||Array.isArray(s)||!allowed.has(s.type))throw new Error('نوع یا ساختار یکی از سکشن‌ها معتبر نیست.');
  if(Object.keys(s).some(k=>!keys.has(k)))throw new Error('یکی از سکشن‌ها دارای فیلد پشتیبانی‌نشده است.');
  let sectionId=typeof s.section_id==='string'&&sectionIdPattern.test(s.section_id)?s.section_id:'';
  if(!sectionId||seenSectionIds.has(sectionId)){do{sectionId=newSectionId();}while(seenSectionIds.has(sectionId));}
  seenSectionIds.add(sectionId);
  if(s.type==='html'){if(Object.keys(s).some(k=>!['type','section_id','html'].includes(k))||typeof s.html!=='string'||!s.html.trim()||utf8Bytes(s.html)>maxSourceBytes)throw new Error('کد HTML سکشن نامعتبر یا بیش از پنج مگابایت است.');return {type:'html',section_id:sectionId,html:s.html};}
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
  return {type:s.type,section_id:sectionId,eyebrow:s.eyebrow||'',heading:s.heading??'عنوان بخش',body:s.body||'',image_url:image,image_alt:Object.prototype.hasOwnProperty.call(s,'image_alt')?s.image_alt:(s.heading||''),image_caption:caption,video_url:video,video_poster:poster,image_position:s.image_position||'right',palette:s.palette||'light',...(s.type==='cards'?{items,columns}: {})};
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
 const confirm=el('button','builder-media-confirm','تأیید انتخاب‌ها');confirm.type='button';confirm.hidden=true;confirm.addEventListener('click',()=>{if(!multiple)return;const chosen=Array.from(selectedItems.values());restoreFocus=false;dialog.close();onSelect?.(chosen);});
 dialog.append(close,heading,search,multiLabel,message,list,pages,confirm);document.body.append(dialog);
 let onSelect=null,opener=null,restoreFocus=true,requestSequence=0,requestController=null,multiple=false,selectedItems=new Map(),initialSelectedItems=new Map(),preselectedIds=new Set(),deselectedIds=new Set(),singleSelectedId='',lastFocusedIndex=-1,pointerSelecting=false,scrollSnapshot=null,activeSearch='',searchTimer=0;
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
  lastFocusedIndex=-1;pointerSelecting=false;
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
   const itemIds=new Set();for(const item of result.items){if(itemIds.has(item.id))throw new Error('invalid media picker response: شناسه تکراری در فهرست فایل‌ها');itemIds.add(item.id);}
   if(!Number.isSafeInteger(result.total)||result.total<0)throw new Error('invalid media picker response: تعداد کل فایل‌ها معتبر نیست');
   if(!Number.isSafeInteger(result.page)||result.page<1)throw new Error('invalid media picker response: شماره صفحه معتبر نیست');
   if(!Number.isSafeInteger(result.total_pages)||result.total_pages!==Math.max(1,Math.ceil(result.total/36)))throw new Error('invalid media picker response: تعداد صفحات با تعداد کل فایل‌ها سازگار نیست');
   if(result.page>result.total_pages)throw new Error('invalid media picker response: شماره صفحه از تعداد صفحات بیشتر است');
   if(result.items.length>result.total)throw new Error('invalid media picker response: تعداد فایل‌های این صفحه از تعداد کل بیشتر است');
   message.textContent=result.total?result.total+' فایل در کتابخانه':(activeSearch?'فایلی با این عبارت جست‌وجو پیدا نشد.':'هنوز فایلی در کتابخانه نیست.');
   result.items.forEach(item=>{
    if(multiple&&preselectedIds.has(item.id)&&!deselectedIds.has(item.id)&&!selectedItems.has(item.id))selectedItems.set(item.id,item);
    const card=el('article','builder-media-item'),preview=item.mime_type.startsWith('video/')?el('video','builder-media-preview'):el('img','builder-media-preview');
    preview.src=item.url;
    if(preview.tagName==='IMG'){preview.alt=item.alt_text;preview.loading='lazy';}
    else{preview.muted=true;preview.preload='metadata';preview.playsInline=true;}
    preview.addEventListener('error',()=>{preview.hidden=true;card.classList.add('is-unavailable');card.classList.remove('is-selected');card.setAttribute('aria-disabled','true');card.setAttribute('aria-pressed','false');card.tabIndex=-1;card.title='فایل در دسترس نیست؛ امکان انتخاب آن وجود ندارد.';if(multiple&&selectedItems.delete(item.id)){deselectedIds.add(item.id);confirm.textContent=selectedItems.size?'تأیید '+selectedItems.size+' تصویر':'حذف همه تصاویر';confirm.disabled=false;}});
    card.dataset.mediaId=item.id;card.tabIndex=0;card.setAttribute('role','button');card.setAttribute('aria-label','انتخاب '+(item.mime_type.startsWith('video/')?'ویدئو':'تصویر'));
    const toggleItem=()=>{
     if(selectedItems.has(item.id)){selectedItems.delete(item.id);deselectedIds.add(item.id);}else{selectedItems.set(item.id,item);deselectedIds.delete(item.id);}
     card.classList.toggle('is-selected',selectedItems.has(item.id));card.setAttribute('aria-pressed',String(selectedItems.has(item.id)));
     confirm.textContent=selectedItems.size?'تأیید '+selectedItems.size+' تصویر':'حذف همه تصاویر';confirm.disabled=false;
    };
    const selectItem=event=>{
     pointerSelecting=false;
     if(card.classList.contains('is-unavailable'))return;
     if(multiple){
      const current=result.items.indexOf(item);
      if(event?.shiftKey&&lastFocusedIndex>=0){
       const cards=Array.from(list.querySelectorAll('.builder-media-item')),from=Math.min(lastFocusedIndex,current),to=Math.max(lastFocusedIndex,current);
       cards.slice(from,to+1).forEach(entry=>{
        const id=entry.dataset.mediaId,match=result.items.find(candidate=>candidate.id===id);
        if(id&&match&&!selectedItems.has(id)){selectedItems.set(id,match);entry.classList.add('is-selected');entry.setAttribute('aria-pressed','true');}
       });
       confirm.textContent=selectedItems.size?'تأیید '+selectedItems.size+' تصویر':'حذف همه تصاویر';confirm.disabled=false;
      }else toggleItem();
      lastFocusedIndex=current;return;
     }
     card.classList.add('is-selected');card.setAttribute('aria-pressed','true');restoreFocus=false;dialog.close();onSelect?.(item);
    };
    card.addEventListener('click',event=>selectItem(event));
    card.addEventListener('keydown',event=>{if(event.target!==card||!['Enter',' '].includes(event.key))return;event.preventDefault();selectItem(event);});
    card.addEventListener('pointerdown',event=>{pointerSelecting=true;if(multiple&&!event.shiftKey)lastFocusedIndex=result.items.indexOf(item);});card.addEventListener('focus',()=>{if(multiple&&!pointerSelecting)lastFocusedIndex=result.items.indexOf(item);});
    preview.addEventListener('click',event=>{event.stopPropagation();selectItem(event);});
    if(multiple&&selectedItems.has(item.id)){card.classList.add('is-selected');card.setAttribute('aria-pressed','true');}
    else if(!multiple&&singleSelectedId===item.id){card.classList.add('is-selected');card.setAttribute('aria-pressed','true');}
    else card.setAttribute('aria-pressed','false');
    card.append(preview);list.append(card);
   });
   if(multiple){confirm.textContent=selectedItems.size?'تأیید '+selectedItems.size+' تصویر':'حذف همه تصاویر';confirm.disabled=false;}
   if(result.total_pages>1){const previous=el('button','','صفحه قبل');previous.type='button';previous.disabled=result.page<=1;previous.addEventListener('click',()=>load(result.page-1));const current=el('span','',result.page+' از '+result.total_pages);const next=el('button','','صفحه بعد');next.type='button';next.disabled=result.page>=result.total_pages;next.addEventListener('click',()=>load(result.page+1));pages.append(previous,current,next);}
  }catch(error){if(sequence!==requestSequence||error.name==='AbortError')return;const detail=error&&typeof error.message==='string'?error.message.slice(0,160):'خطای نامشخص';message.textContent=failureMessage+' (جزئیات: '+detail+')';}
 };
 search.addEventListener('input',()=>{
  if(searchTimer)clearTimeout(searchTimer);
  searchTimer=0;
  activeSearch=search.value.trim();
  if(utf8Bytes(activeSearch)>200){
   requestSequence++;requestController?.abort();
   list.replaceChildren();pages.replaceChildren();
   message.textContent='عبارت جست‌وجو حداکثر ۲۰۰ بایت UTF-8 باشد.';
   return;
  }
  searchTimer=setTimeout(()=>{searchTimer=0;load(1);},250);
 });
 multiToggle.addEventListener('change',()=>{multiple=multiToggle.checked;selectedItems.clear();if(multiple)initialSelectedItems.forEach((item,id)=>selectedItems.set(id,item));deselectedIds.clear();if(multiple)confirm.textContent='تأیید انتخاب‌ها';confirm.hidden=!multiple;confirm.disabled=false;load(1);});

 const restorePageScroll=()=>{if(!scrollSnapshot)return;window.scrollTo({top:scrollSnapshot.top,left:scrollSnapshot.left,behavior:'instant'});if(scrollSnapshot.frame?.isConnected&&scrollSnapshot.frameView)scrollSnapshot.frameView.scrollTo({top:scrollSnapshot.frameTop,left:scrollSnapshot.frameLeft,behavior:'instant'});};dialog.addEventListener('close',()=>{requestSequence++;requestController?.abort();if(searchTimer)clearTimeout(searchTimer);searchTimer=0;if(restoreFocus&&opener?.isConnected)opener.focus({preventScroll:true});restorePageScroll();scrollSnapshot=null;restoreFocus=true;opener=null;});
 let activeMimeType='';
  return (callback,options={})=>{onSelect=callback;activeMimeType=['image','video'].includes(options.mimeType)?options.mimeType:'';activeSearch='';search.value='';if(searchTimer)clearTimeout(searchTimer);searchTimer=0;multiple=options.multiple===true;lastFocusedIndex=-1;pointerSelecting=false;selectedItems.clear();initialSelectedItems.clear();preselectedIds=new Set(Array.isArray(options.selectedIds)?options.selectedIds.filter(id=>typeof id==='string'):[]);deselectedIds.clear();singleSelectedId=typeof options.selectedId==='string'?options.selectedId:'';if(Array.isArray(options.selectedItems))options.selectedItems.forEach(item=>{if(item&&typeof item.id==='string'&&typeof item.url==='string'){selectedItems.set(item.id,item);initialSelectedItems.set(item.id,item);}});preselectedIds=new Set([...preselectedIds,...selectedItems.keys()]);multiToggle.checked=multiple;multiLabel.hidden=options.allowMultiple===false;multiToggle.disabled=options.allowMultiple===false;confirm.hidden=!multiple;confirm.disabled=true;confirm.textContent='تأیید انتخاب‌ها';opener=document.activeElement instanceof HTMLElement?document.activeElement:null;const frame=opener?.tagName==='IFRAME'?opener:null,frameView=frame?.contentWindow||null;scrollSnapshot={top:window.scrollY,left:window.scrollX,frame,frameView,frameTop:frameView?.scrollY||0,frameLeft:frameView?.scrollX||0};restoreFocus=true;dialog.showModal();requestAnimationFrame(restorePageScroll);load(1);};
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
  const targetClasses=(activeTarget?.getAttribute('class')||'').split(/\s+/);const selectedIconName=activeTarget?.getAttribute('data-icon-name')||targetClasses.find(name=>allEntries.some(entry=>name===entry.name||name==='icon-'+entry.name))?.replace(/^icon-/,'')||'';
  filtered.forEach(item=>{const button=el('button','builder-icon-item'),preview=el('img','builder-icon-preview'),name=el('span','builder-icon-name',item.name);button.type='button';button.classList.toggle('is-selected',selectedIconName===item.name);button.setAttribute('aria-pressed',String(selectedIconName===item.name));preview.src=item.url;preview.alt='';preview.loading='lazy';button.append(preview,name);button.addEventListener('click',async()=>{const current=++sequence;button.disabled=true;message.textContent='در حال جایگزینی آیکون…';try{const response=await fetch(item.url,{credentials:'same-origin',cache:'force-cache',headers:{Accept:'image/svg+xml'}});if(!response.ok||response.redirected||(response.headers.get('content-type')||'').split(';',1)[0].trim().toLowerCase()!=='image/svg+xml')throw new Error('icon file unavailable');const markup=await response.text();if(markup.length>30000)throw new Error('icon file too large');const parsed=new DOMParser().parseFromString(markup,'image/svg+xml');const source=parsed.documentElement;if(source.localName!=='svg'||parsed.querySelector('parsererror'))throw new Error('invalid svg');const svgNodes=[source,...source.querySelectorAll('*')],allowedElements=new Set(['svg','g','path','circle','rect','line','polyline','polygon','ellipse','defs','lineargradient','radialgradient','stop','clippath','mask','symbol','use','title','desc']);const allowedAttributes=new Set(['xmlns','xmlns:xlink','viewbox','width','height','fill','stroke','stroke-width','stroke-linecap','stroke-linejoin','stroke-miterlimit','stroke-dasharray','stroke-dashoffset','stroke-opacity','fill-opacity','fill-rule','clip-rule','opacity','transform','d','x','y','cx','cy','r','rx','ry','x1','x2','y1','y2','points','offset','stop-color','stop-opacity','gradientunits','gradienttransform','spreadmethod','preserveaspectratio','vector-effect','shape-rendering','id','class','role','aria-label','aria-hidden','focusable','href','xlink:href','clip-path','mask']);if(svgNodes.length>500||svgNodes.some(node=>!allowedElements.has(node.localName.toLowerCase())))throw new Error('invalid svg elements');for(const node of svgNodes){let depth=0,parent=node;while(parent&&parent!==source){depth++;parent=parent.parentElement;}if(depth>20)throw new Error('svg nesting too deep');for(const attr of Array.from(node.attributes)){const name=attr.name.toLowerCase(),value=attr.value.trim(),localReference=/^url\(\s*#[A-Za-z_][\w:.-]*\s*\)$/i.test(value);if(!allowedAttributes.has(name)||/^on/i.test(name)||/javascript:/i.test(value)||(/url\s*\(/i.test(value)&&!localReference)||(['href','xlink:href'].includes(name)&&!/^#[A-Za-z_][\w:.-]*$/.test(value)))node.removeAttribute(attr.name);}}const replacement=activeDocument.importNode(source,true);for(const attr of ['class','width','height','role','aria-label','aria-hidden','focusable']){const value=activeTarget?.getAttribute(attr);if(value!==null&&value!==undefined)replacement.setAttribute(attr,value);}if(!replacement.hasAttribute('width'))replacement.setAttribute('width','24');if(!replacement.hasAttribute('height'))replacement.setAttribute('height','24');replacement.setAttribute('data-icon-name',item.name);if(current!==sequence||!activeTarget?.isConnected)return;activeTarget.replaceWith(replacement);saveCallback?.();dialog.close();}catch(_){message.textContent='جایگزینی آیکون انجام نشد؛ آیکون قبلی حفظ شد.';button.disabled=false;}});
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
 urlInput.type='text';urlInput.inputMode='url';urlInput.maxLength=2048;urlInput.placeholder='https://example.com یا /contact/';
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
 if(!outline)return;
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
  ['تکثیر سکشن',()=>{if(data.sections.length>=50){status.textContent='حداکثر ۵۰ سکشن مجاز است.';return;}const duplicate=JSON.parse(JSON.stringify(data.sections[index]));duplicate.section_id=newSectionId();data.sections.splice(index+1,0,duplicate);selected=index+1;sync();render();canvas.querySelector('[data-section-index="'+selected+'"]')?.focus();}],
  ['حذف سکشن',()=>confirmInBuilder('این سکشن حذف شود؟',()=>{data.sections.splice(index,1);selected=Math.min(index,data.sections.length-1);sync();render();const next=canvas.querySelector('[data-section-index="'+selected+'"]');if(next)next.focus();else buttons[0]?.focus();})]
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
const clearBackgroundMediaForDocument=target=>{
 if(!target)return;
 target.querySelectorAll(':scope > .cms-section-background__media,:scope > video.cms-video-background__media,:scope > .hero-media').forEach(media=>{if(media.tagName==='VIDEO'){media.pause();media.removeAttribute('src');media.querySelectorAll('source').forEach(source=>source.remove());media.load();}media.remove();});
 target.classList.remove('cms-section-media-background','cms-video-background','cms-image-background','background-dark','background-dark2','background-light','back-light','back-dark','back-dark2');
 target.style.setProperty('background-image','none','important');target.style.removeProperty('background-size');target.style.removeProperty('background-position');
};
const imagePickerForDocument=(element,activeDoc,onSave,allowVideo=false)=>{
      const backgroundVideo=element.matches?.('.cms-video-background')?element.querySelector('video.cms-video-background__media'):element.querySelector?.(':scope > video.cms-video-background__media');
      const isBackgroundVideo=!!backgroundVideo;
      const sliderSelector='[data-slider],[data-carousel],[data-gallery],.gallery,.image-gallery,.swiper,.swiper-wrapper,.slick-slider,.slick-track,.splide,.splide__list,[class*="carousel"],[class*="gallery"],[class~="slider"],[class*="-slider"],[class*="slider-"]';
      let candidate=element.parentElement;while(candidate&&candidate!==activeDoc.body){if(candidate.matches(sliderSelector)&&candidate.querySelectorAll('img').length>1)break;candidate=candidate.parentElement;}if(!candidate||candidate===activeDoc.body)candidate=null;
      const sliderImages=candidate?Array.from(candidate.querySelectorAll('img')):[];
      const isSlider=element.matches('img')&&sliderImages.length>1;
      const selectedMediaItems=(isSlider?sliderImages:(element.matches('img')?[element]:[])).map(image=>{
       const raw=image.getAttribute('src')||'',idMatch=raw.match(/[?&]id=([0-9A-HJKMNP-TV-Z]{26})(?:&|$)/);
       if(!idMatch)return null;
       const extension=(raw.split('?')[0].split('.').pop()||'').toLowerCase();
       const mime=extension==='png'?'image/png':extension==='webp'?'image/webp':'image/jpeg';
       const mediaPath=(mediaEndpointPath=>mediaEndpointPath)(new URL(root.dataset.mediaPickerUrl,window.location.href).pathname.replace('/admin/media-picker.php','/media.php'));
       return {id:idMatch[1],url:raw,media_url:mediaPath+'?id='+encodeURIComponent(idMatch[1]),mime_type:mime,name:'تصویر فعلی',alt_text:(image.getAttribute('alt')||'').slice(0,500),width:null,height:null};
      }).filter(Boolean);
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
       if(isSlider){
        const wrappers=sliderImages.map(image=>image.closest('.swiper-slide,.slick-slide,.splide__slide,li,figure')||image);
        const distinct=Array.from(new Set(wrappers));
        const wrapped=distinct.length===sliderImages.length&&distinct.every(node=>node.parentElement===distinct[0].parentElement);
        const parent=wrapped?distinct[0]?.parentElement:candidate;
        if(!parent)return;
        for(let index=0;index<items.length;index++){
         let target=sliderImages[index];
         if(!target){
          const template=wrapped?distinct[distinct.length-1]?.cloneNode(true):sliderImages[0]?.cloneNode(true);
          if(!template)continue;
          target=template.matches('img')?template:template.querySelector('img');
          if(!target)continue;
          if(wrapped)parent.append(template);else parent.append(template);
         }
         if(applyImage(target,items[index])&&target.isConnected){}
        }
        for(let index=sliderImages.length-1;index>=items.length;index--){
         const node=wrapped?distinct[index]:sliderImages[index];
         node?.remove();
        }
        status.textContent=items.length+' تصویر در گالری ثبت شد.';
       }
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
      },{multiple:isSlider,allowMultiple:isSlider,mimeType:(isSlider||isInlineImage&&!allowVideo)?'image':'',selectedId:selectedMediaItems[0]?.id||'',selectedIds:selectedMediaItems.map(item=>item.id),selectedItems:selectedMediaItems});
     };
const unifiedPreviewButton=root.querySelector('[data-unified-preview]');
const unifiedPreviewContainer=root.querySelector('[data-unified-preview-container]');
const unifiedPreviewFrame=root.querySelector('[data-unified-preview-frame]');
let unifiedPreviewOpen=true,unifiedHeightObserver=null,stopUnifiedInput=null,stopUnifiedPaste=null,stopUnifiedClicks=null,pendingUnifiedFocusKey='';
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
 activeDoc.querySelectorAll('[data-builder-tools-root].is-builder-selected').forEach(node=>node.classList.remove('is-builder-selected'));
 Array.from(activeDoc.querySelectorAll('[data-builder-tools-root]')).find(node=>node.getAttribute('data-section-key')===owner.key)?.classList.add('is-builder-selected');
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
const unifiedOwner=()=>{const section=data.sections[selected]||data.sections[0];return section?sectionRegistry.get(sectionKey(section),data.sections):null;};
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
  const palette=variant==='none'?'light':variant;
  section.palette=palette;
  const region=window.CMSVisualPreview.sectionRoot(doc,owner.key);if(region){region.classList.remove('content-section--light','content-section--muted','content-section--dark');region.classList.add('content-section--'+palette);}
 }else{
  const target=unifiedBackgroundTarget(doc,owner);if(!target)return;
  clearUnifiedBackground(target);
  target.classList.remove('back-light','back-dark','back-dark2','back-muted','back-white','background-light','background-dark','background-dark2','cms-section-media-background','cms-video-background','cms-image-background');
  ['background','background-color','background-image','background-size','background-position'].forEach(property=>target.style.removeProperty(property));
  if(variant!=='none')target.classList.add(variant==='dark'?'back-dark':variant==='muted'?'back-dark2':'back-light');
  const html=window.CMSVisualPreview.serializeSection(unifiedPreviewFrame,owner.key,{removeAttributes:['data-builder-tools-root'],removeSelectors:['[data-builder-ui]']});
  if(typeof html!=='string'||utf8Bytes(html)>1048576){status.textContent='حجم کد این سکشن از یک مگابایت بیشتر است.';return;}
  section.html=html;
 }
 scheduleSync();status.textContent=variant==='none'?'زمینه سفید اعمال شد و کلاس‌های زمینه حذف شدند.':'زمینه سکشن انتخاب‌شده تغییر کرد.';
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
 data.sections[result.index].section_id=newSectionId();
 selected=result.index;sync();render();status.textContent='یک نسخه از سکشن انتخاب‌شده ساخته شد.';
});
unifiedRemoveButton?.addEventListener('click',()=>{
 const owner=unifiedOwner();if(!owner)return;
 confirmInBuilder('سکشن انتخاب‌شده حذف شود؟',()=>{
  const current=unifiedOwner();if(!current)return;
  const result=window.CMSVisualPreview.sectionOperation(data.sections,'remove',current.index);
  if(!result.changed)return;
  selected=result.index;sync();render();status.textContent='سکشن انتخاب‌شده حذف شد.';
 });
});
const makeUnifiedSection=type=>{
 const section={type,section_id:newSectionId(),eyebrow:type==='hero'?'معرفی':'',heading:type==='hero'?'عنوان اصلی صفحه':'عنوان بخش',body:'متن این بخش را ویرایش کنید.',image_url:'',image_alt:'',video_url:'',video_poster:'',image_position:'right',palette:'light'};
 if(type==='cards'){section.columns=3;section.items=[{title:'عنوان اول',body:'توضیح کارت اول.'},{title:'عنوان دوم',body:'توضیح کارت دوم.'},{title:'عنوان سوم',body:'توضیح کارت سوم.'}];}
 return section;
};
const registerUnifiedSections=()=>{sectionRegistry.clear();data.sections.forEach((section,index)=>sectionRegistry.register(sectionKey(section),section,index));};
const resolveUnifiedOwner=(activeDoc,target)=>{let element=target;if(element?.nodeType===3)element=element.parentElement;if(!element||element.ownerDocument!==activeDoc)return null;const region=element.closest?.('[data-section-key]');if(!region)return null;const key=region.getAttribute('data-section-key');if(!key)return null;let owner=sectionRegistry.get(key,data.sections);if(!owner){const index=data.sections.findIndex(section=>sectionKey(section)===key);if(index>=0){sectionRegistry.register(key,data.sections[index],index);owner=sectionRegistry.get(key,data.sections);}}return owner;};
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
 const body=(window.CMSVisualPreview.composeSections(sections)||'<p>هنوز سکشنی برای نمایش وجود ندارد.</p>')+(root.dataset.previewTail?'<div data-builder-ui="" data-preview-tail="">'+previewMarkup(root.dataset.previewTail)+'</div>':'');
 const previewBody=rebasePreviewMarkup(body);
 const previewHead=rebasePreviewMarkup(importedStyles);
 const base=(root.dataset.themeBase||'/theme/').replace(/\/?$/,'/');
 const assetBase=(root.dataset.cmsBase||'').replace(/\/$/,'')+'/assets/';
 const overlayPreview=root.hasAttribute('data-builder-raw-html')&&!!document.querySelector('.menu-display-option input[type="checkbox"][name="overlay_enabled"]:checked');
 const previewBackground=overlayPreview?'html,body{background:#454b50!important}[data-builder-tools-root]:has(header.overlay){position:static!important}':'';
 const builderViewportHeight=Math.max(320,Math.round(window.innerHeight||720));const head=previewHead+'<style>'+previewBackground+':root{--builder-viewport-height:'+builderViewportHeight+'px}html,body{margin:0!important;padding:0!important;min-height:0!important}body{overflow:hidden!important}.product-hero{height:auto!important;min-height:0!important;block-size:auto!important;min-block-size:0!important}@media(min-width:761px){.hero.hero-portraits[data-section-id="section-09"]{height:auto!important;min-height:var(--builder-viewport-height)!important;min-block-size:var(--builder-viewport-height)!important;box-sizing:border-box!important}.hero.hero-portraits[data-section-id="section-09"] .portrait-track>.portrait{height:clamp(320px,calc(var(--builder-viewport-height) - 220px),680px)!important}}img,svg{cursor:pointer!important}[data-builder-tools-root]{touch-action:pan-y}@media (min-width:851px){.hero.top{height:auto!important;min-height:0!important;block-size:auto!important;min-block-size:0!important}}[data-builder-tools-root]{position:relative!important}[data-builder-tools]{position:absolute;top:12px;inset-inline-start:12px;z-index:2147483000;display:flex;align-items:flex-start;gap:6px;direction:ltr;opacity:0;visibility:hidden;pointer-events:none;transition:opacity .15s ease,visibility .15s ease}[data-builder-tools-root]:hover>[data-builder-tools],[data-builder-tools-root]:focus-within>[data-builder-tools],[data-builder-tools-root].is-builder-selected>[data-builder-tools],[data-builder-tools].is-open{opacity:1;visibility:visible;pointer-events:auto}[data-builder-tool]{touch-action:none;user-select:none;display:grid;place-items:center;width:34px;height:34px;padding:0;border:1px solid rgba(85,112,124,.35);border-radius:8px;background:rgba(255,255,255,.96);color:#294653;font:600 19px/1 sans-serif;cursor:pointer;box-shadow:0 1px 5px rgba(20,40,50,.12)}[data-builder-tool]:hover,[data-builder-tool][aria-expanded=true]{border-color:#5b9b91;background:#eaf5f2;color:#245e58}[data-builder-tool][data-action=remove]:hover{border-color:#d88f8f;background:#fff0f0;color:#a33b3b}[data-builder-tool][data-action=remove]>span{transform:translateY(-2px)}[data-builder-tool][data-action=code]>span{font-size:22px;transform:translateY(-2px)}[data-builder-popover]{position:absolute;top:40px;inset-inline-start:38px;z-index:1;display:grid;gap:5px;min-width:116px;width:max-content;padding:6px;border:1px solid #dce5e8;border-radius:9px;background:#fff;box-shadow:0 8px 24px rgba(20,40,50,.16);direction:rtl}[data-builder-popover][hidden]{display:none!important}[data-builder-popover] button{min-height:30px;padding:5px 6px;border:1px solid #e4eaec;border-radius:6px;background:#f8fafb;color:#34535f;font:12px sans-serif;text-align:center;cursor:pointer}[data-builder-popover] button[aria-label^="افزودن تصویر"]{width:30px;min-width:30px;justify-self:center;font-size:20px;font-weight:500;line-height:1;padding:2px}[data-builder-popover] button:hover{background:#edf6f3;border-color:#c4ddd7}[data-builder-popover] button.is-selected{background:#e5f3ee;border-color:#4b9b83;color:#205d4b;font-weight:700}[data-action=drag]{cursor:grab!important}[data-action=drag]:active{cursor:grabbing!important}[data-builder-tools-root].is-builder-drag-source{opacity:.16!important;outline:2px dashed #438b80!important;outline-offset:-4px!important}[data-builder-tools-root][data-builder-drop-position=before]::before,[data-builder-tools-root][data-builder-drop-position=after]::after{content:"";position:absolute;inset-inline:0;height:4px;margin:0;border-radius:8px;background:#267d70;box-shadow:0 0 0 3px rgba(38,125,112,.16);pointer-events:none;z-index:2147482000}[data-builder-tools-root][data-builder-drop-position=before]::before{top:0;transform:translateY(-50%)}[data-builder-tools-root][data-builder-drop-position=after]::after{bottom:0;transform:translateY(50%)}</style>';
 unifiedPreviewFrame.srcdoc=window.CMSVisualPreview.document({base,styles:[assetBase+'typography.css',assetBase+'style.css?v=global-page-split-2',assetBase+'rtl.css',assetBase+'page.css?v=portrait-hero-top-bottom-plus6-20261228',assetBase+'content-renderer.css?v=video-3'],head,body:previewBody});
};
root.addEventListener('builder:preview-tail-change',updateUnifiedPreview);
const overlayPreviewControl=document.querySelector('.menu-display-option input[type="checkbox"][name="overlay_enabled"]');
if(root.hasAttribute('data-builder-raw-html')&&overlayPreviewControl)overlayPreviewControl.addEventListener('change',updateUnifiedPreview);
const installUnifiedSectionTools=doc=>{
 const roots=Array.from(doc.querySelectorAll('[data-section-key]')).filter(node=>!['STYLE','LINK','META','TITLE','SCRIPT'].includes(node.tagName)),seen=new Set();
 roots.forEach(region=>{
  const key=region.getAttribute('data-section-key');if(!key||seen.has(key))return;seen.add(key);
  region.setAttribute('data-builder-tools-root','');
  const owner=resolveUnifiedOwner(doc,region);if(!owner)return;
  const toolbar=doc.createElement('div');toolbar.setAttribute('data-builder-ui','');toolbar.setAttribute('data-builder-tools','');toolbar.setAttribute('contenteditable','false');toolbar.setAttribute('role','toolbar');toolbar.setAttribute('aria-label','ابزارهای سکشن '+(owner.index+1));
  const makeButton=(action,glyph,label)=>{const button=doc.createElement('button'),icon=doc.createElement('span');button.type='button';icon.textContent=glyph;button.append(icon);button.setAttribute('data-builder-tool','');button.setAttribute('data-action',action);button.setAttribute('aria-label',label);button.title=label;button.tabIndex=0;return button;};
  const drag=makeButton('drag','⠿','گرفتن و جابه‌جایی سکشن'),code=makeButton('code','‹›','ویرایش کد سکشن'),background=makeButton('background','◐','تنظیم پس‌زمینه سکشن'),duplicate=makeButton('duplicate','▣','تکثیر سکشن'),remove=makeButton('remove','×','حذف سکشن');
  const popover=doc.createElement('div');popover.setAttribute('data-builder-ui','');popover.setAttribute('data-builder-popover','');popover.hidden=true;
  const palette=[['none','بدون زمینه'],['dark','زمینه تیره'],['muted','زمینه ملایم'],['light','زمینه روشن']];
  const selectedBackground=()=>{
   const current=sectionRegistry.get(key,data.sections);if(!current)return null;
   if(current.section.type!=='html')return current.section.palette==='dark'?'dark':current.section.palette==='muted'?'muted':'none';
   const target=unifiedBackgroundTarget(doc,current);if(!target)return 'none';
   if(target.classList.contains('back-dark')||target.classList.contains('background-dark'))return 'dark';
   if(target.classList.contains('back-dark2')||target.classList.contains('back-muted')||target.classList.contains('background-dark2'))return 'muted';
   if(target.classList.contains('back-light')||target.classList.contains('background-light'))return 'light';
   if(target.classList.contains('cms-section-media-background')||target.classList.contains('cms-video-background')||target.classList.contains('cms-image-background')||target.querySelector(':scope > .cms-section-background__media,:scope > video.cms-video-background__media,:scope > .hero-media'))return 'media';
   return 'none';
  };
  const paletteButtons=[];
  palette.forEach(([variant,label])=>{const button=doc.createElement('button');button.type='button';button.dataset.backgroundVariant=variant;button.textContent=label;button.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();const current=sectionRegistry.get(key,data.sections);if(!current)return;selected=current.index;applyUnifiedPalette(variant);popover.hidden=true;background.setAttribute('aria-expanded','false');toolbar.classList.remove('is-open');});paletteButtons.push([variant,button]);popover.append(button);});
  const media=doc.createElement('button');media.type='button';media.style.width='100%';media.textContent='+';media.title='افزودن تصویر یا ویدئوی پس‌زمینه';media.setAttribute('aria-label','افزودن تصویر یا ویدئوی پس‌زمینه');media.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();const current=sectionRegistry.get(key,data.sections);if(!current)return;selected=current.index;openUnifiedBackgroundMedia();popover.hidden=true;background.setAttribute('aria-expanded','false');toolbar.classList.remove('is-open');});popover.append(media);
  const refreshBackgroundSelection=()=>{
   const active=selectedBackground();
   paletteButtons.forEach(([variant,button])=>{const isSelected=active===variant;button.textContent=palette.find(item=>item[0]===variant)[1];button.classList.toggle('is-selected',isSelected);button.setAttribute('aria-pressed',String(isSelected));});
   const isMedia=active==='media';media.textContent='+';media.classList.remove('is-selected');media.setAttribute('aria-pressed','false');
  };

  const codePopover=doc.createElement('div');codePopover.setAttribute('data-builder-ui','');codePopover.setAttribute('data-builder-code-popover','');codePopover.hidden=true;
  const codeArea=doc.createElement('textarea');codeArea.className='builder-code-input';codeArea.setAttribute('aria-label','کد HTML سکشن');codeArea.spellcheck=false;codeArea.dir='ltr';codeArea.autocapitalize='off';codeArea.autocomplete='off';codeArea.wrap='soft';codePopover.style.width='210px';codePopover.style.maxWidth='calc(100vw - 16px)';codeArea.style.cssText='display:block;box-sizing:border-box;width:200px;max-width:100%;height:200px;min-height:200px;max-height:200px;resize:none;overflow-x:hidden;overflow-y:scroll;white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-word;padding:8px;border:0!important;border-radius:4px;background:#fafbfc;color:#233b49;font:12px/1.5 ui-monospace,SFMono-Regular,Consolas,monospace;direction:ltr;text-align:left;tab-size:2;outline:none!important;box-shadow:none!important;-webkit-appearance:none;appearance:none;';codeArea.addEventListener('focus',()=>{codeArea.style.setProperty('outline','none','important');codeArea.style.setProperty('border','0','important');codeArea.style.setProperty('box-shadow','none','important');});
  codePopover.append(codeArea);
  let originalCodeValue='';
  const closeCodePopover=()=>{
   if(codePopover.hidden)return;
   const current=sectionRegistry.get(key,data.sections),value=codeArea.value;
   if(current&&value!==originalCodeValue){
    if(!value.trim()){status.textContent='کد سکشن نمی‌تواند خالی باشد.';return;}
    if(utf8Bytes(value)>maxSourceBytes){status.textContent='حجم کد سکشن از پنج مگابایت بیشتر است.';return;}
    const parsed=new DOMParser().parseFromString('<!doctype html><html><body>'+value+'</body></html>','text/html');
    if(parsed.querySelector('parsererror')||!parsed.body.children.length){status.textContent='ساختار HTML سکشن معتبر نیست.';return;}
    data.sections[current.index]={type:'html',html:value};selected=current.index;
    try{sync();}catch(error){status.textContent=error instanceof Error?error.message:'ذخیره کد سکشن انجام نشد.';return;}
   }
   codePopover.hidden=true;code.setAttribute('aria-expanded','false');toolbar.classList.remove('is-open');
   if(current&&value!==originalCodeValue){render();status.textContent='کد سکشن ذخیره شد.';}
  };
  const positionCodePopover=()=>{
   const rect=code.getBoundingClientRect(),viewWidth=doc.documentElement.clientWidth,viewHeight=doc.documentElement.clientHeight;
   codePopover.style.position='fixed';codePopover.style.right='auto';codePopover.style.bottom='auto';codePopover.style.transform='none';codePopover.style.margin='0';codePopover.style.zIndex='2147483000';
   codePopover.style.width='min(520px, calc(100vw - 16px))';codePopover.style.maxWidth='calc(100vw - 16px)';
   codePopover.style.top=Math.max(8,Math.min(rect.bottom+8,viewHeight-220))+'px';codePopover.style.left='8px';
   const panelRect=codePopover.getBoundingClientRect();
   codePopover.style.left=Math.max(8,Math.min(rect.left+rect.width/2-panelRect.width/2,viewWidth-panelRect.width-8))+'px';
  };
  const openCodePopover=()=>{
   const current=sectionRegistry.get(key,data.sections);if(!current)return;
   if(current.section.type==='html'&&typeof current.section.html==='string')codeArea.value=current.section.html;
   else{
    const clone=region.cloneNode(true);
    clone.querySelectorAll('[data-builder-ui],[data-builder-tools]').forEach(node=>node.remove());
    clone.querySelectorAll('[data-builder-tools-root],[data-section-key]').forEach(node=>{node.removeAttribute('data-builder-tools-root');node.removeAttribute('data-section-key');});
    clone.removeAttribute('data-builder-tools-root');clone.removeAttribute('data-section-key');
    codeArea.value=clone.outerHTML;
   }
   selected=current.index;codePopover.hidden=false;code.setAttribute('aria-expanded','true');toolbar.classList.add('is-open');
   originalCodeValue=codeArea.value;positionCodePopover();codeArea.focus();codeArea.setSelectionRange(0,0);
  };
  toolbar.append(drag,remove,code,background,duplicate,popover,codePopover);region.append(toolbar);
  code.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();if(codePopover.hidden)openCodePopover();else closeCodePopover();});
  codeArea.addEventListener('dblclick',event=>{event.preventDefault();codeArea.select();});
  doc.addEventListener('pointerdown',event=>{
   if(!popover.hidden&&!popover.contains(event.target)&&event.target!==background&&!background.contains(event.target)){popover.hidden=true;background.setAttribute('aria-expanded','false');}
   if(!codePopover.hidden&&!codePopover.contains(event.target)&&event.target!==code&&!code.contains(event.target)){closeCodePopover();}
   if(popover.hidden&&codePopover.hidden)toolbar.classList.remove('is-open');
  },true);
  background.addEventListener('click',event=>{
   event.preventDefault();event.stopPropagation();
   const open=popover.hidden;
   if(open)refreshBackgroundSelection();
   popover.hidden=!open;background.setAttribute('aria-expanded',String(open));toolbar.classList.toggle('is-open',open);
   if(open){
    const rect=background.getBoundingClientRect(),viewWidth=doc.documentElement.clientWidth,viewHeight=doc.documentElement.clientHeight;
    popover.style.position='fixed';popover.style.right='auto';popover.style.bottom='auto';popover.style.transform='none';popover.style.margin='0';popover.style.zIndex='2147483000';
    popover.style.maxWidth='calc(100vw - 16px)';popover.style.maxHeight='min(70vh, 360px)';popover.style.overflowY='auto';
    popover.style.top=Math.max(8,Math.min(rect.bottom+8,viewHeight-48))+'px';popover.style.left='8px';
    const menuRect=popover.getBoundingClientRect();
    const left=Math.max(8,Math.min(rect.left+rect.width/2-menuRect.width/2,viewWidth-menuRect.width-8));
    popover.style.left=left+'px';
   }
  });
  
  duplicate.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();const current=sectionRegistry.get(key,data.sections);if(!current||data.sections.length>=50)return;const result=window.CMSVisualPreview.sectionOperation(data.sections,'duplicate',current.index);if(!result.changed)return;data.sections[result.index].section_id=newSectionId();selected=result.index;sync();render();status.textContent='سکشن تکثیر شد.';});
  remove.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();const current=sectionRegistry.get(key,data.sections);if(!current)return;confirmInBuilder('سکشن انتخاب‌شده حذف شود؟',()=>{const latest=sectionRegistry.get(key,data.sections);if(!latest)return;const result=window.CMSVisualPreview.sectionOperation(data.sections,'remove',latest.index);if(!result.changed)return;selected=result.index;sync();render();status.textContent='سکشن حذف شد.';});});
  let dragging=false,dragIndex=-1,dragPointerId=null,dragGhost=null,dragOffsetX=0,dragOffsetY=0,dropIndex=-1;
  const clearDropTarget=()=>doc.querySelectorAll('[data-builder-tools-root][data-builder-drop-position]').forEach(node=>node.removeAttribute('data-builder-drop-position'));
  const findDropTarget=(x,y)=>{const stack=typeof doc.elementsFromPoint==='function'?doc.elementsFromPoint(x,y):[doc.elementFromPoint?.(x,y)];for(const element of stack){const candidate=element?.closest?.('[data-section-key]');if(!candidate||candidate.getAttribute('data-section-key')===key)continue;const owner=resolveUnifiedOwner(doc,candidate);if(owner){const rect=candidate.getBoundingClientRect();return {element:candidate,owner,after:y>rect.top+rect.height/2};}}let nearest=null,nearestDistance=Infinity;Array.from(doc.querySelectorAll('[data-builder-tools-root]')).forEach(candidate=>{if(candidate.getAttribute('data-section-key')===key)return;const owner=resolveUnifiedOwner(doc,candidate);if(!owner)return;const rect=candidate.getBoundingClientRect();const after=y>rect.bottom;const distance=after?Math.abs(y-rect.bottom):Math.abs(rect.top-y);if(distance<nearestDistance){nearestDistance=distance;nearest={element:candidate,owner,after};}});return nearest;};
  const removeDragListeners=()=>{doc.removeEventListener('pointermove',moveDrag,true);doc.removeEventListener('pointerup',finishDrag,true);doc.removeEventListener('pointercancel',cancelDrag,true);doc.removeEventListener('wheel',scrollWhileDragging,true);};
  const removeDragGhost=()=>{dragGhost?.remove();dragGhost=null;region.classList.remove('is-builder-drag-source');clearDropTarget();};
  const scrollWhileDragging=event=>{if(!dragging||Math.abs(event.deltaY)<1)return;event.preventDefault();const view=doc.defaultView;const scale=event.deltaMode===1?16:event.deltaMode===2?(view?.innerHeight||800):1;const top=event.deltaY*scale,left=(event.deltaX||0)*scale;try{const pageView=view?.parent&&view.parent!==view?view.parent:view;if(pageView?.scrollBy)pageView.scrollBy({top,left,behavior:'auto'});else if(view?.scrollBy)view.scrollBy({top,left,behavior:'auto'});else{const scroller=doc.scrollingElement||doc.documentElement;scroller.scrollTop+=top;}}catch(_){if(view?.scrollBy)view.scrollBy({top,left,behavior:'auto'});else{const scroller=doc.scrollingElement||doc.documentElement;scroller.scrollTop+=top;}}};
  const moveDrag=event=>{if(!dragging||event.pointerId!==dragPointerId)return;event.preventDefault();if(dragGhost){dragGhost.style.left=Math.round(event.clientX-dragOffsetX)+'px';dragGhost.style.top=Math.round(event.clientY-dragOffsetY)+'px';}clearDropTarget();dropIndex=-1;const hit=findDropTarget(event.clientX,event.clientY);if(!hit)return;const after=hit.after;hit.element.setAttribute('data-builder-drop-position',after?'after':'before');dropIndex=Math.max(0,Math.min(data.sections.length-1,hit.owner.index+(after?1:0)));};
  const finishDrag=event=>{if(!dragging||event.pointerId!==dragPointerId)return;event.preventDefault();moveDrag(event);const destination=dropIndex;dragging=false;dragPointerId=null;removeDragListeners();removeDragGhost();if(destination>=0){let to=destination;if(dragIndex<to)to--;to=Math.max(0,Math.min(data.sections.length-1,to));if(to!==dragIndex){pendingUnifiedFocusKey=key;reorder(dragIndex,to);status.textContent='سکشن در جایگاه جدید قرار گرفت.';}}};
  const cancelDrag=event=>{if(!dragging||event.pointerId!==dragPointerId)return;dragging=false;dragPointerId=null;removeDragListeners();removeDragGhost();};
  drag.addEventListener('keydown',event=>{
   if(event.key!=='ArrowUp'&&event.key!=='ArrowDown')return;
   event.preventDefault();event.stopPropagation();
   const current=sectionRegistry.get(key,data.sections);if(!current)return;
   const destination=Math.max(0,Math.min(data.sections.length-1,current.index+(event.key==='ArrowUp'?-1:1)));
   if(destination===current.index)return;
   pendingUnifiedFocusKey=sectionKey(data.sections[destination]);
   reorder(current.index,destination);
   status.textContent='جایگاه سکشن تغییر کرد.';
  });
  drag.addEventListener('pointerdown',event=>{
   if(event.button!==0||dragging)return;event.preventDefault();event.stopPropagation();
   const current=sectionRegistry.get(key,data.sections);if(!current)return;const rect=region.getBoundingClientRect();
   dragging=true;dragIndex=current.index;dragPointerId=event.pointerId;dropIndex=-1;
   dragOffsetX=Math.max(0,Math.min(rect.width,event.clientX-rect.left));dragOffsetY=Math.max(0,Math.min(rect.height,event.clientY-rect.top));
   dragGhost=region.cloneNode(true);dragGhost.querySelectorAll('[data-builder-ui]').forEach(node=>node.remove());dragGhost.querySelectorAll('[id],[data-section-key]').forEach(node=>{node.removeAttribute('id');node.removeAttribute('data-section-key');});dragGhost.removeAttribute('id');dragGhost.removeAttribute('data-section-key');dragGhost.removeAttribute('data-builder-tools-root');dragGhost.setAttribute('aria-hidden','true');
   Object.assign(dragGhost.style,{position:'fixed',left:Math.round(event.clientX-dragOffsetX)+'px',top:Math.round(event.clientY-dragOffsetY)+'px',width:Math.round(rect.width)+'px',maxHeight:'42vh',overflow:'hidden',pointerEvents:'none',zIndex:'2147483647',opacity:'.94',transform:'scale(.985)',transformOrigin:'top left',boxShadow:'0 18px 48px rgba(12,35,43,.28)',outline:'2px solid rgba(38,125,112,.8)',outlineOffset:'2px',background:'var(--section-background, #fff)'});
   doc.body.append(dragGhost);region.classList.add('is-builder-drag-source');try{drag.setPointerCapture(event.pointerId);}catch(_){}
   doc.addEventListener('pointermove',moveDrag,true);doc.addEventListener('pointerup',finishDrag,true);doc.addEventListener('pointercancel',cancelDrag,true);doc.addEventListener('wheel',scrollWhileDragging,{capture:true,passive:false});
  });
  toolbar.addEventListener('click',event=>{event.stopPropagation();const current=sectionRegistry.get(key,data.sections);if(current){selected=current.index;renderOutline();refreshUnifiedTools();}});
 });
};
unifiedPreviewFrame?.addEventListener('load',()=>{
 unifiedHeightObserver?.dispose();unifiedHeightObserver=null;stopUnifiedInput?.();stopUnifiedInput=null;stopUnifiedPaste?.();stopUnifiedPaste=null;stopUnifiedClicks?.();stopUnifiedClicks=null;
 const doc=unifiedPreviewFrame.contentDocument;
 if(!doc)return;
 installUnifiedSectionTools(doc);
 if(pendingUnifiedFocusKey){const focusKey=pendingUnifiedFocusKey;pendingUnifiedFocusKey='';const nextRoot=Array.from(doc.querySelectorAll('[data-builder-tools-root]')).find(node=>node.getAttribute('data-section-key')===focusKey);nextRoot?.classList.add('is-builder-selected');nextRoot?.querySelector('[data-action="drag"]')?.focus();}
 unifiedHeightObserver=window.CMSVisualPreview.observeHeight(unifiedPreviewFrame,doc);
 doc.body.contentEditable='true';doc.body.spellcheck=true;
 stopUnifiedClicks=window.CMSVisualPreview.bindDocumentEvent(unifiedPreviewFrame,'click',activeDoc=>event=>handleUnifiedPreviewClick(activeDoc,event),true);
 stopUnifiedPaste=window.CMSVisualPreview.bindDocumentEvent(unifiedPreviewFrame,'paste',activeDoc=>event=>{
  const target=event.target&&event.target.nodeType===1?event.target:event.target?.parentElement;
  const editable=target?.closest('.content-section__heading,.content-section__eyebrow,.content-section__copy,.content-section__card h3,.content-section__card p');
  if(!editable||editable.closest('[data-builder-ui]'))return;
  const owner=sectionRegistry.resolve(activeDoc,editable);
  if(!owner||owner.section.type==='html')return;
  const plain=event.clipboardData?.getData('text/plain');
  if(typeof plain!=='string')return;
  const selection=activeDoc.getSelection?.();
  if(!selection?.rangeCount)return;
  const range=selection.getRangeAt(0);
  if(!editable.contains(range.commonAncestorContainer))return;
  event.preventDefault();
  range.deleteContents();
  const fragment=activeDoc.createDocumentFragment();
  const lines=plain.replace(/\r\n?/g,'\n').split('\n');
  lines.forEach((line,index)=>{if(index)fragment.append(activeDoc.createElement('br'));if(line)fragment.append(activeDoc.createTextNode(line));});
  const last=fragment.lastChild;
  range.insertNode(fragment);
  if(last){range.setStartAfter(last);range.collapse(true);selection.removeAllRanges();selection.addRange(range);}
  editable.dispatchEvent(new activeDoc.defaultView.Event('input',{bubbles:true}));
 },true);
 stopUnifiedInput=window.CMSVisualPreview.bindDocumentEvent(unifiedPreviewFrame,'input',activeDoc=>event=>{
  const target=event.target&&event.target.nodeType===1?event.target:null;
  if(!target||target.closest('[data-builder-ui]'))return;
  let owner=sectionRegistry.resolve(activeDoc,target);
  if(!owner){
   const anchor=activeDoc.getSelection?.()?.anchorNode;
   const editTarget=anchor?.nodeType===1?anchor:anchor?.parentElement;
   if(editTarget&&editTarget!==activeDoc.body)owner=sectionRegistry.resolve(activeDoc,editTarget);
  }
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
const setUnifiedPreview=enabled=>{
 unifiedPreviewOpen=!!enabled;
 if(unifiedPreviewButton){unifiedPreviewButton.setAttribute('aria-pressed',String(unifiedPreviewOpen));unifiedPreviewButton.textContent=unifiedPreviewOpen?'بازگشت به ویرایش دیداری':'پیش‌نمایش یکپارچه صفحه';}
 if(unifiedPreviewContainer)unifiedPreviewContainer.hidden=!unifiedPreviewOpen;
 canvas.hidden=unifiedPreviewOpen;
 if(unifiedPreviewOpen){
  updateUnifiedPreview();refreshUnifiedTools();
 }
 else{refreshUnifiedTools();stopUnifiedInput?.();stopUnifiedInput=null;stopUnifiedPaste?.();stopUnifiedPaste=null;stopUnifiedClicks?.();stopUnifiedClicks=null;unifiedHeightObserver?.dispose();unifiedHeightObserver=null;render();}
};
unifiedPreviewButton?.addEventListener('click',()=>setUnifiedPreview(!unifiedPreviewOpen));
const render=()=>{
 registerUnifiedSections();
 if(unifiedPreviewOpen&&selected>=0&&data.sections[selected])pendingUnifiedFocusKey=sectionKey(data.sections[selected]);
 updateUnifiedPreview();
 refreshUnifiedTools();
};
try{if(utf8Bytes(source.value)>maxSourceBytes)throw new Error('حجم محتوای JSON از پنج مگابایت بیشتر است.');data=normalize(JSON.parse(source.value));}catch(error){data=normalize({sections:[]});sourceInvalid=true;status.classList.add('is-error');status.textContent=error instanceof Error?error.message:'ساختار JSON معتبر نیست؛ ابتدا آن را اصلاح کنید.';}
const featuredField=source.form.querySelector('[data-featured-image]'),featuredPreview=featuredField?.querySelector('[data-featured-image-preview]'),featuredRemove=featuredField?.querySelector('[data-featured-image-remove]');
const renderFeaturedImage=()=>{if(!featuredField)return;featuredPreview.replaceChildren();const item=data.featured_image;if(item){const image=el('img');image.src=item.url;image.alt=item.alt_text;image.loading='lazy';image.decoding='async';image.addEventListener('error',()=>{image.hidden=true;if(!featuredPreview.querySelector('.builder-media-missing'))featuredPreview.append(el('span','builder-media-missing','تصویر شاخص در دسترس نیست؛ برای تعویض کلیک کنید.'));});featuredPreview.append(image);featuredPreview.setAttribute('aria-label','تغییر تصویر شاخص');featuredPreview.classList.add('has-image');featuredRemove.hidden=false;}else{featuredPreview.append(el('span','featured-image-add','+'));featuredPreview.setAttribute('aria-label','انتخاب تصویر شاخص');featuredPreview.classList.remove('has-image');featuredRemove.hidden=true;}};
featuredPreview?.addEventListener('click',()=>mediaPicker(item=>{if(!item?.mime_type?.startsWith('image/')){status.textContent='برای تصویر شاخص فقط فایل تصویری قابل انتخاب است.';return;}const url=validImage(item.url);if(!url){status.textContent='نشانی تصویر شاخص معتبر نیست.';return;}data.featured_image={id:item.id,url:item.media_url,alt_text:typeof item.alt_text==='string'?item.alt_text.slice(0,500):''};sync();renderFeaturedImage();},{mimeType:'image',allowMultiple:false}));
featuredRemove?.addEventListener('click',event=>{event.preventDefault();event.stopPropagation();data.featured_image=null;sync();renderFeaturedImage();});
renderFeaturedImage();
if(!sourceInvalid){const firstHtml=data.sections.find(section=>section.type==='html');if(firstHtml){const styleDoc=new DOMParser().parseFromString(firstHtml.html,'text/html');importedStyles=collectHeadStyles(styleDoc);}}
titleInput?.addEventListener('input',()=>{if(sourceInvalid)return;data.title=titleInput.value;scheduleSync();});
buttons.forEach(b=>b.addEventListener('click',()=>{if(sourceInvalid){status.textContent='ابتدا ساختار JSON نامعتبر را اصلاح کنید.';return;}if(data.sections.length>=50){status.textContent='حداکثر ۵۰ سکشن در هر محتوا مجاز است.';return;}const type=b.dataset.addSection;if(!allowed.has(type))return;const section={type,section_id:newSectionId(),eyebrow:type==='hero'?'معرفی':'',heading:type==='hero'?'عنوان اصلی صفحه':'عنوان بخش',body:'متن این بخش را انتخاب کنید و همین‌جا ویرایش کنید.',image_url:'',image_alt:'',video_url:'',video_poster:'',image_position:'right',palette:'light'};if(type==='cards'){section.columns=3;section.items=[{title:'عنوان اول',body:'توضیح کارت اول.'},{title:'عنوان دوم',body:'توضیح کارت دوم.'},{title:'عنوان سوم',body:'توضیح کارت سوم.'}];}data.sections.push(section);selected=data.sections.length-1;sync();render();canvas.lastElementChild?.scrollIntoView({behavior:'smooth',block:'center'});}));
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
  if(root.hasAttribute('data-builder-raw-html')){
   const savedHtmlField=source.form.querySelector('[data-menu-html]');
   if(savedHtmlField){
    const savedHtml=htmlFromSections();
    const hasBuilderMarker=/<div\b[^>]*\bdata-cms-builder=["']1["']/i.test(savedHtml);
    savedHtmlField.value=savedHtmlField.name==='footer_html'&&!hasBuilderMarker?'<div data-cms-builder="1">'+savedHtml+'</div>':savedHtml;
   }
  }
  if(utf8Bytes(source.value)>maxSourceBytes)throw new Error('حجم محتوای JSON از پنج مگابایت بیشتر است.');
  data=normalize(JSON.parse(source.value));sourceInvalid=false;status.classList.remove('is-error');sync();
  if(!source.form.hasAttribute('data-ajax-save')&&event.submitter?.formTarget!=='_blank')formSubmitting=true;
 }catch(error){
  event.preventDefault();status.classList.add('is-error');
  status.textContent=error instanceof Error?error.message:'ساختار HTML یا JSON معتبر نیست؛ ابتدا آن را اصلاح کنید.';
 }
});
if(!sourceInvalid){source.value=JSON.stringify(data,null,2);lastSyncedValue=source.value;}
let formSubmitting=false,formDirty=false,formRevision=0;
let initialSavedValue=source.value;
const markFormDirty=event=>{if(event.target===source)return;formDirty=true;formRevision++;};
source.form.addEventListener('input',markFormDirty);
source.form.addEventListener('change',markFormDirty);
source.form.addEventListener('submit',()=>{source.form.dataset.builderRevision=String(formRevision);},{capture:true});
document.addEventListener('cms:content-saved',event=>{
 const savedRevision=event.detail?.builderRevision;
 const savedSourceJson=event.detail?.sourceJson;
 if(typeof savedRevision!=='string'||savedRevision!==String(formRevision)||typeof savedSourceJson!=='string'||source.value!==savedSourceJson)return;
 if(syncTimer){clearTimeout(syncTimer);syncTimer=0;}
 initialSavedValue=source.value;
 formDirty=false;
});
window.addEventListener('beforeunload',event=>{
 if(formSubmitting)return;
 if(formDirty||syncTimer||syncFailed||sourceInvalid||source.value!==initialSavedValue){event.preventDefault();event.returnValue='';}
});
const htmlFromSections=()=>{
 let hasPrimaryHeading=false;
 return data.sections.map(section=>{
  if(section.type==='html')return addSectionIdentityToMarkup(section.html,section.section_id);
  const hasHeading=typeof section.heading==='string'&&section.heading.trim()!=='';
  const markup=window.CMSVisualPreview.renderStructuredSection(section,hasHeading&&!hasPrimaryHeading);
  if(hasHeading)hasPrimaryHeading=true;
  return addSectionIdentityToMarkup(markup,section.section_id);
 }).filter(Boolean).join('\\n\\n');
};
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
 setUnifiedPreview(true);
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
 status.textContent='';
};
visualMode?.addEventListener('click',event=>{event.preventDefault();setMode('visual');});
codeMode?.addEventListener('click',event=>{event.preventDefault();setMode('code');});
const importHomeButton=root.querySelector('[data-import-home]');
importHomeButton?.addEventListener('click',async()=>{
 if(sourceInvalid){status.textContent='ابتدا ساختار فعلی محتوا را اصلاح کنید.';return;}
 if(data.sections.length){confirmInBuilder('سکشن‌های فعلی با ۱۰ سکشن صفحه اصلی جایگزین شوند؟',()=>{importHomeButton.disabled=false;importHomeButton.dataset.confirmed='1';importHomeButton.click();});if(importHomeButton.dataset.confirmed==='1')delete importHomeButton.dataset.confirmed;else return;}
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
  if(new Set(entries.map(entry=>entry?.id)).size!==10||!entries.every((entry,index)=>entry&&typeof entry.id==='string'&&/^home-[a-z0-9-]+$/.test(entry.id)&&entry.source_order===index+1&&typeof entry.source_selector==='string'&&/^main > section(?:#[a-z-]+|\.[a-z-]+(?:\.[a-z-]+)*)$/.test(entry.source_selector)&&entry.editable==='html'))throw new Error('ترتیب یا شناسه سکشن‌های قالب با manifest سازگار نیست.');
  const sourceDoc=new DOMParser().parseFromString(homeHtml,'text/html');
  if(sourceDoc.querySelector('parsererror'))throw new Error('ساختار HTML صفحه اصلی قابل‌خواندن نیست.');
  const selectedSections=entries.map(entry=>{
   const matches=sourceDoc.querySelectorAll(entry.source_selector);
   if(matches.length!==1||matches[0].tagName.toLowerCase()!=='section')throw new Error('یکی از سکشن‌های اصلی پیدا نشد یا یکتا نیست: '+entry.id);
   const section=matches[0].cloneNode(true);section.removeAttribute('data-page-section-id');return section;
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