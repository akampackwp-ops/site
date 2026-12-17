import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = readFileSync('akampack/admin/assets/builder.js', 'utf8');
const required = [
  "const reorder=",
  "contextInvoker=null,longPressTimer=0,longPressTriggered=false;",
  "const closeContextMenu=(restoreFocus=true)=>",
  "if(restoreFocus&&contextInvoker?.isConnected)contextInvoker.focus();contextInvoker=null;",
  "closeContextMenu(false);contextInvoker=canvas.querySelector",
  "if(!menu.contains(event.target))closeContextMenu(false);",
  "contextInvoker=canvas.querySelector('[data-section-index=\"'+index+'\"]');",
  "const validMediaItem=item=>",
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
  "opener=document.activeElement instanceof HTMLElement?document.activeElement:null;",
  "url.origin===mediaEndpoint.origin&&url.pathname===mediaEndpoint.path&&url.searchParams.size===1&&url.searchParams.getAll('id').length===1&&url.searchParams.get('id')===item.id&&!url.hash",
  "requestController?.abort()",
  "signal:requestController.signal",
  "typeof item.alt_text==='string'?item.alt_text.slice(0,500):''",
  "const chooseMediaForSection=i=>mediaPicker(item=>",
  "if(!image){status.textContent='نشانی تصویر انتخاب‌شده معتبر نیست؛ تصویر قبلی حفظ شد.';return;}",
  "img.addEventListener('click',editImageUrl)",
  "img.setAttribute('aria-label','جایگزینی تصویر از کتابخانه رسانه')",
  "تصویر بارگذاری نشد؛ برای انتخاب تصویر جایگزین کلیک کنید",
  "placeholder.addEventListener('click',()=>chooseMediaForSection(i))",
  "chooseImage.addEventListener('click',()=>{if(!sourceInvalid)chooseMediaForSection(i);})",
  "drag.addEventListener('dragstart'",
  "card.addEventListener('drop'",
  "card.addEventListener('contextmenu'",
  "longPressTimer=window.setTimeout",
  "longPressPointerId=event.pointerId",
  "Math.hypot(event.clientX-longPressStartX,event.clientY-longPressStartY)>10",
  "JSON.parse(JSON.stringify(data.sections[index]))",
  "event.key==='ContextMenu'",
  "['ArrowDown','ArrowUp','Home','End'].includes(event.key)",
  "menu.querySelectorAll('button:not(:disabled)')",
  "if(event.key==='Tab')",
  "if(current===-1){event.preventDefault();(event.shiftKey?items[items.length-1]:items[0]).focus();}",
  "event.shiftKey&&current===0",
  "!event.shiftKey&&current===items.length-1",
  "[['بالا',-1],['پایین',1]]",
];

for (const marker of required) {
  assert.ok(source.includes(marker), 'Missing builder interaction: ' + marker);
}

console.log('OK: builder drag/drop, context menu, long-press, duplicate and keyboard hooks');
