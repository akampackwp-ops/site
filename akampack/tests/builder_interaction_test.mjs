import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = readFileSync('akampack/admin/assets/builder.js', 'utf8');
const styles = readFileSync('akampack/admin/assets/builder.css', 'utf8');
const createForm = readFileSync('akampack/admin/content-create.php', 'utf8');
const editForm = readFileSync('akampack/admin/content-edit.php', 'utf8');
const required = [
  "card.setAttribute('aria-haspopup','menu');",
  "const reorder=",
  "contextInvoker=null,longPressTimer=0,longPressTriggered=false;",
  "const closeContextMenu=(restoreFocus=true)=>",
  "if(restoreFocus&&contextInvoker?.isConnected)contextInvoker.focus();contextInvoker=null;",
  "closeContextMenu(false);contextInvoker=canvas.querySelector",
  "if(!menu.contains(event.target))closeContextMenu(false);",
  "contextInvoker=canvas.querySelector('[data-section-index=\"'+index+'\"]');",
  "const validMediaItem=item=>",
  "!Number.isSafeInteger(item.width)||item.width<0||item.width>100000",
  "!result.items.every(validMediaItem)",
  "const load=async(page=1)=>{",
  "window.clearTimeout(searchTimer);searchTimer=0;",
  "if(!n.contains(range.startContainer)||!n.contains(range.endContainer))return;",
  "event.preventDefault();range.deleteContents();",
  "if(event.key!=='Enter'||event.isComposing)return;",
  "eyebrow.setAttribute('aria-multiline','true');heading.setAttribute('aria-multiline','true');copy.setAttribute('aria-multiline','true');",
  "const node=document.createTextNode('\\n');",
  "inputType:'insertLineBreak',data:'\\n'",
  "event.clipboardData?.getData('text/plain')||''",
  "range.insertNode(node);range.setStartAfter(node);range.collapse(true);",
  "new InputEvent('input',{bubbles:true,inputType:'insertFromPaste',data:text})",
  "event.dataTransfer?.getData('text/plain')||''",
  "inputType:'insertFromDrop',data:text",
  "if(!Array.from(transfer.types||[]).includes('text/plain'))",
  "if(transfer.files?.length)event.preventDefault();return;",
  "const utf8Prefix=(value,maxBytes)=>",
  "q:utf8Prefix(search.value,200)",
  "heading.id='builder-media-title';message.id='builder-media-description';dialog.setAttribute('aria-labelledby',heading.id);dialog.setAttribute('aria-describedby',message.id);",
  "image.addEventListener('error',()=>{image.hidden=true;image.alt='پیش‌نمایش تصویر در دسترس نیست';});",
  "response.redirected)throw new Error('media picker request failed or redirected')",
  "split(';',1)[0].trim().toLowerCase()!=='application/json'",
  "result.items.length>36",
  "Number.isSafeInteger(result.total_pages)",
  "result.total_pages!==Math.max(1,Math.ceil(result.total/36))",
  "result.items.length>result.total",
  "typeof item.name==='string'?item.name.slice(0,255):'تصویر بدون نام'",
  "name=el('p','builder-media-name',nameText),meta=el('p','builder-media-meta',width&&height?width+' × '+height+' پیکسل':'')",
  "item.width<=100000?item.width:0",
  "endpoint.origin!==window.location.origin||!endpoint.pathname.endsWith('/admin/media-picker.php')||endpoint.username||endpoint.password||endpoint.search||endpoint.hash",
  "if(!mediaEndpoint){message.textContent='مسیر امن کتابخانه رسانه پیکربندی نشده است.';return;}",
  "fetch(mediaEndpoint.requestUrl+'?'+params.toString()",
  "Math.min(page,100000)",
  "let onSelect=null,opener=null,requestSequence=0,searchTimer=0,requestController=null;",
  "if(opener?.isConnected)opener.focus();opener=null;",
  "restoreFocus=false;dialog.close();onSelect?.(item);",
  "if(restoreFocus&&opener?.isConnected)opener.focus();restoreFocus=true;opener=null;",
  "opener=document.activeElement instanceof HTMLElement?document.activeElement:null;",
  "url.origin===mediaEndpoint.origin&&url.pathname===mediaEndpoint.path&&url.searchParams.size===1&&url.searchParams.getAll('id').length===1&&url.searchParams.get('id')===item.id&&!url.hash",
  "requestController?.abort()",
  "signal:requestController.signal",
  "typeof item.alt_text==='string'?item.alt_text.slice(0,500):''",
  "const chooseMediaForSection=i=>mediaPicker(item=>",
  "canvas.querySelector('[data-section-index="'+i+'"] img')?.focus();",
  '.builder [contenteditable="true"]{white-space:pre-wrap}',
  "if(!image){status.textContent='نشانی تصویر انتخاب‌شده معتبر نیست؛ تصویر قبلی حفظ شد.';return;}",
  "img.addEventListener('click',editImageUrl)",
  "img.setAttribute('aria-label','جایگزینی تصویر از کتابخانه رسانه')",
  "تصویر بارگذاری نشد؛ برای انتخاب تصویر جایگزین کلیک کنید",
  "placeholder.addEventListener('click',()=>chooseMediaForSection(i))",
  "chooseImage.addEventListener('click',()=>{if(!sourceInvalid)chooseMediaForSection(i);})",
  "draggedSectionIndex=-1;",
  "draggedSectionIndex=i;event.dataTransfer.setData('text/plain',String(i));",
  "if(draggedSectionIndex<0||!Array.from(event.dataTransfer?.types||[]).includes('text/plain'))return;",
  "from===draggedSectionIndex&&from!==i",
  "canvas.querySelector('[data-section-index='+selected+']')?.focus();",
  "else buttons[0]?.focus();",
  "drag.addEventListener('dragstart'",
  "card.addEventListener('drop'",
  "card.addEventListener('contextmenu'",
  "longPressTimer=window.setTimeout",
  "longPressPointerId=event.pointerId",
  "const cancelLongPress=()=>{window.clearTimeout(longPressTimer);longPressTimer=0;longPressPointerId=null;longPressTriggered=false;};",
  "window.addEventListener('blur',cancelLongPress);",
  "if(document.visibilityState==='hidden')cancelLongPress();",
  "longPressTimer=0;longPressPointerId=null;if(name==='pointercancel')longPressTriggered=false;",
  "Math.hypot(event.clientX-longPressStartX,event.clientY-longPressStartY)>10",
  "JSON.parse(JSON.stringify(data.sections[index]))",
  "split(';',1)[0].trim().toLowerCase()!=='text/html'",
  "canvas.querySelector('[data-section-index=\"'+selected+'\"]')?.focus();",
  "if(next)next.focus();else buttons[0]?.focus();",
  "event.key==='ContextMenu'",
  "['ArrowDown','ArrowUp','Home','End'].includes(event.key)",
  "menu.querySelectorAll('button:not(:disabled)')",
  "if(event.key==='Tab')",
  "if(current===-1){event.preventDefault();(event.shiftKey?items[items.length-1]:items[0]).focus();}",
  "event.shiftKey&&current===0",
  "!event.shiftKey&&current===items.length-1",
  "[['بالا',-1],['پایین',1]]",
  "allowed=new Set(['hero','text','image_text','cards','html'])",
  "if(s.type==='cards')",
  "s.items.length<1||s.items.length>6",
  "const grid=el('div','builder-cards')",
  "const addCard=el('button','builder-card-add','افزودن کارت')",
  "section.items=[{title:'عنوان اول',body:'توضیح کارت اول.'}",
  "data-add-section=\"cards\"",
  "builder-card-remove",
  "data-mode-visual",
  "data-mode-code",
  "new DOMParser().parseFromString(raw,'text/html')",
  "type:'html',html:node.outerHTML",
  "frame.setAttribute('sandbox','allow-same-origin')",
  "builder-html-preview",
  "status.textContent='HTML به '+sections.length",


];

for (const marker of required) {
  assert.ok(source.includes(marker), 'Missing builder interaction: ' + marker);
}

assert.ok(styles.includes('.builder-context-menu{position:fixed;z-index:10000;display:grid;min-width:170px;max-width:calc(100vw - 16px);max-height:calc(100vh - 16px);overflow:auto;'), 'Context menu must remain usable within narrow and short viewports');
assert.ok(createForm.includes('data-media-picker-url=') && createForm.includes("'/admin/media-picker.php'"), 'new content builder must configure the media picker endpoint');
assert.ok(editForm.includes('data-media-picker-url=') && editForm.includes("'/admin/media-picker.php'"), 'existing content builder must configure the media picker endpoint');
assert.ok(createForm.includes('data-section-library-url') && editForm.includes('data-section-library-url'), 'new and existing content builders must expose the reusable section library');
assert.ok(builderSource.includes('builder-insert') && builderSource.includes('libraryPicker(index)'), 'visual builder must add plus insertion points between sections');
assert.ok(createForm.includes('data-html-source') && editForm.includes('data-html-source'), 'both forms must expose the full-page HTML editor');
assert.ok(!createForm.includes('name="excerpt"') && !editForm.includes('name="excerpt"'), 'excerpt field is removed from the content editor');
assert.ok(createForm.includes('name="seo_keyword"') && editForm.includes('name="seo_keyword"'), 'both forms expose SEO keyword metadata');

console.log('OK: builder drag/drop, context menu, long-press, duplicate and keyboard hooks');
