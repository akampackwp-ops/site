(()=>{"use strict";
const KEY="akam-demo-section-review-v3";
const page=decodeURIComponent(location.pathname.split("/").filter(Boolean).pop()||"index.html");
const read=()=>{try{return JSON.parse(localStorage.getItem(KEY)||"{}")}catch(e){return {}}};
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
 const el=document.getElementById("akam-review-count");if(!el)return;
 const all=read(),r=all[page]||{removed:[],notes:{}};
 const removed=Object.values(all).reduce((n,v)=>n+(v.removed||[]).length,0);
 const notes=Object.values(all).reduce((n,v)=>n+Object.keys(v.notes||{}).length,0);
 el.textContent="این صفحه: "+(r.removed||[]).length+" حذف موقت · کل: "+removed+" حذف · "+notes+" یادداشت";
}
function apply(){
 targets=getTargets();const rec=data[page]||(data[page]={removed:[],notes:{}});
 targets.forEach(t=>{
  t.el.classList.toggle("akam-review-hidden",(rec.removed||[]).includes(t.id));
  t.el.classList.add("akam-review-target");
  let controls=t.el.querySelector(":scope > .akam-review-controls");
  if(!controls){
   controls=document.createElement("div");controls.className="akam-review-controls";
   controls.innerHTML='<span class="akam-review-label"></span><button type="button" class="akam-review-delete" aria-label="حذف موقت بخش">×</button><button type="button" class="akam-review-note" aria-label="ثبت یادداشت">✎</button><div class="akam-review-note-box" hidden><textarea rows="3" placeholder="اصلاح یا نکته این بخش را بنویس..."></textarea><div><button type="button" class="akam-review-note-save">ذخیره یادداشت</button><button type="button" class="akam-review-note-cancel">بستن</button></div></div>';
   t.el.appendChild(controls);
  }
  const labelText=label(t),tag=controls.querySelector(".akam-review-label");
  tag.textContent=t.id+" · "+labelText;
  const del=controls.querySelector(".akam-review-delete"),note=controls.querySelector(".akam-review-note"),box=controls.querySelector(".akam-review-note-box"),ta=box.querySelector("textarea");
  del.title="علامت‌گذاری برای حذف دائمی: "+labelText;
  del.onclick=e=>{e.preventDefault();e.stopPropagation();const d=read();d[page]=d[page]||{removed:[],notes:{}};d[page].removed=[...new Set([...(d[page].removed||[]),t.id])];write(d);data=d;t.el.classList.add("akam-review-hidden");updateCount()};
  ta.value=rec.notes?.[t.id]||"";
  note.onclick=e=>{e.preventDefault();e.stopPropagation();box.hidden=!box.hidden;if(!box.hidden)ta.focus()};
  box.querySelector(".akam-review-note-save").onclick=()=>{const d=read();d[page]=d[page]||{removed:[],notes:{}};d[page].notes=d[page].notes||{};if(ta.value.trim())d[page].notes[t.id]=ta.value.trim();else delete d[page].notes[t.id];write(d);data=d;box.hidden=true;note.classList.toggle("has-note",!!ta.value.trim());updateCount()};
  box.querySelector(".akam-review-note-cancel").onclick=()=>{ta.value=read()[page]?.notes?.[t.id]||"";box.hidden=true};
  note.classList.toggle("has-note",!!ta.value.trim());
 });
 updateCount();
}
const DB="akam-demo-review-folder-db",STORE="settings",FOLDER_KEY="theme-report-folder";
let rememberedDirectory=null,folderReady=false;
function openDB(){return new Promise((resolve,reject)=>{const req=indexedDB.open(DB,1);req.onupgradeneeded=()=>{if(!req.result.objectStoreNames.contains(STORE))req.result.createObjectStore(STORE)};req.onsuccess=()=>resolve(req.result);req.onerror=()=>reject(req.error)})}
async function loadDirectory(){try{const db=await openDB();rememberedDirectory=await new Promise((resolve,reject)=>{const req=db.transaction(STORE,"readonly").objectStore(STORE).get(FOLDER_KEY);req.onsuccess=()=>resolve(req.result||null);req.onerror=()=>reject(req.error)});db.close()}catch(e){rememberedDirectory=null}finally{folderReady=true;const b=document.getElementById("akam-review-save");if(b)b.disabled=false}}
async function rememberDirectory(dir){const db=await openDB();await new Promise((resolve,reject)=>{const tx=db.transaction(STORE,"readwrite");tx.objectStore(STORE).put(dir,FOLDER_KEY);tx.oncomplete=resolve;tx.onerror=()=>reject(tx.error)});db.close();rememberedDirectory=dir}
function normalizedKey(key){return decodeURIComponent(String(key).split("/").filter(Boolean).pop()?.split(String.fromCharCode(92)).pop()||key)}
async function report(){
 const all=read();let pages={};
 const payloadBase={project:"AkamPack demo review",updatedAt:new Date().toISOString(),pages};
 try{
  if("showDirectoryPicker" in window){
   if(!folderReady){alert("یک لحظه صبر کن و دوباره بزن.");return}
   let dir=rememberedDirectory;
   if(!dir){dir=await window.showDirectoryPicker({id:"akam-theme-review-folder",mode:"readwrite"});const permission=await dir.requestPermission({mode:"readwrite"});if(permission!=="granted"){alert("اجازه نوشتن در پوشه داده نشد.");return}await rememberDirectory(dir)}
   else if(await dir.requestPermission({mode:"readwrite"})!=="granted"){alert("اجازه نوشتن در پوشه داده نشد.");return}
   const file=await dir.getFileHandle("DEMO-REVIEW-REPORT.json",{create:true});
   try{const old=JSON.parse(await(await file.getFile()).text());pages=old.pages&&typeof old.pages==="object"?old.pages:{}}catch(e){}
   const merged={};Object.entries(pages).forEach(([k,v])=>merged[normalizedKey(k)]=v);
   Object.entries(all).forEach(([k,v])=>merged[normalizedKey(k)]=v);
   payloadBase.pages=merged;
   const writable=await file.createWritable();await writable.write(JSON.stringify(payloadBase,null,2));await writable.close();
   const b=document.getElementById("akam-review-save");b.textContent="گزارش همه صفحات ذخیره شد ✓";setTimeout(()=>b.textContent="ذخیره گزارش برای حذف دائمی",2600);
  }else{
   const merged={};Object.entries(all).forEach(([k,v])=>merged[normalizedKey(k)]=v);payloadBase.pages=merged;
   const blob=new Blob([JSON.stringify(payloadBase,null,2)],{type:"application/json"});
   const url=URL.createObjectURL(blob),a=document.createElement("a");a.href=url;a.download="DEMO-REVIEW-REPORT.json";a.click();URL.revokeObjectURL(url);
   const b=document.getElementById("akam-review-save");b.textContent="گزارش دانلود شد ✓";setTimeout(()=>b.textContent="ذخیره گزارش برای حذف دائمی",2600);
  }
 }catch(err){if(err?.name==="AbortError")return;alert("ذخیره گزارش انجام نشد. "+(err?.message||""))}
}
function restore(){const d=read();delete d[page];write(d);data=d;targets.forEach(t=>t.el.classList.remove("akam-review-hidden"));apply()}
function init(){
 const launch=document.createElement("button");launch.id="akam-review-launch";launch.type="button";launch.textContent="بازبینی و حذف سکشن‌ها";launch.setAttribute("aria-expanded","false");
 const panel=document.createElement("div");panel.id="akam-review-panel";panel.setAttribute("role","toolbar");panel.setAttribute("aria-label","ابزار بازبینی سکشن‌ها");
 panel.innerHTML='<strong>حالت بازبینی</strong><span id="akam-review-count"></span><p>× حذف موقت این بخش · ✎ ثبت توضیح اصلاح · حذف دائمی فقط پس از بررسی گزارش انجام می‌شود.</p><button type="button" id="akam-review-save" class="primary">ذخیره گزارش برای حذف دائمی</button><button type="button" id="akam-review-rules">دستورهای بررسی</button><button type="button" id="akam-review-restore">بازگردانی حذف‌های همین صفحه</button><button type="button" id="akam-review-close">بستن ابزار</button><pre id="akam-review-rules-content" hidden></pre>';
 document.body.append(launch,panel);
 launch.onclick=()=>{const open=!panel.classList.contains("is-open");panel.classList.toggle("is-open",open);document.documentElement.classList.toggle("akam-review-mode",open);launch.setAttribute("aria-expanded",String(open));launch.textContent=open?"پایان بازبینی":"بازبینی و حذف سکشن‌ها";updateCount()};
 document.getElementById("akam-review-close").onclick=()=>launch.click();
 const save=document.getElementById("akam-review-save");save.disabled=true;save.onclick=report;
 document.getElementById("akam-review-restore").onclick=restore;
 const rb=document.getElementById("akam-review-rules"),rules=document.getElementById("akam-review-rules-content");
 rb.onclick=async()=>{if(!rules.hidden){rules.hidden=true;return}rules.hidden=false;rules.textContent="در حال خواندن دستورها...";try{const response=await fetch(new URL("DEMO-REVIEW-RULES.md",document.currentScript?.src||location.href),{cache:"no-store"});if(!response.ok)throw new Error("HTTP "+response.status);rules.textContent=await response.text()}catch(e){rules.textContent="فایل دستورها: theme/DEMO-REVIEW-RULES.md"}};
 apply();loadDirectory();
}
if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",init,{once:true});else init();
})();