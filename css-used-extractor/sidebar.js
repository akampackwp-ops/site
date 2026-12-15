const $=id=>document.getElementById(id);
const analyzeButton=$("analyze"),copyButton=$("copy"),downloadButton=$("download"),reportButton=$("exportReport"),output=$("output"),status=$("status");
let lastResult=null;
document.querySelectorAll("[data-tab]").forEach(button=>button.addEventListener("click",()=>{
 document.querySelectorAll("[data-tab]").forEach(x=>x.classList.toggle("active",x===button));
 document.querySelectorAll(".panel").forEach(x=>x.classList.toggle("active",x.id==="panel-"+button.dataset.tab));
}));
function esc(value){return String(value).replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));}
function pageAnalyzer(extraSheets){
 const root=$0;
 if(!root||root.nodeType!==1)return{error:"ابتدا یک عنصر را در پنل Elements انتخاب کنید."};
 const inScope=node=>node===root||root.contains(node);
 const ancestor=node=>node!==root&&node.contains(root);
 const inaccessible=[],warnings=[],sources=new Set(),matched=new Set(),rulesOut=[],seenRules=new Set(),simplifications=[],declarations=[];
 let ruleCount=0;
 const splitSelectors=text=>{const out=[];let start=0,depth=0,quote="";for(let i=0;i<text.length;i++){const c=text[i];if(quote){if(c===quote&&text[i-1]!=="\\")quote="";}else if(c==='"'||c==="'")quote=c;else if(c==="("||c==="[")depth++;else if(c===")"||c==="]")depth--;else if(c===","&&depth===0){out.push(text.slice(start,i).trim());start=i+1;}}out.push(text.slice(start).trim());return out.filter(Boolean);};
 const relax=selector=>selector.replace(/::[\w-]+(?:\([^)]*\))?/g,"").replace(/:(hover|focus|focus-visible|focus-within|active|visited|link|target|checked|disabled|enabled|required|optional|valid|invalid|read-only|read-write)\b/g,"");
 const query=selector=>{try{return [...document.querySelectorAll(selector||"*")];}catch(_){return null;}};
 const touches=selector=>{const nodes=query(relax(selector));return !!nodes&&nodes.some(n=>inScope(n)||ancestor(n));};
 const addRule=(css,source)=>{const key=css.trim();if(!key||seenRules.has(key))return;seenRules.add(key);rulesOut.push(key);if(source)sources.add(source);};
 const specificity=selector=>{const s=selector.replace(/:where\([^)]*\)/g,"");const ids=(s.match(/#[\w-]+/g)||[]).length;const classes=(s.match(/\.[\w-]+|\[[^\]]+\]|:(?!:)[\w-]+(?:\([^)]*\))?/g)||[]).length;const stripped=s.replace(/#[\w-]+|\.[\w-]+|\[[^\]]+\]|::?[\w-]+(?:\([^)]*\))?/g," ");const tags=(stripped.match(/(^|[\s>+~])(?:[a-zA-Z][\w-]*|\*)/g)||[]).filter(x=>x.trim()!=="*").length;return [ids,classes,tags];};
 const sameSpec=(a,b)=>specificity(a).join(",")===specificity(b).join(",");
 const sameSet=(a,b)=>{const x=query(a),y=query(b);if(!x||!y||x.length!==y.length)return false;const set=new Set(x);return y.every(n=>set.has(n));};
 const simplify=selector=>{
  if(/[,:\[\]>+~]/.test(selector)||selector.includes("("))return;
  const tokens=selector.trim().split(/\s+/);if(tokens.length<3||tokens.some(t=>!t))return;
  let current=tokens.slice(),changed=true;
  while(changed&&current.length>2){changed=false;for(let i=1;i<current.length-1;i++){const candidate=current.filter((_,j)=>j!==i).join(" ");if(sameSet(selector,candidate)){current=current.filter((_,j)=>j!==i);changed=true;break;}}}
  const candidate=current.join(" ");if(candidate!==selector&&sameSet(selector,candidate)){
   const equal=sameSpec(selector,candidate);
   simplifications.push({from:selector,to:candidate,safe:equal,reason:equal?"همان عناصر و همان Specificity":"همان عناصر، اما Specificity تغییر می‌کند"});
  }
 };
 const collect=(rules,source)=>{
  const chunks=[];
  for(const rule of Array.from(rules||[])){
   if(rule.type===CSSRule.STYLE_RULE){
    const selectors=splitSelectors(rule.selectorText),relevant=selectors.filter(touches);
    if(relevant.length){
     chunks.push(rule.cssText);ruleCount++;
     const ruleElements=new Set();
     for(const selector of relevant){
      const nodes=query(relax(selector));if(nodes)nodes.filter(inScope).forEach(n=>{matched.add(n);ruleElements.add(n);});
      simplify(selector);
     }
     for(const declaration of Array.from(rule.style||[])){
      const value=rule.style.getPropertyValue(declaration).trim(),important=rule.style.getPropertyPriority(declaration)==="important";
      declarations.push({property:declaration,value,important,selector:rule.selectorText,source,elements:[...ruleElements]});
     }
    }
   }else if(rule.type===CSSRule.IMPORT_RULE){try{if(rule.styleSheet)chunks.push(...collect(rule.styleSheet.cssRules,rule.href||source));}catch(_){if(rule.href)inaccessible.push(rule.href);}}
   else if(rule.cssRules){const nested=collect(rule.cssRules,source);if(nested.length){const open=rule.cssText.indexOf("{"),header=open>=0?rule.cssText.slice(0,open).trim():"@media all";chunks.push(header+" {\n"+nested.join("\n")+"\n}");}}
  }
  if(chunks.length&&source)sources.add(source);return chunks;
 };
 for(const sheet of Array.from(document.styleSheets)){const source=sheet.href||"inline <style>";try{const chunks=collect(sheet.cssRules,source);if(chunks.length)addRule(chunks.join("\n"),source);}catch(_){if(sheet.href)inaccessible.push(sheet.href);}}
 const inlineNodes=new Set();for(let n=root;n&&n.nodeType===1;n=n.parentElement)if(n.hasAttribute("style"))inlineNodes.add(n);root.querySelectorAll("[style]").forEach(n=>inlineNodes.add(n));
 for(const n of inlineNodes)addRule("/* inline style attribute: "+n.tagName.toLowerCase()+" */\n"+n.tagName.toLowerCase()+" { "+n.getAttribute("style")+" }","inline style attribute");
 for(const item of(Array.isArray(extraSheets)?extraSheets:[])){if(!item.text){warnings.push("خواندن نشد: "+item.url);continue;}try{const parsed=new CSSStyleSheet();parsed.replaceSync(item.text);const chunks=collect(parsed.cssRules,item.url);if(chunks.length)addRule(chunks.join("\n"),item.url);}catch(error){warnings.push("خطا در CSS خارجی "+item.url+": "+String(error));}}
 const fetchedUrls=new Set((Array.isArray(extraSheets)?extraSheets:[]).filter(item=>item&&item.text).map(item=>item.url));
 for(let i=inaccessible.length-1;i>=0;i--)if(fetchedUrls.has(inaccessible[i]))inaccessible.splice(i,1);
 const css=rulesOut.join("\n\n"),usedFonts=new Set();
 const animationText=css.match(/animation(?:-name)?\s*:\s*([^;}]+)/gi)||[];
 const animationNames=animationText.join(" ").split(/[,:\s]+/).filter(Boolean);
 for(const sheet of Array.from(document.styleSheets)){try{const scan=rules=>{for(const r of Array.from(rules||[])){if(r.cssRules&&/^@(?:-webkit-)?keyframes\b/i.test(r.cssText)){const name=r.cssText.match(/^@(?:-webkit-)?keyframes\s+([^\s{]+)/i)?.[1];if(name&&animationNames.includes(name))addRule(r.cssText,sheet.href||"inline <style>");}else if(r.cssRules)scan(r.cssRules);}};scan(sheet.cssRules);}catch(_){}}
 for(const m of css.matchAll(/font-family\s*:\s*([^;}]+)/gi))m[1].split(",").forEach(f=>usedFonts.add(f.trim().replace(/^["']|["']$/g,"").toLowerCase()));
 for(const sheet of Array.from(document.styleSheets)){try{const scan=rules=>{for(const r of Array.from(rules||[])){if(r.type===CSSRule.FONT_FACE_RULE){const f=r.style.getPropertyValue("font-family").trim().replace(/^["']|["']$/g,"").toLowerCase();if(usedFonts.has(f))addRule(r.cssText,sheet.href||"inline <style>");}else if(r.cssRules)scan(r.cssRules);}};scan(sheet.cssRules);}catch(_){}}
 const classRefs=new Set(),scriptRefs=new Set();
 const scanClassRules=rules=>{for(const r of Array.from(rules||[])){if(r.selectorText){for(const m of r.selectorText.matchAll(/\.([_a-zA-Z][\w-]*)/g))classRefs.add(m[1]);}if(r.cssRules)scanClassRules(r.cssRules);}};
 for(const sheet of Array.from(document.styleSheets)){try{scanClassRules(sheet.cssRules);}catch(_){}}
 for(const item of(Array.isArray(extraSheets)?extraSheets:[])){if(!item||!item.text)continue;try{const parsed=new CSSStyleSheet();parsed.replaceSync(item.text);scanClassRules(parsed.cssRules);}catch(_){}}
 for(const script of Array.from(document.scripts)){const source=script.textContent||"";for(const m of source.matchAll(/(?:classList\.(?:add|remove|toggle|contains)|className|querySelector(?:All)?)\s*[^;]{0,180}/g)){for(const cls of m[0].matchAll(/[_a-zA-Z][\w-]{1,}/g))scriptRefs.add(cls[0]);}}
 const htmlNodes=[root,...root.querySelectorAll("*")],classFindings=[],proposal=root.cloneNode(true);
 const proposalNodes=[proposal,...proposal.querySelectorAll("*")];
 htmlNodes.forEach((node,index)=>{for(const cls of Array.from(node.classList||[])){if(!classRefs.has(cls)&&!scriptRefs.has(cls)){classFindings.push({className:cls,tag:node.tagName.toLowerCase(),nodeIndex:index});proposalNodes[index]?.classList.remove(cls);}}});
 const originalHtml=root.outerHTML,proposedHtml=proposal.outerHTML;
 const overlaps=(a,b)=>a.elements.some(node=>b.elements.includes(node));
 const groups=new Map();for(const d of declarations){const key=d.property+"|"+d.value+"|"+d.important;if(!groups.has(key))groups.set(key,[]);groups.get(key).push(d);}
 const duplicates=[...groups.values()].map(g=>g.filter((d,i)=>g.some((other,j)=>i!==j&&overlaps(d,other)))).filter(g=>g.length>1);
 const byProperty=new Map();for(const d of declarations){if(!byProperty.has(d.property))byProperty.set(d.property,[]);byProperty.get(d.property).push(d);}
 const conflicts=[...byProperty.entries()].map(([property,items])=>({property,items:items.filter((d,i)=>items.some((other,j)=>i!==j&&(d.value!==other.value||d.important!==other.important)&&overlaps(d,other)))})).filter(x=>x.items.length>1);
 return{css,originalHtml,proposedHtml,classFindings,ruleCount,matchedElements:matched.size,sourceCount:sources.size,inaccessible:[...new Set(inaccessible)],warnings,simplifications,duplicates,conflicts,selected:root.tagName.toLowerCase()+(root.id?"#"+root.id:"")+(root.classList.length?"."+[...root.classList].join("."):""),declarationCount:declarations.length};
}
function render(result){
 lastResult=result;output.value=result.css||"";copyButton.disabled=!result.css;downloadButton.disabled=!result.css;if(reportButton)reportButton.disabled=false;
 const warnings=[...(result.warnings||[])];if(result.inaccessible?.length)warnings.push("فایل‌های غیرقابل‌دسترسی: "+result.inaccessible.length);
 status.textContent="عنصر: "+result.selected+"\nقوانین: "+result.ruleCount+" | عناصر منطبق: "+result.matchedElements+" | منابع: "+result.sourceCount+" | declarationها: "+result.declarationCount+(warnings.length?"\nهشدار: "+warnings.join(" | "):"");
 $("simplifications").innerHTML=result.simplifications.length?result.simplifications.map(x=>'<div class="item"><span class="'+(x.safe?"good":"warn")+'">'+(x.safe?"ایمن":"نیازمند بررسی")+'</span><code>'+esc(x.from)+'\n↓\n'+esc(x.to)+'</code><div class="small">'+esc(x.reason)+'</div></div>').join(""):'<div class="item">برای selectorهای بررسی‌شده، مسیر ساده‌تری با تطبیق دقیق عناصر پیدا نشد. selectorهای پیچیده و دارای pseudo/attribute فعلاً عمداً ساده‌سازی نمی‌شوند.</div>';
 const duplicateHtml=result.duplicates.map(g=>'<div class="item"><b>تکرار declaration ('+g.length+' بار)</b><code>'+esc(g[0].property+": "+g[0].value+(g[0].important?" !important":""))+'</code><div class="small">'+g.map(x=>esc(x.selector)).join("<br>")+'</div></div>').join("");
 const conflictHtml=result.conflicts.map(g=>'<div class="item"><b>'+esc(g.property)+'</b>'+g.items.map(x=>'<code>'+esc(x.value+(x.important?" !important":""))+' — '+esc(x.selector)+'</code>').join("")+'</div>').join("");
 const htmlReport=$("htmlReport");
 htmlReport.innerHTML='<div class="item"><b>کلاس‌های مشکوک به اضافه بودن:</b> '+result.classFindings.length+' مورد <span class="tag">نیازمند بررسی دستی</span><p class="small">نبودن ارجاع در CSSهای قابل‌خواندن و متن JavaScript، اثبات بی‌استفاده بودن کلاس نیست. ممکن است کلاس پویا، در فایل خارجی یا در کد تولیدشده استفاده شود. این نسخه HTML را خودکار تغییر نمی‌دهد.</p></div>'+
 '<div class="item"><b>HTML فعلی</b><pre class="codebox">'+esc(result.originalHtml||"")+'</pre></div>'+
 '<div class="item"><b>HTML پیشنهادی (صرفاً پیش‌نمایش)</b><pre class="codebox">'+esc(result.proposedHtml||"")+'</pre><button id="copyHtml">کپی HTML پیشنهادی</button></div>'+
 (result.classFindings.length?result.classFindings.map(x=>'<div class="item"><b class="warn">کلاس نیازمند بررسی</b><code>'+esc("."+x.className)+'</code><div class="small">روی عنصر '+esc(x.tag)+'؛ ارجاع مستقیم در CSS/JavaScript قابل‌خواندن پیدا نشد.</div></div>').join(""):'<div class="item">کلاس مشکوکی در محدوده انتخاب‌شده پیدا نشد.</div>');
 const copyHtmlButton=$("copyHtml");if(copyHtmlButton)copyHtmlButton.addEventListener("click",()=>navigator.clipboard.writeText(result.proposedHtml||""));
 $("findings").innerHTML='<div class="item"><b>تکرارها:</b> '+result.duplicates.length+' گروه<br><b>ویژگی‌های دارای مقادیر متفاوت:</b> '+result.conflicts.length+' مورد<div class="small">این گزارش تعارض احتمالی را نشان می‌دهد؛ تشخیص برنده نهایی Cascade به ترتیب، لایه‌ها، media و specificity وابسته است.</div></div>'+(duplicateHtml||'<div class="item">تکرار declaration در قوانین منطبق پیدا نشد.</div>')+(conflictHtml||'<div class="item">تعارض مقداری در declarationهای منطبق پیدا نشد.</div>');
}
let busy=false;
function run(){if(busy)return;busy=true;analyzeButton.disabled=true;status.textContent="در حال تحلیل CSS و بررسی selectorها…";
 const expr="("+pageAnalyzer.toString()+")([])";
 chrome.devtools.inspectedWindow.eval(expr,{useContentScriptContext:false},(result,error)=>{
  if(error||result?.error){status.textContent=error?.description||result?.error||"تحلیل انجام نشد.";busy=false;analyzeButton.disabled=false;return;}
  const urls=result.inaccessible||[];if(!urls.length){render(result);busy=false;analyzeButton.disabled=false;return;}
  chrome.runtime.sendMessage({type:"FETCH_CSS",urls},fetched=>{
   const expr2="("+pageAnalyzer.toString()+")("+JSON.stringify(fetched||[])+")";
   chrome.devtools.inspectedWindow.eval(expr2,{useContentScriptContext:false},(complete,err)=>{render(complete||result);if(err)status.textContent+="\n"+err.description;busy=false;analyzeButton.disabled=false;});
  });
 });
}
analyzeButton.addEventListener("click",run);
chrome.runtime.onMessage.addListener(message=>{if(message?.type==="CSS_USED_SELECTION_CHANGED")run();});
run();
copyButton.addEventListener("click",async()=>{try{await navigator.clipboard.writeText(output.value);status.textContent+="\nCSS کپی شد.";}catch(_){output.focus();output.select();document.execCommand("copy");status.textContent+="\nCSS کپی شد."; }});
downloadButton.addEventListener("click",()=>{const blob=new Blob([output.value],{type:"text/css;charset=utf-8"}),url=URL.createObjectURL(blob),a=document.createElement("a");a.href=url;a.download="akampack-used.css";a.click();URL.revokeObjectURL(url);});


// Build a standards-compliant ZIP archive without external libraries or network access.
function zipCrc32(bytes){
 let crc=0xffffffff;
 for(const byte of bytes){crc^=byte;for(let k=0;k<8;k++)crc=(crc>>>1)^((crc&1)?0xedb88320:0);}
 return (crc^0xffffffff)>>>0;
}
function makeZip(files){
 const encoder=new TextEncoder(),local=[],central=[];let offset=0;
 const u16=(v)=>new Uint8Array([v&255,(v>>>8)&255]);
 const u32=(v)=>new Uint8Array([v&255,(v>>>8)&255,(v>>>16)&255,(v>>>24)&255]);
 const join=parts=>{const out=new Uint8Array(parts.reduce((n,p)=>n+p.length,0));let at=0;for(const p of parts){out.set(p,at);at+=p.length;}return out;};
 for(const file of files){
  const name=encoder.encode(file.name),data=encoder.encode(file.content),crc=zipCrc32(data);
  const localHeader=join([u32(0x04034b50),u16(20),u16(0x0800),u16(0),u16(0),u16(0),u32(crc),u32(data.length),u32(data.length),u16(name.length),u16(0),name]);
  local.push(localHeader,data);
  const centralHeader=join([u32(0x02014b50),u16(20),u16(20),u16(0x0800),u16(0),u16(0),u16(0),u32(crc),u32(data.length),u32(data.length),u16(name.length),u16(0),u16(0),u16(0),u16(0),u32(0),u32(offset),name]);
  central.push(centralHeader);offset+=localHeader.length+data.length;
 }
 const centralBytes=join(central),localBytes=join(local),end=join([u32(0x06054b50),u16(0),u16(0),u16(files.length),u16(files.length),u32(centralBytes.length),u32(localBytes.length),u16(0)]);
 return new Blob([localBytes,centralBytes,end],{type:"application/zip"});
}
function safeReportValue(value){
 return JSON.parse(JSON.stringify(value,(key,item)=>{
  if(key==="elements")return undefined;
  if(item&&typeof item==="object"&&("nodeType" in item||item instanceof Element))return undefined;
  return item;
 }));
}
function exportFullReport(){
 if(!lastResult)return;
 const r=lastResult,stamp=new Date().toISOString(),base="akampack-css-report";
 const report={
  tool:"AkamPack CSS Analyzer",generatedAt:stamp,scope:r.selected,
  summary:{rules:r.ruleCount,matchedElements:r.matchedElements,sources:r.sourceCount,declarations:r.declarationCount},
  warnings:r.warnings||[],inaccessibleStylesheets:r.inaccessible||[],
  selectorSimplifications:r.simplifications||[],suspectedExtraClasses:r.classFindings||[],
  duplicateDeclarations:safeReportValue(r.duplicates||[]),
  possibleConflicts:safeReportValue(r.conflicts||[]),
  note:"گزارش تحلیلی است. کلاس‌های مشکوک و تعارض‌ها بدون بررسی حالت‌های پویا و تمام شرایط اجرا، مجوز حذف خودکار نیستند."
 };
 const findingsText=[
  "AkamPack CSS Analyzer — گزارش کامل",
  "زمان تولید: "+stamp,"عنصر انتخاب‌شده: "+(r.selected||""),
  "قوانین مرتبط: "+r.ruleCount,"عناصر منطبق: "+r.matchedElements,
  "منابع CSS: "+r.sourceCount,"Declarationها: "+r.declarationCount,
  "کلاس‌های مشکوک: "+(r.classFindings||[]).length,
  "گروه‌های تکراری: "+(r.duplicates||[]).length,
  "ویژگی‌های دارای تعارض احتمالی: "+(r.conflicts||[]).length,
  "توجه: این گزارش پیشنهاددهنده است؛ پیش از حذف یا جایگزینی، تغییرات باید در محیط آزمایشی بررسی شوند."
 ].join("\n");
 const files=[
  {name:"README-fa.txt",content:findingsText},
  {name:"report.json",content:JSON.stringify(report,null,2)},
  {name:"used.css",content:r.css||""},
  {name:"selected-original.html",content:r.originalHtml||""},
  {name:"selected-proposed.html",content:r.proposedHtml||""},
  {name:"selector-simplifications.json",content:JSON.stringify(r.simplifications||[],null,2)},
  {name:"html-class-findings.json",content:JSON.stringify(r.classFindings||[],null,2)},
  {name:"duplicates-and-conflicts.json",content:JSON.stringify({duplicates:report.duplicateDeclarations,conflicts:report.possibleConflicts},null,2)},
  {name:"warnings.json",content:JSON.stringify({warnings:report.warnings,inaccessibleStylesheets:report.inaccessibleStylesheets},null,2)}
 ];
 const blob=makeZip(files),url=URL.createObjectURL(blob),a=document.createElement("a");
 a.href=url;a.download=base+".zip";document.body.appendChild(a);a.click();a.remove();
 setTimeout(()=>URL.revokeObjectURL(url),1500);
 status.textContent+="\nبسته ZIP گزارش کامل آماده شد ("+files.length+" فایل).";
}
if(reportButton)reportButton.addEventListener("click",exportFullReport);
