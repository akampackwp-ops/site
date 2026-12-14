(()=>{"use strict";
const KEY="section-review-data-v3";
const LEGACY_KEY=[97,107,97,109,45,100,101,109,111,45,115,101,99,116,105,111,110,45,114,101,118,105,101,119,45,118,51].map(String.fromCharCode).join("");
const page=decodeURIComponent(location.pathname.split("/").filter(Boolean).pop()||"index.html");
const scriptBase=document.currentScript?.src||location.href;
const read=()=>{try{const current=localStorage.getItem(KEY);const legacy=localStorage.getItem(LEGACY_KEY);if(current)return JSON.parse(current);if(legacy){localStorage.setItem(KEY,legacy);return JSON.parse(legacy)}return {}}catch(e){return {}}};
const write=d=>localStorage.setItem(KEY,JSON.stringify(d));
let data=read(),targets=[];
const clean=s=>String(s||"").replaceAll(String.fromCharCode(10)," ").replaceAll(String.fromCharCode(13)," ").split(" ").filter(Boolean).join(" ").trim().slice(0,70);
function getTargets(){
 const list=[...document.querySelectorAll("section")].map((el,i)=>({el,id:"section-"+(i+1)}));
 [...document.querySelectorAll("header")].forEach((el,i)=>list.push({el,id:"header-"+(i+1)}));
 [...document.querySelectorAll("nav")].filter(el=>!el.closest("header")).forEach((el,i)=>list.push({el,id:"menu-"+(i+1)}));
 [...document.querySelectorAll("footer")].forEach((el,i)=>list.push({el,id:"footer-"+(i+1)}));
 return list;
}
function label(t){return clean(t.el.querySelector("h1,h2,h3,[aria-label]")?.textContent||t.el.getAttribute("aria-label")||t.el.id||t.id)||t.id}
function updateCount(){
 const el=document.getElementById("section-review-count");if(!el)return;
 const all=read(),r=all[page]||{removed:[],notes:{}};
 const removed=(r.removed||[]).length;
 const notes=Object.keys(r.notes||{}).length;
 el.textContent=" "+removed+" حذف · "+notes+" یادداشت";
}
function apply(){
 targets=getTargets();const rec=data[page]||(data[page]={removed:[],notes:{}});
 targets.forEach(t=>{
  t.el.classList.toggle("section-review-hidden",(rec.removed||[]).includes(t.id));
  t.el.classList.add("section-review-target");
  let controls=t.el.querySelector(":scope > .section-review-controls");
  if(!controls){
   controls=document.createElement("div");controls.className="section-review-controls";
   controls.innerHTML='<span class="section-review-label"></span><button type="button" class="section-review-delete" aria-label="حذف موقت بخش">×</button><button type="button" class="section-review-note" aria-label="ثبت یادداشت">✎</button><div class="section-review-note-box" hidden><textarea rows="3" placeholder="اصلاح یا نکته این بخش را بنویس..."></textarea><div><button type="button" class="section-review-note-save">ذخیره یادداشت</button><button type="button" class="section-review-note-cancel">بستن</button></div></div>';
   t.el.appendChild(controls);
  }
  const labelText=label(t),tag=controls.querySelector(".section-review-label");
  tag.textContent=t.id+" · "+labelText;
  const del=controls.querySelector(".section-review-delete"),note=controls.querySelector(".section-review-note"),box=controls.querySelector(".section-review-note-box"),ta=box.querySelector("textarea");
  del.title="علامت‌گذاری برای حذف دائمی: "+labelText;
  del.onclick=e=>{e.preventDefault();e.stopPropagation();const d=read();d[page]=d[page]||{removed:[],notes:{}};d[page].removed=[...new Set([...(d[page].removed||[]),t.id])];d[page].updatedAt=new Date().toISOString();write(d);data=d;t.el.classList.add("section-review-hidden");updateCount()};
  ta.value=rec.notes?.[t.id]||"";
  note.onclick=e=>{e.preventDefault();e.stopPropagation();box.hidden=!box.hidden;if(!box.hidden)ta.focus()};
  box.querySelector(".section-review-note-save").onclick=()=>{const d=read();d[page]=d[page]||{removed:[],notes:{}};d[page].notes=d[page].notes||{};if(ta.value.trim())d[page].notes[t.id]=ta.value.trim();else delete d[page].notes[t.id];d[page].updatedAt=new Date().toISOString();write(d);data=d;box.hidden=true;note.classList.toggle("has-note",!!ta.value.trim());updateCount()};
  box.querySelector(".section-review-note-cancel").onclick=()=>{ta.value=read()[page]?.notes?.[t.id]||"";box.hidden=true};
  note.classList.toggle("has-note",!!ta.value.trim());
 });
 updateCount();
}
function normalizedKey(key){return decodeURIComponent(String(key).split("/").filter(Boolean).pop()?.split(String.fromCharCode(92)).pop()||key)}
// Saved folder handle
const HANDLE_DB="section-review-handles",HANDLE_STORE="directories",HANDLE_KEY="theme-folder";
function openHandleDB(){return new Promise((resolve,reject)=>{const req=indexedDB.open(HANDLE_DB,1);req.onupgradeneeded=()=>{if(!req.result.objectStoreNames.contains(HANDLE_STORE))req.result.createObjectStore(HANDLE_STORE)};req.onsuccess=()=>resolve(req.result);req.onerror=()=>reject(req.error)})}
async function getSavedDirectory(){const db=await openHandleDB();return new Promise((resolve,reject)=>{const tx=db.transaction(HANDLE_STORE,"readonly"),req=tx.objectStore(HANDLE_STORE).get(HANDLE_KEY);req.onsuccess=()=>{db.close();resolve(req.result||null)};req.onerror=()=>{db.close();reject(req.error)}})}
async function saveDirectoryHandle(handle){const db=await openHandleDB();return new Promise((resolve,reject)=>{const tx=db.transaction(HANDLE_STORE,"readwrite");tx.objectStore(HANDLE_STORE).put(handle,HANDLE_KEY);tx.oncomplete=()=>{db.close();resolve()};tx.onerror=()=>{db.close();reject(tx.error)}})}
async function clearSavedDirectory(){const db=await openHandleDB();return new Promise((resolve,reject)=>{const tx=db.transaction(HANDLE_STORE,"readwrite");tx.objectStore(HANDLE_STORE).delete(HANDLE_KEY);tx.oncomplete=()=>{db.close();resolve()};tx.onerror=()=>{db.close();reject(tx.error)}})}
async function report(){
 const all=read(),currentPageData=all[page]?{[page]:all[page]}:{},payloadBase={project:"Website section review",updatedAt:new Date().toISOString(),pages:{}};
 const normalizePage=key=>normalizedKey(key);
 const replacePageRecord=(disk,local,appliedPages={})=>{
  // Preserve other pages; replace the active page snapshot.
  const pages={};
  Object.entries(disk||{}).forEach(([k,v])=>{pages[normalizePage(k)]=v});
  const current=local?.[page];
  if(current){
   pages[page]={removed:[...new Set(current.removed||[])],notes:{...(current.notes||{})},updatedAt:current.updatedAt||new Date().toISOString()};
   delete appliedPages[page];
  }
  return {pages,appliedPages};
 };
 try{
  let dir=null;
  if(typeof window.showDirectoryPicker==="function"){
   // Reuse the saved folder; request one when needed.
   try{dir=await getSavedDirectory()}catch(e){dir=null}
   if(dir){
    let permission=await dir.queryPermission({mode:"readwrite"});
    if(permission!=="granted")permission=await dir.requestPermission({mode:"readwrite"});
    if(permission!=="granted"){dir=null;try{await clearSavedDirectory()}catch(e){}}
   }
   if(!dir){
    dir=await window.showDirectoryPicker({id:"section-review-folder",mode:"readwrite"});
    if(await dir.requestPermission({mode:"readwrite"})!=="granted"){alert("اجازه نوشتن در پوشه داده نشد؛ گزارش ذخیره نشد.");return}
    try{await saveDirectoryHandle(dir)}catch(e){/* Optional handle save */}
   }
   const file=await dir.getFileHandle("DEMO-REVIEW-REPORT.json",{create:true});
   let diskPages={},appliedPages={};
   const existing=await file.getFile();
   if(existing.size){
    let old;
    try{old=JSON.parse(await existing.text())}catch(parseError){throw new Error("فایل گزارش قبلی JSON معتبر نیست؛ برای جلوگیری از پاک‌شدن اطلاعات، چیزی روی آن نوشته نشد. ابتدا فایل را بررسی کن.")};
    if(old.pages!==undefined&&(typeof old.pages!=="object"||old.pages===null||Array.isArray(old.pages)))throw new Error("ساختار بخش pages در گزارش قبلی معتبر نیست؛ فایل دست‌نخورده باقی ماند.");
    diskPages=old.pages||{};
    if(old.appliedPages!==undefined&&(typeof old.appliedPages!=="object"||old.appliedPages===null||Array.isArray(old.appliedPages)))throw new Error("ساختار appliedPages در گزارش قبلی معتبر نیست؛ فایل دست‌نخورده باقی ماند.");
    appliedPages=old.appliedPages||{};
   }
   const merged=replacePageRecord(diskPages,currentPageData,{...appliedPages});
   payloadBase.pages=merged.pages;payloadBase.appliedPages=merged.appliedPages;
   const serialized=JSON.stringify(payloadBase,null,2);
   const writable=await file.createWritable();await writable.write(serialized);await writable.close();
   // Verify saved report
   const verify=JSON.parse(await(await file.getFile()).text());
   if(!verify.pages||JSON.stringify(verify.pages)!==JSON.stringify(payloadBase.pages)||JSON.stringify(verify.appliedPages||{})!==JSON.stringify(payloadBase.appliedPages||{}))throw new Error("بررسی فایل ذخیره‌شده ناموفق بود؛ لطفاً فایل را بازبینی کن.");
   data=read();
   const b=document.getElementById("section-review-save");b.textContent="ذخیره و بررسی شد ✓";setTimeout(()=>b.textContent="ذخیره گزارش",3000);
  }else{
   payloadBase.pages=Object.fromEntries(Object.entries(all).map(([k,v])=>[normalizePage(k),{removed:[...new Set(v?.removed||[])],notes:{...(v?.notes||{})},updatedAt:v?.updatedAt||new Date().toISOString()}]));
   const blob=new Blob([JSON.stringify(payloadBase,null,2)],{type:"application/json"});
   const url=URL.createObjectURL(blob),a=document.createElement("a");a.href=url;a.download="DEMO-REVIEW-REPORT.json";document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);
   const b=document.getElementById("section-review-save");b.textContent="گزارش دانلود شد ✓";setTimeout(()=>b.textContent="ذخیره گزارش",3000);
  }
 }catch(err){if(err?.name==="AbortError")return;alert("ذخیره گزارش انجام نشد. "+(err?.message||""))}
}
const APPLIED_SYNC_KEY="section-review-data-applied-v1";
const LEGACY_APPLIED_SYNC_KEY=[97,107,97,109,45,100,101,109,111,45,115,101,99,116,105,111,110,45,114,101,118,105,101,119,45,97,112,112,108,105,101,100,45,118,49].map(String.fromCharCode).join("");
function readAppliedSync(){try{const current=localStorage.getItem(APPLIED_SYNC_KEY);const legacy=localStorage.getItem(LEGACY_APPLIED_SYNC_KEY);if(current)return JSON.parse(current);if(legacy){localStorage.setItem(APPLIED_SYNC_KEY,legacy);return JSON.parse(legacy)}return {}}catch(e){return {}}}
function writeAppliedSync(value){localStorage.setItem(APPLIED_SYNC_KEY,JSON.stringify(value))}
async function syncAppliedPage(){
 try{
  // Prefer the local page marker
  let appliedAt=document.documentElement.getAttribute("data-section-review-applied");
  if(!appliedAt){
   const response=await fetch(new URL("DEMO-REVIEW-REPORT.json",scriptBase),{cache:"no-store"});
   if(!response.ok)return;
   const remote=await response.json();
   appliedAt=remote.appliedPages?.[page];
  }
  if(!appliedAt)return;
  const synced=readAppliedSync(),previousSync=synced[page];
  // Clear stale marks once per page
  if(previousSync!==appliedAt){
   const local=read();
   delete local[page];
   write(local);
   synced[page]=appliedAt;
   writeAppliedSync(synced);
  }
  data=read();
 }catch(e){/* Preserve local review data */}
}
function restore(){const d=read();delete d[page];write(d);data=d;targets.forEach(t=>t.el.classList.remove("section-review-hidden"));apply()}
async function init(){
 const launch=document.createElement("button");launch.id="section-review-launch";launch.type="button";launch.textContent="بازبینی و حذف سکشن‌ها";launch.setAttribute("aria-expanded","false");
 const panel=document.createElement("div");panel.id="section-review-panel";panel.setAttribute("role","toolbar");panel.setAttribute("aria-label","ابزار بازبینی سکشن‌ها");
 panel.innerHTML='<span id="section-review-count"></span><button type="button" id="section-review-save" class="primary">ذخیره گزارش</button><button type="button" id="section-review-rules">..</button><button type="button" id="section-review-restore">بازگردانی‌</button><button type="button" id="section-review-close">بستن</button><pre id="section-review-rules-content" hidden></pre>';
 document.body.append(launch,panel);
 launch.onclick=()=>{const open=!panel.classList.contains("is-open");panel.classList.toggle("is-open",open);document.documentElement.classList.toggle("section-review-mode",open);launch.setAttribute("aria-expanded",String(open));launch.textContent=open?"پایان بازبینی":"بازبینی و حذف سکشن‌ها";updateCount()};
 document.getElementById("section-review-close").onclick=()=>launch.click();
 const save=document.getElementById("section-review-save");save.onclick=report;
 document.getElementById("section-review-restore").onclick=restore;
 const rb=document.getElementById("section-review-rules"),rules=document.getElementById("section-review-rules-content");
 rb.onclick=async()=>{if(!rules.hidden){rules.hidden=true;return}rules.hidden=false;rules.textContent="در حال خواندن دستورها...";try{const response=await fetch(new URL("DEMO-REVIEW-RULES.md",document.currentScript?.src||location.href),{cache:"no-store"});if(!response.ok)throw new Error("HTTP "+response.status);rules.textContent=await response.text()}catch(e){rules.textContent="فایل دستورها: theme/DEMO-REVIEW-RULES.md"}};
 await syncAppliedPage();
 apply();
}
if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",init,{once:true});else init();
})();