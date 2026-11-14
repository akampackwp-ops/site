(()=>{"use strict";
const KEY="akam-demo-section-review-v2";
const page=location.pathname.replace(/\\/g,"/");
const read=()=>{try{return JSON.parse(localStorage.getItem(KEY)||"{}")}catch(e){return {}}};
const write=d=>localStorage.setItem(KEY,JSON.stringify(d));
let data=read(),targets=[];
function getTargets(){
 const list=[...document.querySelectorAll("section")].map((el,i)=>({el,id:"section-"+(i+1)}));
 [...document.querySelectorAll("header")].forEach((el,i)=>list.push({el,id:"header-"+(i+1)}));
 [...document.querySelectorAll("nav")].filter(el=>!el.closest("header")).forEach((el,i)=>list.push({el,id:"menu-"+(i+1)}));
 [...document.querySelectorAll("footer")].forEach((el,i)=>list.push({el,id:"footer-"+(i+1)}));
 return list;
}
function apply(){
 targets=getTargets();
 const rec=data[page]||(data[page]={removed:[],notes:{}});
 targets.forEach(t=>{
  t.el.classList.toggle("akam-review-hidden",(rec.removed||[]).includes(t.id));
  t.el.classList.add("akam-review-target");
  let controls=t.el.querySelector(":scope > .akam-review-controls");
  if(!controls){controls=document.createElement("div");controls.className="akam-review-controls";controls.innerHTML='<button type="button" class="akam-review-delete" title="حذف موقت" aria-label="حذف موقت">×</button><button type="button" class="akam-review-note" title="یادداشت" aria-label="یادداشت">✎</button><div class="akam-review-note-box" hidden><textarea rows="3" placeholder="نکته یا اصلاح موردنظر را بنویسید..."></textarea><div><button type="button" class="akam-review-note-save">ذخیره یادداشت</button><button type="button" class="akam-review-note-cancel">بستن</button></div></div>';t.el.appendChild(controls)}
  const del=controls.querySelector(".akam-review-delete"),note=controls.querySelector(".akam-review-note"),box=controls.querySelector(".akam-review-note-box"),ta=box.querySelector("textarea");
  del.onclick=e=>{e.preventDefault();e.stopPropagation();const d=read();d[page]=d[page]||{removed:[],notes:{}};d[page].removed=[...new Set([...(d[page].removed||[]),t.id])];write(d);data=d;t.el.classList.add("akam-review-hidden");updateCount()};
  ta.value=rec.notes?.[t.id]||"";
  note.onclick=e=>{e.preventDefault();e.stopPropagation();box.hidden=!box.hidden;if(!box.hidden)ta.focus()};
  box.querySelector(".akam-review-note-save").onclick=()=>{const d=read();d[page]=d[page]||{removed:[],notes:{}};d[page].notes=d[page].notes||{};if(ta.value.trim())d[page].notes[t.id]=ta.value.trim();else delete d[page].notes[t.id];write(d);data=d;box.hidden=true;note.classList.toggle("has-note",!!ta.value.trim());updateCount()};
  box.querySelector(".akam-review-note-cancel").onclick=()=>{ta.value=read()[page]?.notes?.[t.id]||"";box.hidden=true};
  note.classList.toggle("has-note",!!ta.value.trim());
 });
 updateCount();
}
function updateCount(){const el=document.getElementById("akam-review-count");if(!el)return;const r=read()[page]||{};el.textContent="حذف: "+(r.removed||[]).length+" · یادداشت: "+Object.keys(r.notes||{}).length}
async function report(){
 const d=read(),current=d[page]||{removed:[],notes:{}};
 if(!("showDirectoryPicker" in window)){alert("مرورگر شما امکان ذخیره مستقیم در پوشه را ندارد. لطفاً از Chrome یا Edge استفاده کنید.");return}
 try{
  const dir=await window.showDirectoryPicker({id:"akam-theme-report-v2",mode:"readwrite"});
  const file=await dir.getFileHandle("DEMO-REVIEW-REPORT.json",{create:true});
  let pages={};
  try{const old=JSON.parse(await (await file.getFile()).text());pages=old.pages&&typeof old.pages==="object"?old.pages:{}}catch(e){}
  pages[page]=current;
  const payload={project:"AkamPack demo review",updatedAt:new Date().toISOString(),pages};
  const writable=await file.createWritable();
  await writable.write(JSON.stringify(payload,null,2));
  await writable.close();
  const status=document.getElementById("akam-review-save");
  if(status){status.textContent="گزارش همین دمو ذخیره شد ✓";setTimeout(()=>status.textContent="ذخیره گزارش همین دمو",2500)}
 }catch(err){if(err&&err.name==="AbortError")return;alert("ذخیره انجام نشد. پوشه theme را انتخاب کن و اجازه دسترسی بده.\n"+(err?.message||""))}
}
function restore(){const d=read();delete d[page];write(d);data=d;targets.forEach(t=>t.el.classList.remove("akam-review-hidden"));apply()}
function init(){
 const launch=document.createElement("button");launch.id="akam-review-launch";launch.type="button";launch.textContent="بررسی دمو";launch.setAttribute("aria-expanded","false");
 const panel=document.createElement("div");panel.id="akam-review-panel";panel.setAttribute("role","toolbar");panel.setAttribute("aria-label","ابزار بررسی دمو");
 panel.innerHTML='<strong>حالت بررسی</strong><span id="akam-review-count"></span><button type="button" id="akam-review-save" class="primary">ذخیره گزارش همین دمو</button><button type="button" id="akam-review-restore">بازگردانی حذف‌ها و یادداشت‌ها در این دمو</button><button type="button" id="akam-review-close">بستن</button>';
 document.body.append(launch,panel);
 launch.onclick=()=>{const open=!panel.classList.contains("is-open");if(open&&!data[page]){data[page]={removed:[],notes:{}};write(data)}panel.classList.toggle("is-open",open);document.documentElement.classList.toggle("akam-review-mode",open);launch.setAttribute("aria-expanded",String(open));launch.textContent=open?"پایان بررسی":"بررسی دمو";updateCount()};
 document.getElementById("akam-review-close").onclick=()=>launch.click();
 document.getElementById("akam-review-save").onclick=()=>report();
 document.getElementById("akam-review-restore").onclick=restore;
 apply();
}
if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",init,{once:true});else init();
})();