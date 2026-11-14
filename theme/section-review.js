(()=>{"use strict";
const KEY="akam-demo-section-review-v1";
const page=location.pathname.replace(/\\/g,"/");
const read=()=>{try{return JSON.parse(localStorage.getItem(KEY)||"{}")}catch(e){return {}}};
const write=data=>localStorage.setItem(KEY,JSON.stringify(data));
let data=read(),sections=[];
const esc=s=>String(s).replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));
function label(s,i){const h=s.querySelector("h1,h2,h3,h4");return h?(h.textContent||"").replace(/\\s+/g," ").trim().slice(0,100):"بخش "+(i+1)}
function apply(){
 sections=[...document.querySelectorAll("section")];
 const removed=new Set((data[page]&&data[page].removed)||[]);
 sections.forEach((s,i)=>{
  s.dataset.akamSectionIndex=String(i+1);
  s.classList.toggle("akam-review-hidden",removed.has(i+1));
  let b=s.querySelector(":scope > .akam-section-delete");
  if(!b){b=document.createElement("button");b.type="button";b.className="akam-section-delete";b.textContent="حذف این بخش";b.setAttribute("aria-label","حذف موقت این بخش");s.appendChild(b)}
  b.onclick=e=>{e.preventDefault();e.stopPropagation();const d=read();d[page]=d[page]||{removed:[]};d[page].removed=[...new Set([...(d[page].removed||[]),i+1])].sort((a,b)=>a-b);write(d);data=d;s.classList.add("akam-review-hidden");updateCount()};
 });
 updateCount();
}
function updateCount(){const el=document.getElementById("akam-review-count");if(el){const n=(data[page]?.removed||[]).length;el.textContent="حذف‌شده در این دمو: "+n}}
function report(){
 const d=read(),paths=Object.keys(d).sort((a,b)=>a.localeCompare(b,undefined,{numeric:true}));
 const lines=["گزارش بررسی دموهای آکام‌پک","تاریخ: "+new Date().toLocaleString("fa-IR"),""];
 paths.forEach(p=>{const ids=(d[p].removed||[]);lines.push(p,ids.length?"بخش‌های حذف‌شده: "+ids.join("، "):"بخشی حذف نشده است","")});
 lines.push("صفحات بررسی‌شده: "+paths.length);
 const blob=new Blob(["\\uFEFF"+lines.join("\\n")],{type:"text/plain;charset=utf-8"}),url=URL.createObjectURL(blob),a=document.createElement("a");
 a.href=url;a.download="AkamPack-Demo-Review.txt";document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),1500);
}
function restore(){const d=read();delete d[page];write(d);data=d;sections.forEach(s=>s.classList.remove("akam-review-hidden"));updateCount()}
function init(){
 const launch=document.createElement("button");launch.id="akam-review-launch";launch.type="button";launch.textContent="بررسی بخش‌های دمو";launch.setAttribute("aria-expanded","false");
 const panel=document.createElement("div");panel.id="akam-review-panel";panel.setAttribute("role","toolbar");panel.setAttribute("aria-label","ابزار بررسی دمو");
 panel.innerHTML='<strong>حالت بررسی</strong><span id="akam-review-count"></span><button type="button" id="akam-review-save" class="primary">ذخیره گزارش</button><button type="button" id="akam-review-restore">بازگردانی حذف‌ها در این دمو</button><button type="button" id="akam-review-close">بستن</button>';
 document.body.append(launch,panel);
 launch.onclick=()=>{const open=!panel.classList.contains("is-open");if(open&&!data[page]){data[page]={removed:[]};write(data)}panel.classList.toggle("is-open",open);document.documentElement.classList.toggle("akam-review-mode",open);launch.setAttribute("aria-expanded",String(open));launch.textContent=open?"پایان بررسی":"بررسی بخش‌های دمو";updateCount()};
 document.getElementById("akam-review-close").onclick=()=>launch.click();
 document.getElementById("akam-review-save").onclick=report;
 document.getElementById("akam-review-restore").onclick=restore;
 apply();
}
if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",init,{once:true});else init();
})();