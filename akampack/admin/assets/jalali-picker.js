(() => {
'use strict';
const root=document.querySelector('[data-jalali-picker]');
if(!root)return;
const hidden=root.closest('form')?.querySelector('[name="published_at"]');
const popup=root.querySelector('[data-calendar]');
const trigger=root.querySelector('[data-calendar-open]');
const days=root.querySelector('[data-calendar-days]');
const monthLabel=root.querySelector('[data-month-label]');
const timeInput=root.querySelector('[data-calendar-time]');
const currentLabel=root.querySelector('[data-calendar-current]');
const visibleDate=root.querySelector('[data-current-date]');
const datePart=root.querySelector('[data-date-part]');
const timePart=root.querySelector('[data-time-part]');
if(!hidden||!popup||!trigger||!days||!monthLabel||!timeInput)return;
const fa='۰۱۲۳۴۵۶۷۸۹';
const latin=s=>String(s).replace(/[۰-۹]/g,ch=>String(fa.indexOf(ch))).replace(/[٠-٩]/g,ch=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(ch)));
const persian=s=>String(s).replace(/[0-9]/g,ch=>fa[Number(ch)]);
function g2j(gy,gm,gd){
 const md=[0,31,59,90,120,151,181,212,243,273,304,334];let jy=gy>1600?979:0;gy-=gy>1600?1600:621;
 const gy2=gm>2?gy+1:gy;let d=365*gy+Math.floor((gy2+3)/4)-Math.floor((gy2+99)/100)+Math.floor((gy2+399)/400)-80+gd+md[gm-1];
 jy+=33*Math.floor(d/12053);d%=12053;jy+=4*Math.floor(d/1461);d%=1461;
 if(d>365){jy+=Math.floor((d-1)/365);d=(d-1)%365;}
 const jm=d<186?1+Math.floor(d/31):7+Math.floor((d-186)/30);
 const jd=d<186?1+d%31:1+(d-186)%30;return [jy,jm,jd];
}
function j2g(jy,jm,jd){
 const y=jy+1595;let d=-355668+365*y+Math.floor(y/33)*8+Math.floor((y%33+3)/4)+jd;
 d+=jm<7?(jm-1)*31:(jm-7)*30+186;
 let gy=400*Math.floor(d/146097);d%=146097;
 if(d>36524){gy+=100*Math.floor(--d/36524);d%=36524;if(d>=365)d++;}
 gy+=4*Math.floor(d/1461);d%=1461;if(d>365){gy+=Math.floor((d-1)/365);d=(d-1)%365;}
 let gd=d+1;const ml=[31,((gy%4===0&&gy%100!==0)||gy%400===0)?29:28,31,30,31,30,31,31,30,31,30,31];let gm=1;
 for(const n of ml){if(gd<=n)break;gd-=n;gm++;}
 const back=g2j(gy,gm,gd);if(back[0]!==jy||back[1]!==jm||back[2]!==jd)throw new Error('invalid date');
 return [gy,gm,gd];
}
function parse(value){
 const m=latin(value).trim().match(/^(\d{4})\/(\d{2})\/(\d{2})\s+(\d{2}):(\d{2})$/);
 if(!m)throw new Error('invalid');const a=m.slice(1).map(Number);j2g(a[0],a[1],a[2]);return a;
}
let selected,viewYear,viewMonth;
try{selected=parse(hidden.value);}catch{const now=new Date();const j=g2j(now.getFullYear(),now.getMonth()+1,now.getDate());selected=[...j,now.getHours(),now.getMinutes()];}
viewYear=selected[0];viewMonth=selected[1];
const monthLength=(y,m)=>m<=6?31:m<=11?30:(()=>{try{j2g(y+1,1,1);const a=j2g(y,m,1),b=j2g(y+1,1,1);return Math.round((Date.UTC(...[b[0],b[1]-1,b[2]])-Date.UTC(a[0],a[1]-1,a[2]))/86400000);}catch{return 29;}})();
const format=a=>persian(String(a[0]).padStart(4,'0')+'/'+String(a[1]).padStart(2,'0')+'/'+String(a[2]).padStart(2,'0')+' '+String(a[3]).padStart(2,'0')+':'+String(a[4]).padStart(2,'0'));
const formatTrigger=a=>persian(String(a[0]).padStart(4,'0')+'/'+String(a[1]).padStart(2,'0')+'/'+String(a[2]).padStart(2,'0'))+'   |   '+persian(String(a[3]).padStart(2,'0')+':'+String(a[4]).padStart(2,'0'));
function render(){
 monthLabel.textContent=persian(viewYear+'/'+String(viewMonth).padStart(2,'0'));
 const [gy,gm,gd]=j2g(viewYear,viewMonth,1);const weekday=(new Date(Date.UTC(gy,gm-1,gd)).getUTCDay()+1)%7;
 days.replaceChildren();
 for(let i=0;i<weekday;i++){const blank=document.createElement('span');blank.className='calendar-empty';days.append(blank);}
 for(let day=1;day<=monthLength(viewYear,viewMonth);day++){
  const b=document.createElement('button');b.type='button';b.textContent=persian(day);b.dataset.day=String(day);
  if(selected[0]===viewYear&&selected[1]===viewMonth&&selected[2]===day)b.classList.add('is-selected');
  b.addEventListener('click',()=>{selected[0]=viewYear;selected[1]=viewMonth;selected[2]=day;render();});days.append(b);
 }
}
function open(){popup.hidden=false;trigger.setAttribute('aria-expanded','true');render();timeInput.value=String(selected[3]).padStart(2,'0')+':'+String(selected[4]).padStart(2,'0');currentLabel.textContent=format(selected);root.classList.add('is-open');}
function close(){popup.hidden=true;trigger.setAttribute('aria-expanded','false');root.classList.remove('is-open');}
trigger.addEventListener('click',()=>popup.hidden?open():close());
root.querySelector('[data-month-prev]')?.addEventListener('click',()=>{viewMonth--;if(viewMonth<1){viewMonth=12;viewYear--;}render();});
root.querySelector('[data-month-next]')?.addEventListener('click',()=>{viewMonth++;if(viewMonth>12){viewMonth=1;viewYear++;}render();});
root.querySelector('[data-calendar-cancel]')?.addEventListener('click',close);
root.querySelector('[data-calendar-apply]')?.addEventListener('click',()=>{
 const t=timeInput.value.match(/^(\d{2}):(\d{2})$/);if(!t)return;
 selected[3]=Number(t[1]);selected[4]=Number(t[2]);
 hidden.value=format(selected);
 if(datePart)datePart.textContent=persian(String(selected[0]).padStart(4,'0')+'/'+String(selected[1]).padStart(2,'0')+'/'+String(selected[2]).padStart(2,'0'));
 if(timePart)timePart.textContent=persian(String(selected[3]).padStart(2,'0')+':'+String(selected[4]).padStart(2,'0'));
 if(!datePart||!timePart)visibleDate.textContent=formatTrigger(selected);
 currentLabel.textContent=hidden.value;close();
});
document.addEventListener('pointerdown',event=>{if(!root.contains(event.target)&&!popup.hidden)close();});
})();
