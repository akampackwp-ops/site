const $=id=>document.getElementById(id);
const analyzeButton=$("analyze"),copyButton=$("copy"),downloadButton=$("download"),reportButton=$("exportReport"),chooseFolderButton=$("chooseFolder"),clearReportsButton=$("clearReports"),output=$("output"),status=$("status"),folderStatus=$("folderStatus");
let lastResult=null,reportFolderHandle=null;
document.querySelectorAll("[data-tab]").forEach(button=>button.addEventListener("click",()=>{
 document.querySelectorAll("[data-tab]").forEach(x=>x.classList.toggle("active",x===button));
 document.querySelectorAll(".panel").forEach(x=>x.classList.toggle("active",x.id==="panel-"+button.dataset.tab));
}));
function esc(value){return String(value).replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));}
function pageAnalyzer(extraSheets,extraScripts){
 const root=$0;
 if(!root||root.nodeType!==1)return{error:"ابتدا یک عنصر را در پنل Elements انتخاب کنید."};
 const inScope=node=>node===root||root.contains(node);
 const ancestor=node=>node!==root&&node.contains(root);
 const inaccessible=[],warnings=[],sources=new Set(),matched=new Set(),specificMatched=new Set(),qualifiedMatched=new Set(),structuralMatched=new Set(),broadMatched=new Set(),rulesOut=[],seenRules=new Set(),simplifications=[],declarations=[],selectorAudit=[],sourceInventory=[];let selectorsScanned=0,testHarnessExcludedRules=0;
 if(root===document.documentElement||root===document.body)warnings.push("محدوده انتخاب‌شده کل صفحه است؛ برای تحلیل دقیق‌تر، سکشن موردنظر را در Elements انتخاب کنید.");
 let ruleCount=0;
 const splitSelectors=text=>CSS_SELECTOR_LIST_SPLITTER(text);
 const relax=selector=>CSS_SELECTOR_METADATA(selector).relaxed;
 const query=selector=>{try{return [...document.querySelectorAll(selector||"*")];}catch(_){return null;}};
 const scopedQuery=selector=>{const nodes=query(selector);if(!nodes)return null;try{if(root.matches(selector)&&!nodes.includes(root))nodes.unshift(root);}catch(_){}return nodes.filter(inScope);};
 const touches=selector=>{const nodes=query(relax(selector));if(!nodes)return false;try{if(root.matches(relax(selector)))return true;}catch(_){}return nodes.some(n=>inScope(n)||ancestor(n));};
 const addRule=(css,source)=>{const text=css.trim(),key=(source||"unknown")+"|"+text;if(!text||seenRules.has(key))return;seenRules.add(key);rulesOut.push(text);if(source)sources.add(source);};
 const specificity=selector=>{const s=selector.replace(/:where\([^)]*\)/g,"");const ids=(s.match(/#[\w-]+/g)||[]).length;const legacyPseudoElements=(s.match(/:(?:before|after|first-line|first-letter)\b/g)||[]).length;const classes=Math.max(0,(s.match(/\.[\w-]+|\[[^\]]+\]|:(?!:)[\w-]+(?:\([^)]*\))?/g)||[]).length-legacyPseudoElements);const stripped=s.replace(/#[\w-]+|\.[\w-]+|\[[^\]]+\]|::?[\w-]+(?:\([^)]*\))?/g," ");const tags=(stripped.match(/(^|[\s>+~])(?:[a-zA-Z][\w-]*|\*)/g)||[]).filter(x=>x.trim()!=="*").length;const pseudoElements=(s.match(/::[\w-]+(?:\([^)]*\))?|:(?:before|after|first-line|first-letter)\b/g)||[]).length;return [ids,classes,tags+pseudoElements];};
 const sameSpec=(a,b)=>specificity(a).join(",")===specificity(b).join(",");
 const sameSetGlobal=(a,b)=>{const x=query(a),y=query(b);if(!x||!y||x.length!==y.length)return false;const set=new Set(x);return y.every(n=>set.has(n));};
 const sameSetInScope=(a,b)=>{const sx=scopedQuery(a),sy=scopedQuery(b);if(!sx||!sy||sx.length!==sy.length)return false;const set=new Set(sx);return sy.every(n=>set.has(n));};
 const evaluateConditions=conditions=>CSS_CONDITION_EVALUATOR(conditions,{media:query=>typeof matchMedia==="function"&&matchMedia(query).matches,supports:query=>typeof CSS!=="undefined"&&typeof CSS.supports==="function"&&CSS.supports(query)});
 const simplify=selector=>{
  if(/[,:\[\]>+~]/.test(selector)||selector.includes("("))return;
  const tokens=selector.trim().split(/\s+/);if(tokens.length<3||tokens.some(t=>!t))return;
  let current=tokens.slice(),changed=true;
  while(changed&&current.length>2){changed=false;for(let i=1;i<current.length-1;i++){const candidate=current.filter((_,j)=>j!==i).join(" ");if(sameSetInScope(selector,candidate)){current=current.filter((_,j)=>j!==i);changed=true;break;}}}
  const candidate=current.join(" ");if(candidate!==selector&&sameSetInScope(selector,candidate)){
   const before=specificity(selector),after=specificity(candidate),equal=before.join(",")==after.join(","),globalEquivalent=sameSetGlobal(selector,candidate);
   simplifications.push({from:selector,to:candidate,safe:false,scopeEquivalent:true,globalEquivalent,specificityBefore:before,specificityAfter:after,specificityChanged:!equal,reason:(equal?"در محدوده انتخاب‌شده عناصر و Specificity فعلی برابرند.":"در محدوده انتخاب‌شده عناصر برابرند اما Specificity تغییر می‌کند.")+(globalEquivalent?" تطبیق در کل DOM فعلی نیز برابر است.":" این برابری فقط در محدوده انتخاب‌شده برقرار است.")+" این نتیجه رفتارهای دیگر، media queryها و وضعیت‌های تعاملی را اثبات نمی‌کند؛ جایگزینی مستقیم هنوز ایمن اعلام نمی‌شود."});
  }
 };
 const collect=(rules,source,conditionPath=[],sourceOrderKnown=true)=>{
  const chunks=[];
  for(const rule of Array.from(rules||[])){
   if(rule.type===CSSRule.STYLE_RULE){
    const selectors=splitSelectors(rule.selectorText);selectorsScanned+=selectors.length;const relevant=selectors.filter(touches);
    if(relevant.length){
     chunks.push(rule.cssText);ruleCount++;const currentRuleId=ruleCount;
     for(const selector of relevant){
      const relaxedSelector=relax(selector),nodes=query(relaxedSelector),selectorElements=nodes?scopedQuery(relaxedSelector):[],outsideElements=nodes?nodes.filter(n=>!inScope(n)):[];
      const selectorMeta=CSS_SELECTOR_METADATA(selector),pseudoTarget=selectorMeta.pseudoTarget,pseudoStates=selectorMeta.pseudoStates,hasPseudoState=pseudoStates.length>0,specificityConfidence=selectorMeta.hasFunctionalPseudo?"unknown-functional-pseudo":selector.includes("\\")?"unknown-escaped-selector":"estimated-token-count";
      const coverageKind=CSS_SELECTOR_COVERAGE_KIND(selector,selectorMeta);selectorElements.forEach(n=>{matched.add(n);if(selector.trim()!=="*"&&pseudoTarget==="element"&&relaxedSelector.trim()!=="*")specificMatched.add(n);if(coverageKind==="qualified")qualifiedMatched.add(n);else if(coverageKind==="structural")structuralMatched.add(n);else if(coverageKind==="broad")broadMatched.add(n);});selectorAudit.push({selector,coverageKind,matchBreadth:selector.trim()==="*"?"universal":"specific",ruleSelectorText:rule.selectorText,relaxedSelector,source,ruleId:currentRuleId,sourceOrder:currentRuleId,sourceOrderKnown,origin:"author-stylesheet",specificity:specificity(selector),specificityConfidence,hasFunctionalPseudo:selectorMeta.hasFunctionalPseudo,conditions:conditionPath.slice(),conditionEvaluation:evaluateConditions(conditionPath),pseudoTarget,pseudoStates,hasPseudoState,scopeMatchCount:selectorElements.length,outsideMatchCount:outsideElements.length,documentMatchCount:nodes?nodes.length:null,usesStateOrPseudo:relaxedSelector!==selector,matchMode:relaxedSelector!==selector?"pseudo-relaxed-dom-match":"current-dom-match",sampleElements:selectorElements.slice(0,5).map(node=>({tag:String(node?.tagName||"").toLowerCase(),id:node.id||"",classes:Array.from(node.classList||[]).slice(0,8)}))});
      simplify(selector);
      for(const declaration of Array.from(rule.style||[])){
       const value=rule.style.getPropertyValue(declaration).trim(),important=rule.style.getPropertyPriority(declaration)==="important";
       declarations.push({property:declaration,value,important,selector,ruleSelectorText:rule.selectorText,source,ruleId:currentRuleId,sourceOrder:currentRuleId,sourceOrderKnown,origin:"author-stylesheet",specificity:specificity(selector),specificityConfidence,hasFunctionalPseudo:selectorMeta.hasFunctionalPseudo,conditions:conditionPath.slice(),conditionEvaluation:evaluateConditions(conditionPath),pseudoTarget,pseudoStates,hasPseudoState,elements:selectorElements,sampleElements:selectorElements.slice(0,5).map(node=>({tag:String(node?.tagName||"").toLowerCase(),id:node.id||"",classes:Array.from(node.classList||[]).slice(0,6)}))});
      }
     }
    }
   }else if(rule.type===CSSRule.IMPORT_RULE){try{if(rule.styleSheet)chunks.push(...collect(rule.styleSheet.cssRules,rule.href||source,conditionPath.concat(rule.cssText||"@import"),sourceOrderKnown));}catch(_){if(rule.href)inaccessible.push(rule.href);}}
   else if(rule.cssRules){const open=rule.cssText.indexOf("{"),header=open>=0?rule.cssText.slice(0,open).trim():String(rule.cssText||"").split("{")[0].trim();const nested=collect(rule.cssRules,source,conditionPath.concat(header),sourceOrderKnown);if(nested.length)chunks.push(header+" {\n"+nested.join("\n")+"\n}");}
  }
  if(chunks.length&&source)sources.add(source);return chunks;
 };
 for(const sheet of Array.from(document.styleSheets)){const source=sheet.href||"inline <style>";const owner=sheet.ownerNode;const harness=!!(!sheet.href&&owner?.tagName==="STYLE"&&/Test harness only: visually separate the three original documents/i.test(owner.textContent||""));if(harness){let count=0;try{const walk=items=>{for(const rule of Array.from(items||[])){if(rule.type===CSSRule.STYLE_RULE)count++;else if(rule.cssRules)walk(rule.cssRules);}};walk(sheet.cssRules);}catch(_){}testHarnessExcludedRules+=count;sourceInventory.push({source,kind:"test-harness",status:"excluded",reason:"CSS قاب‌بندی fixture آزمایشی؛ خارج از تحلیل CSS پروژه.",topLevelRuleCount:sheet.cssRules?.length??null,usedRuleCount:0,excludedRuleCount:count});continue;}try{const cssRules=sheet.cssRules,chunks=collect(cssRules,source,[]);sourceInventory.push({source,kind:sheet.href?"external":"inline",status:"readable",media:sheet.media?.mediaText||"",disabled:!!sheet.disabled,ownerTag:owner?.tagName?.toLowerCase()||null,ownerId:owner?.id||"",topLevelRuleCount:cssRules.length,usedRuleCount:chunks.length});if(chunks.length)addRule(chunks.join("\n"),source);}catch(error){sourceInventory.push({source,kind:sheet.href?"external":"inline",status:"inaccessible",error:String(error),topLevelRuleCount:null,usedRuleCount:0});if(sheet.href)inaccessible.push(sheet.href);}}
 const inlineNodes=new Set();for(let n=root;n&&n.nodeType===1;n=n.parentElement)if(n.hasAttribute("style"))inlineNodes.add(n);root.querySelectorAll("[style]").forEach(n=>inlineNodes.add(n));
 let inlineRuleId=0,inlineStyleDeclarationCount=0;for(const n of inlineNodes){const selector=n.tagName.toLowerCase()+(n.id?"#"+n.id:"")+Array.from(n.classList||[]).map(name=>"."+name).join("");addRule("/* inline style attribute: "+selector+" */\n"+selector+" { "+n.getAttribute("style")+" }","inline style attribute");const id=++inlineRuleId;for(const property of Array.from(n.style||[])){inlineStyleDeclarationCount++;declarations.push({property,value:n.style.getPropertyValue(property).trim(),important:n.style.getPropertyPriority(property)==="important",selector:"[inline style: "+selector+"]",ruleSelectorText:"inline style attribute on "+selector,source:"inline style attribute",ruleId:id,sourceOrder:ruleCount+id,sourceOrderKnown:false,origin:"author-inline-style",specificity:[0,0,0],specificityKind:"inline",conditions:[],pseudoTarget:"element",pseudoStates:[],elements:inScope(n)?[n]:[],contextOnly:!inScope(n),sampleElements:[{tag:n.tagName.toLowerCase(),id:n.id||"",classes:Array.from(n.classList||[]).slice(0,6)}]});}}
 if(inlineNodes.size)sourceInventory.push({source:"inline style attribute",kind:"inline-style-attribute",status:"readable",topLevelRuleCount:inlineNodes.size,usedRuleCount:inlineNodes.size,inlineDeclarationCount:inlineStyleDeclarationCount,contextAncestorCount:[...inlineNodes].filter(n=>!inScope(n)).length});
 for(const item of(Array.isArray(extraSheets)?extraSheets:[])){if(!item.text){const prior=sourceInventory.find(entry=>entry.source===(item.url||"unknown"));if(prior)Object.assign(prior,{status:"fetch-failed",error:item.error||"متن منبع دریافت نشد"});else sourceInventory.push({source:item.url||"unknown",kind:"fetched-external",status:"fetch-failed",error:item.error||"متن منبع دریافت نشد",topLevelRuleCount:null,usedRuleCount:0});warnings.push("خواندن نشد: "+item.url);continue;}try{const parsed=new CSSStyleSheet();parsed.replaceSync(item.text);const alreadyReadable=sourceInventory.some(entry=>entry.source===(item.url||"unknown")&&entry.status==="readable");if(alreadyReadable)continue;const chunks=collect(parsed.cssRules,item.url,[],false);const prior=sourceInventory.find(entry=>entry.source===(item.url||"unknown"));if(prior)Object.assign(prior,{status:"readable-after-fetch",error:null,topLevelRuleCount:parsed.cssRules.length,usedRuleCount:chunks.length});else sourceInventory.push({source:item.url||"unknown",kind:"fetched-external",status:"readable-after-fetch",topLevelRuleCount:parsed.cssRules.length,usedRuleCount:chunks.length,sourceOrderKnown:false});if(chunks.length)addRule(chunks.join("\n"),item.url);}catch(error){sourceInventory.push({source:item.url||"unknown",kind:"fetched-external",status:"parse-error",error:String(error),topLevelRuleCount:null,usedRuleCount:0});warnings.push("خطا در CSS خارجی "+item.url+": "+String(error));}}
 const fetchedUrls=new Set((Array.isArray(extraSheets)?extraSheets:[]).filter(item=>item&&item.text).map(item=>item.url));
 for(let i=inaccessible.length-1;i>=0;i--)if(fetchedUrls.has(inaccessible[i]))inaccessible.splice(i,1);
 const css=rulesOut.join("\n\n"),usedFonts=new Set();
 const animationText=css.match(/animation(?:-name)?\s*:\s*([^;}]+)/gi)||[];
 const animationNames=animationText.join(" ").split(/[,:\s]+/).filter(Boolean);
 const auxiliarySheets=[];
 for(const sheet of Array.from(document.styleSheets)){try{auxiliarySheets.push({sheet,source:sheet.href||"inline <style>"});}catch(_){}}
 for(const item of(Array.isArray(extraSheets)?extraSheets:[])){if(!item||!item.text)continue;try{const parsed=new CSSStyleSheet();parsed.replaceSync(item.text);auxiliarySheets.push({sheet:parsed,source:item.url||"fetched stylesheet"});}catch(_){}}
 for(const entry of auxiliarySheets){try{const scan=rules=>{for(const r of Array.from(rules||[])){if(r.cssRules&&/^@(?:-webkit-)?keyframes\b/i.test(r.cssText)){const name=r.cssText.match(/^@(?:-webkit-)?keyframes\s+([^\s{]+)/i)?.[1];if(name&&animationNames.includes(name))addRule(r.cssText,entry.source);}else if(r.cssRules)scan(r.cssRules);}};scan(entry.sheet.cssRules);}catch(_){}}
 for(const m of css.matchAll(/font-family\s*:\s*([^;}]+)/gi))m[1].split(",").forEach(f=>usedFonts.add(f.trim().replace(/^["']|["']$/g,"").toLowerCase()));
 for(const entry of auxiliarySheets){try{const scan=rules=>{for(const r of Array.from(rules||[])){if(r.type===CSSRule.FONT_FACE_RULE){const f=r.style.getPropertyValue("font-family").trim().replace(/^["']|["']$/g,"").toLowerCase();if(usedFonts.has(f))addRule(r.cssText,entry.source);}else if(r.cssRules)scan(r.cssRules);}};scan(entry.sheet.cssRules);}catch(_){}}
 const classRefs=new Set(),scriptRefs=new Set(),scriptUrls=Array.from(document.scripts).map(s=>s.src).filter(Boolean);
 const scanClassRules=rules=>{for(const r of Array.from(rules||[])){if(r.selectorText){for(const m of r.selectorText.matchAll(/\.([_a-zA-Z][\w-]*)/g))classRefs.add(m[1]);}if(r.cssRules)scanClassRules(r.cssRules);}};
 for(const sheet of Array.from(document.styleSheets)){try{scanClassRules(sheet.cssRules);}catch(_){}}
 for(const item of(Array.isArray(extraSheets)?extraSheets:[])){if(!item||!item.text)continue;try{const parsed=new CSSStyleSheet();parsed.replaceSync(item.text);scanClassRules(parsed.cssRules);}catch(_){}}
 const scriptTexts=[...Array.from(document.scripts).filter(s=>!s.src).map(s=>s.textContent||""),...(Array.isArray(extraScripts)?extraScripts.map(s=>s?.text||""):[])];
 const addScriptClasses=source=>{
  const patterns=[/classList\.(?:add|remove|toggle|contains)\s*\(([^)]*)\)/g,/setAttribute\s*\(\s*["']class["']\s*,\s*([^)]*)\)/g,/className\s*(?:\+?=)\s*([^;\n]+)/g,/\.(?:querySelector|querySelectorAll|matches|closest)\s*\(\s*["'`]([^"'`]+)["'`]/g];
  for(const pattern of patterns)for(const match of source.matchAll(pattern)){const value=match[1]||"";for(const cls of value.matchAll(/\.([_a-zA-Z][\w-]*)/g))scriptRefs.add(cls[1]);if(/classList|className|setAttribute/.test(match[0]))for(const cls of value.matchAll(/["'`]([_a-zA-Z][\w-]*(?:\s+[_a-zA-Z][\w-]*)*)["'`]/g))cls[1].split(/\s+/).forEach(name=>scriptRefs.add(name));}
 };
 scriptTexts.forEach(addScriptClasses);
 const htmlNodes=[root,...root.querySelectorAll("*")],shadowHosts=htmlNodes.filter(node=>!!node.shadowRoot),adoptedStyleSheetCount=(document.adoptedStyleSheets||[]).length+shadowHosts.reduce((count,node)=>count+(node.shadowRoot?.adoptedStyleSheets||[]).length,0),scopeDoc={querySelectorAll:selector=>{let nodes=[];try{if(root.matches(selector))nodes.push(root);}catch(_){}return nodes.concat(Array.from(root.querySelectorAll(selector)));}},auditNodes=htmlNodes.filter(node=>!(node===root&&root.hasAttribute("data-test-source"))),classFindings=[],classUsageMap=new Map();if(shadowHosts.length)warnings.push("در محدوده انتخاب‌شده "+shadowHosts.length+" میزبان Shadow DOM پیدا شد؛ محتوای Shadow Root در این تحلیل وارد نشده است.");
 auditNodes.forEach((node,index)=>{for(const cls of Array.from(node.classList||[])){if(!classUsageMap.has(cls))classUsageMap.set(cls,{className:cls,count:0,tags:new Set(),cssReferenced:classRefs.has(cls),javascriptReferenced:scriptRefs.has(cls),sampleElements:[]});const item=classUsageMap.get(cls);item.count++;item.tags.add(String(node?.tagName||"").toLowerCase());if(item.sampleElements.length<5)item.sampleElements.push({nodeIndex:index,tag:String(node?.tagName||"").toLowerCase(),id:node.id||""});}});
 const classUsageAudit=[...classUsageMap.values()].map(item=>({...item,tags:[...item.tags],status:item.cssReferenced?"css-referenced":item.javascriptReferenced?"javascript-referenced":"no-static-reference-found",confidence:item.cssReferenced||item.javascriptReferenced?"observed-reference":"low",note:item.cssReferenced?"ارجاع کلاس در CSS خواندنی پیدا شد.":item.javascriptReferenced?"ارجاع کلاس در JavaScript خواندنی پیدا شد.":"در منابع قابل‌خواندن ارجاع ایستا پیدا نشد؛ ممکن است کلاس پویا، مربوط به وضعیت تعاملی، یا وابسته به منبع/کد غیرقابل‌دسترسی باشد."}));
 classUsageAudit.filter(item=>item.status==="no-static-reference-found").forEach(item=>classFindings.push({className:item.className,count:item.count,tags:item.tags,confidence:"low",status:"unverified",reason:item.note,sampleElements:item.sampleElements}));
 const elementPath=node=>{const parts=[];for(let current=node;current&&current.nodeType===1&&current!==document.documentElement;current=current.parentElement){const tag=current.tagName.toLowerCase(),siblings=current.parentElement?Array.from(current.parentElement.children).filter(item=>item.tagName===current.tagName):[current],index=siblings.indexOf(current)+1;parts.unshift(tag+":nth-of-type("+index+")");if(current===document.body)break;}return "html > "+parts.join(" > ");};const pageContext={title:document.title||"",origin:location.origin||"",language:document.documentElement.lang||"",direction:document.documentElement.dir||"",compatMode:document.compatMode||"",readyState:document.readyState||"",viewport:{width:innerWidth||0,height:innerHeight||0,devicePixelRatio:devicePixelRatio||1},stylesheetCount:document.styleSheets.length,adoptedStyleSheetCount};const idCounts=new Map();auditNodes.forEach(node=>{if(node.id)idCounts.set(node.id,(idCounts.get(node.id)||0)+1);});
 const matchedAuditNodes=[...matched].filter(node=>auditNodes.includes(node)),specificMatchedAuditNodes=[...specificMatched].filter(node=>auditNodes.includes(node)),qualifiedMatchedAuditNodes=[...qualifiedMatched].filter(node=>auditNodes.includes(node)),structuralMatchedAuditNodes=[...structuralMatched].filter(node=>auditNodes.includes(node)),broadMatchedAuditNodes=[...broadMatched].filter(node=>auditNodes.includes(node));const scopeMetrics={root:{tag:root.tagName.toLowerCase(),id:root.id||"",classes:Array.from(root.classList||[]),path:elementPath(root),attributes:Array.from(root.attributes||[]).map(a=>a.name)},elements:htmlNodes.length,analyzedElements:auditNodes.length,matchedElements:qualifiedMatchedAuditNodes.length,qualifiedMatchedElements:qualifiedMatchedAuditNodes.length,structuralMatchedElements:structuralMatchedAuditNodes.length,broadSelectorMatchedElements:broadMatchedAuditNodes.length,selectorMatchedElements:specificMatchedAuditNodes.length,allSelectorMatchedElements:matchedAuditNodes.length,universalOnlyMatchedElements:Math.max(0,matchedAuditNodes.length-specificMatchedAuditNodes.length),unmatchedElements:Math.max(0,auditNodes.length-qualifiedMatchedAuditNodes.length),qualifiedUnmatchedElements:Math.max(0,auditNodes.length-qualifiedMatchedAuditNodes.length),nonUniversalUnmatchedElements:Math.max(0,auditNodes.length-specificMatchedAuditNodes.length),elementCoverageRatio:auditNodes.length?qualifiedMatchedAuditNodes.length/auditNodes.length:0,qualifiedElementCoverageRatio:auditNodes.length?qualifiedMatchedAuditNodes.length/auditNodes.length:0,selectorMatchCoverageRatio:auditNodes.length?specificMatchedAuditNodes.length/auditNodes.length:0,uniqueClasses:classUsageAudit.length,uniqueIds:idCounts.size,duplicateIds:[...idCounts.entries()].filter(([,count])=>count>1).map(([id,count])=>({id,count})),inlineStyleElements:auditNodes.filter(node=>node.hasAttribute("style")).length,iframes:auditNodes.filter(node=>String(node?.tagName||"").toLowerCase()==="iframe").length,shadowRootsDetected:shadowHosts.length,adoptedStyleSheetsDetected:adoptedStyleSheetCount,forms:auditNodes.filter(node=>["form","input","select","textarea","button"].includes(String(node?.tagName||"").toLowerCase())).length};
 const scriptInventory=Array.from(document.scripts).map((node,index)=>{const src=node.src||"",fetched=(Array.isArray(extraScripts)?extraScripts:[]).find(item=>item?.url===src);return{index,kind:src?"external":"inline",source:src||"inline script #"+(index+1),status:!src?"readable-inline":fetched?.text?"readable-after-fetch":fetched?.error?"fetch-failed":"not-fetched"};});
 const cleanupFindings=[],classNodes=new Map();
 auditNodes.forEach(node=>Array.from(node.classList||[]).forEach(cls=>{if(!classNodes.has(cls))classNodes.set(cls,[]);classNodes.get(cls).push(node);}));
 for(const [cls,nodes] of classNodes)if(nodes.every(node=>String(node?.tagName||"").toLowerCase()===cls)&&Array.from(scopeDoc.querySelectorAll("."+CSS.escape(cls))).every(node=>String(node?.tagName||"").toLowerCase()===cls)&&!scriptRefs.has(cls))cleanupFindings.push({type:"same-as-tag",className:cls,tag:cls,count:nodes.length,confidence:"review",message:"نام کلاس با تگ HTML یکسان است؛ اگر نقش مستقلی ندارد، استایل را به خود تگ منتقل و کلاس را حذف کنید.",htmlSuggestion:"حذف کلاس "+cls+" از تگ "+cls,cssSuggestion:"بررسی جایگزینی ."+cls+" با "+cls+"؛ Specificity تغییر می‌کند."});
 for(const parent of auditNodes){if(parent.tagName.toLowerCase()!=="tr")continue;const cells=Array.from(parent.children).filter(node=>String(node?.tagName||"").toLowerCase()==="td");if(cells.length<2)continue;const shared=[...new Set(cells.flatMap(node=>Array.from(node.classList||[])))].filter(cls=>cells.every(node=>node.classList.contains(cls)));for(const cls of shared){const globalNodes=Array.from(scopeDoc.querySelectorAll("."+CSS.escape(cls)));const parentRows=[...new Set(globalNodes.map(node=>node.parentElement))];const sameContext=globalNodes.length>0&&parentRows.every(row=>row?.tagName.toLowerCase()==="tr"&&row.className===parent.className&&Array.from(row.children).filter(node=>String(node?.tagName||"").toLowerCase()==="td").length>=2&&Array.from(row.children).filter(node=>String(node?.tagName||"").toLowerCase()==="td").every(node=>node.classList.contains(cls)));if(sameContext&&!scriptRefs.has(cls)){const parentClasses=Array.from(parent.classList||[]).map(name=>"."+name).join("");cleanupFindings.push({type:"repeated-child-class",className:cls,parent:"tr"+parentClasses,child:"td",count:cells.length,confidence:"review",message:"کلاس یکسان روی تمام سلول‌های مستقیم این ردیف تکرار شده است؛ امکان انتقال هدف‌گیری به والد وجود دارد.",htmlSuggestion:"حذف کلاس "+cls+" از tdهای مستقیم "+("tr"+parentClasses),cssSuggestion:"بررسی جایگزینی ."+cls+" یا td."+cls+" با "+("tr"+parentClasses+" td")+"؛ specificity را بررسی کنید."});}}}
 const standards=[];
 for(const node of auditNodes){const tag=String(node?.tagName||"").toLowerCase(),classes=Array.from(node.classList||[]);if((tag==="body"||tag==="main")&&classes.some(cls=>/(?:^|[-_])(home|product|elem|about|contact|page)(?:$|[-_])/i.test(cls)))standards.push({type:"page-class-on-root",tag,classes,message:"کلاس نام صفحه روی body/main با الگوی عمومی پروژه سازگار نیست."});for(const cls of classes){if(/^(?:c\d+|p\d+|b\d+|s\d+)-|-[a-z]\d+$|^(?:temp|test|tmp)-/i.test(cls))standards.push({type:"temporary-class-name",tag,className:cls,message:"کلاس دارای پیشوند شماره‌دار یا نام موقت است؛ نام عمومی و معنادار انتخاب شود."});}if(node.hasAttribute("style"))standards.push({type:"inline-style",tag,message:"استایل inline پیدا شد؛ در صورت امکان به کلاس مشترک و فایل CSS منتقل شود."});if(tag==="section"&&node.classList.contains("section"))standards.push({type:"redundant-section-class",tag,className:"section",message:"کلاس section روی تگ section احتمالاً زائد است؛ ابتدا CSS و JavaScript را بررسی کنید."});}
 const styleText=[...Array.from(document.styleSheets).map(sheet=>{try{return Array.from(sheet.cssRules).map(rule=>rule.cssText).join("\n");}catch(_){return "";}}),...(Array.isArray(extraSheets)?extraSheets.map(item=>item.text||""):[])].join("\n");
 if(/:scope\b|@scope\b/i.test(styleText))standards.push({type:"scope-selector",message:":scope یا @scope پیدا شد؛ طبق استاندارد پروژه باید حذف و با ساختار مناسب جایگزین شود."});
 if(/letter-spacing\s*:/i.test(styleText))standards.push({type:"letter-spacing",message:"letter-spacing پیدا شد؛ طبق استاندارد پروژه استفاده نشود."});
 if(/(?:margin|padding|border)-(?:left|right)\s*:|(?:^|[;{])\s*(?:left|right)\s*:/im.test(styleText))standards.push({type:"physical-direction",message:"ویژگی‌های جهت‌دار چپ/راست پیدا شد؛ در صورت امکان از ویژگی‌های منطقی مانند margin-inline و padding-inline استفاده کن."});
 if(auditNodes.some(node=>String(node?.tagName||"").toLowerCase()==="iframe"))standards.push({type:"iframe",message:"iframe در صفحه پیدا شد؛ طبق استاندارد پروژه از iframe استفاده نشود."});
 for(const node of auditNodes){if(String(node?.tagName||"").toLowerCase()!=="section"||!node.id)continue;const id=node.id,anchor=Array.from(scopeDoc.querySelectorAll("a[href]")).some(a=>a.getAttribute("href")==="#"+id),cssUse=new RegExp("#"+id+"(?:\\b|[^\\w-])").test(styleText),jsUse=scriptTexts.some(source=>source.includes(id));if(!anchor&&!cssUse&&!jsUse)standards.push({type:"unneeded-section-id",id,message:"برای این section شناسه‌ای پیدا شد که در لینک، CSS یا JavaScript قابل‌خواندن استفاده نشده؛ در صورت نداشتن کاربرد مستقیم حذفش کن."});}
 const ariaCleanup=analyzeAriaCleanup(scopeDoc,scriptTexts.join("\n"),styleText,()=>{});
 for(const item of ariaCleanup)cleanupFindings.push({type:"aria-cleanup",className:item.className||item.tag,attribute:item.attribute,parent:item.id?"#"+item.id:item.tag,confidence:item.confidence,message:item.reason,htmlSuggestion:item.action+" "+item.attribute,cssSuggestion:"پیش از حذف، نبود ارجاع در CSS و JavaScript بررسی شده است."});
 if(scriptUrls.length&&!(Array.isArray(extraScripts)&&extraScripts.length))warnings.push("فایل JavaScript خارجی در صفحه وجود دارد اما محتوای آن هنوز بررسی نشده است.");for(const item of(Array.isArray(extraScripts)?extraScripts:[]))if(item?.error)warnings.push("خواندن JavaScript خارجی ممکن نشد: "+item.url);
 const originalHtml=root.outerHTML;
 const proposedRoot=root.cloneNode(true),proposedNodes=[proposedRoot,...proposedRoot.querySelectorAll("*")];
 for(const item of ariaCleanup)if(item.confidence==="safe"&&proposedNodes[item.nodeIndex])proposedNodes[item.nodeIndex].removeAttribute(item.attribute);
 const proposedHtml=proposedRoot.outerHTML;
 const cssRefactors=analyzeCssFactoring(css,()=>{},"CSS محدوده انتخاب‌شده",scopeDoc,sources.size);
 for(const item of cssRefactors)cleanupFindings.push({type:"css-refactor",className:item.selectors.join(", "),message:"ویژگی‌های مشترک در "+item.ruleCount+" قانون پیدا شد؛ امکان گروه‌بندی وجود دارد.",htmlSuggestion:item.modifierProposal?item.modifierProposal.rows.map(row=>row.oldClass+" → "+row.modifier).join("، "):"کلاس‌های فعلی حفظ شوند؛ فقط CSS گروه‌بندی شود.",cssSuggestion:item.modifierProposal?item.modifierProposal.proposedCss:item.proposedCss});
 const relationships=CSS_ANALYSIS_MODEL(declarations);const {sharedDeclarations,exactDuplicateRules,possibleOverlaps,cascadeCandidates,unresolvedOverlaps}=relationships;const duplicates=sharedDeclarations,conflicts=possibleOverlaps;
 return{css,originalHtml,proposedHtml,classFindings,classUsageAudit,selectorAudit,sourceInventory,scriptInventory,scopeMetrics,selectorsScanned,cleanupFindings,ariaCleanup,cssRefactors,standards,scriptUrls,pageContext,ruleCount,relationshipMetrics:relationships.metrics,matchedElements:specificMatchedAuditNodes.length,allSelectorMatchedElements:matchedAuditNodes.length,universalOnlyMatchedElements:Math.max(0,matchedAuditNodes.length-specificMatchedAuditNodes.length),sourceCount:sources.size,inaccessible:[...new Set(inaccessible)],warnings,simplifications,duplicates,conflicts,sharedDeclarations,exactDuplicateRules,possibleOverlaps,cascadeCandidates,unresolvedOverlaps,testHarnessExcludedRules,inlineStyleRuleCount:inlineRuleId,inlineStyleDeclarationCount,selected:root.tagName.toLowerCase()+(root.id?"#"+root.id:"")+(root.classList.length?"."+[...root.classList].join("."):""),declarationCount:declarations.length};
}
function render(result){
 lastResult=result;output.value=result.css||"";copyButton.disabled=!result.css;downloadButton.disabled=!result.css;if(reportButton)reportButton.disabled=false;
 const warnings=[...(result.warnings||[])];if(result.inaccessible?.length)warnings.push("فایل‌های غیرقابل‌دسترسی: "+result.inaccessible.length);
 status.textContent="عنصر: "+result.selected+"\nقوانین: "+result.ruleCount+" | عناصر qualified: "+result.matchedElements+" | ساختاری: "+(result.scopeMetrics?.structuralMatchedElements||0)+" | تگ عمومی: "+(result.scopeMetrics?.broadSelectorMatchedElements||0)+" | منابع: "+result.sourceCount+" | declarationها: "+result.declarationCount+(result.pageContext?.viewport?"\nنمای فعلی: "+result.pageContext.viewport.width+"×"+result.pageContext.viewport.height:"")+(warnings.length?"\nهشدار: "+warnings.join(" | "):"");
 $("simplifications").innerHTML=result.simplifications.length?result.simplifications.map(x=>'<div class="item"><span class="'+(x.safe?"good":"warn")+'">'+(x.safe?"ایمن":"نیازمند بررسی")+'</span><code>'+esc(x.from)+'\n↓\n'+esc(x.to)+'</code><div class="small">'+esc(x.reason)+'</div></div>').join(""):'<div class="item">برای selectorهای بررسی‌شده، مسیر ساده‌تری با تطبیق دقیق عناصر پیدا نشد. selectorهای پیچیده و دارای pseudo/attribute فعلاً عمداً ساده‌سازی نمی‌شوند.</div>';
 const exactHtml=(result.exactDuplicateRules||[]).map(g=>'<div class="item"><b>قانون کاملاً تکراری</b><code>'+esc(g.selector)+'</code><div class="small">قوانین: '+esc((g.ruleIds||[]).join(", "))+' — '+esc((g.declarations||[]).map(d=>d.property+": "+d.value+(d.important?" !important":"")).join("; "))+' — شرایط: '+esc((g.conditions||[]).join(" / ")||"بدون شرط تو در تو")+'</div></div>').join("");
 const duplicateHtml=result.duplicates.map(g=>'<div class="item"><b>Declaration مشترک در '+g.distinctRules+' قانون</b><code>'+esc(g.property+": "+g.value+(g.important?" !important":""))+'</code><div class="small">'+g.items.map(x=>esc(x.selector)).join("<br>")+'</div><div class="small">هم‌پوشانی جفتی روی عنصر مشترک: '+g.overlapPairs.length+'</div></div>').join("");
 const conflictHtml=result.conflicts.map(g=>'<div class="item"><b>'+(g.priorityDifferenceProperties?"اختلاف اولویت":g.cascadeCandidateProperties?"کاندیدای تعارض در context یکسان":"هم‌پوشانی حل‌نشده")+" — "+g.propertyCount+" ویژگی"+'</b>'+g.items.map(x=>'<code>'+esc(x.selector)+'</code>').join("")+'<div class="small">'+g.properties.map(p=>{const resolution=p.cascadeResolution||{},winner=resolution.status==="resolved"?(resolution.winner==="first"?"قانون اول":resolution.winner==="second"?"قانون دوم":"نامشخص"):"نامشخص";return esc(p.property+": "+p.firstValue+(p.firstImportant?" !important":"")+" ↔ "+p.secondValue+(p.secondImportant?" !important":"")+" ("+p.classification+") | برنده: "+winner+(resolution.by?" بر اساس "+resolution.by:"")+" | "+(resolution.reason||""))}).join("<br>")+'</div><div class="small">عناصر مشترک: '+g.sharedElementCount+' | Specificity: '+(g.specificityComparable?"قابل مقایسه":"نامطمئن")+' | ترتیب منبع: '+(g.sourceOrderComparable?"قابل مقایسه":"نامشخص")+'</div></div>').join("");
 const htmlReport=$("htmlReport");
 htmlReport.innerHTML='<div class="item"><b>کلاس‌های مشکوک به اضافه بودن:</b> '+result.classFindings.length+' مورد <span class="tag">نیازمند بررسی دستی</span><p class="small">نبودن ارجاع قابل‌خواندن، اثبات بی‌استفاده بودن کلاس نیست. کلاس‌های پویا، فایل‌های JavaScript خارجی و کدهای تولیدشده ممکن است قابل‌تشخیص نباشند. هیچ کلاسی خودکار حذف نمی‌شود.</p></div>'+
 '<div class="item"><b>HTML فعلی</b><pre class="codebox">'+esc(result.originalHtml||"")+'</pre></div>'+
 '<div class="item"><b>HTML پیشنهادی (صرفاً پیش‌نمایش)</b><pre class="codebox">'+esc(result.proposedHtml||"")+'</pre><button id="copyHtml">کپی HTML پیشنهادی</button></div>'+
 (result.classFindings.length?result.classFindings.map(x=>'<div class="item"><b class="warn">کلاس نیازمند بررسی</b><code>'+esc("."+x.className)+'</code><div class="small">روی عنصر '+esc(x.tag)+'؛ ارجاع مستقیم در CSS/JavaScript قابل‌خواندن پیدا نشد.</div></div>').join(""):'<div class="item">کلاس مشکوکی در محدوده انتخاب‌شده پیدا نشد.</div>');
 const cleanupReport=$("cleanupReport");
 cleanupReport.innerHTML='<div class="item"><b>پیشنهادهای ساختاری</b> '+(result.cleanupFindings||[]).length+' مورد</div>'+
 (result.cleanupFindings||[]).map(item=>'<div class="item"><b>'+esc(item.type==="same-as-tag"?"کلاس هم‌نام با تگ":item.type==="aria-cleanup"?"ویژگی ARIA قابل حذف/بازبینی":item.type==="css-refactor"?"یکپارچه‌سازی Declarationهای CSS":"کلاس تکراری فرزندان")+'</b><code>'+esc(item.className)+' — '+esc(item.parent||item.tag)+'</code><div class="small">'+esc(item.message)+'</div><div class="small">HTML: '+esc(item.htmlSuggestion)+'</div><div class="small">CSS: '+esc(item.cssSuggestion)+'</div><span class="tag">نیازمند بازبینی</span></div>').join("")+
 '<div class="item"><b>قواعد کدنویسی پروژه</b> '+(result.standards||[]).length+' مورد</div>'+
 (result.standards||[]).map(item=>'<div class="item"><b>'+esc(item.type)+'</b><div class="small">'+esc(item.message)+'</div></div>').join("")+
 ((result.cleanupFindings||[]).length||(result.standards||[]).length?"":"<div class=\"item\">موردی از قواعد فعلی در محدوده انتخاب‌شده پیدا نشد.</div>")+
 '<div class="small">پیشنهادها خودکار اعمال نمی‌شوند؛ موارد وابسته به specificity و JS پویا باید بررسی شوند.</div>';
 const copyHtmlButton=$("copyHtml");if(copyHtmlButton)copyHtmlButton.addEventListener("click",()=>navigator.clipboard.writeText(result.proposedHtml||""));
 $("findings").innerHTML='<div class="item"><b>قوانین کاملاً تکراری:</b> '+(result.exactDuplicateRules||[]).length+' مورد<br><b>گروه‌های Declaration مشترک:</b> '+result.duplicates.length+' گروه<br><b>جفت selectorهای دارای هم‌پوشانی:</b> '+result.conflicts.length+' جفت<br><b>کاندیداهای تعارض در context یکسان:</b> '+(result.cascadeCandidates||[]).length+' جفت<br><b>موارد حل‌نشده:</b> '+(result.unresolvedOverlaps||[]).length+' جفت<div class="small">گروه‌های Declaration مشترک تعارض نیستند. کاندیداها فقط در context و شرط‌های قابل ارزیابی یکسان‌اند؛ برنده نهایی Cascade محاسبه نمی‌شود. شرط‌های غیرفعال از هم‌زمانی فعلی کنار گذاشته می‌شوند. CSS محیط آزمایش حذف‌شده: '+(result.testHarnessExcludedRules||0)+' قانون.</div></div>'+(exactHtml||'<div class="item">قانون کاملاً تکراری پیدا نشد.</div>')+(duplicateHtml||'<div class="item">Declaration مشترکی در قوانین منطبق پیدا نشد.</div>')+(conflictHtml||'<div class="item">هم‌پوشانی مقداری روی عنصر مشترک پیدا نشد.</div>');
}
let busy=false,rerunRequested=false;
function analyzerExpression(extraSheets,extraScripts){return "(function(){const analyzeAriaCleanup="+analyzeAriaCleanup.toString()+";const analyzeCssFactoring="+analyzeCssFactoring.toString()+";const CSS_ANALYSIS_MODEL="+CSS_ANALYSIS_MODEL.toString()+";const CSS_FACTORIZATION_PARSER="+CSS_FACTORIZATION_PARSER.toString()+";const CSS_SELECTOR_METADATA="+CSS_SELECTOR_METADATA.toString()+";const CSS_SELECTOR_LIST_SPLITTER="+CSS_SELECTOR_LIST_SPLITTER.toString()+";const CSS_CONDITION_EVALUATOR="+CSS_CONDITION_EVALUATOR.toString()+";const CSS_SELECTOR_COVERAGE_KIND="+CSS_SELECTOR_COVERAGE_KIND.toString()+";return ("+pageAnalyzer.toString()+")("+JSON.stringify(extraSheets||[])+","+JSON.stringify(extraScripts||[])+");})()";}
function run(){
 if(busy){rerunRequested=true;return;}
 busy=true;analyzeButton.disabled=true;status.textContent="در حال تحلیل CSS و بررسی selectorها…";
 let finished=false;
 const finish=(result,message)=>{
  if(finished)return;
  finished=true;
  try{
   if(result&&typeof result==="object")render(result);
   if(message)status.textContent+=(result?"\n":"")+message;
  }catch(error){status.textContent="نمایش نتیجه تحلیل با خطا مواجه شد: "+(error?.message||String(error));}
  finally{busy=false;analyzeButton.disabled=false;if(rerunRequested){rerunRequested=false;setTimeout(run,0);}}
 };
 try{
  const expr=analyzerExpression([],[]);
  const timeout=setTimeout(()=>finish(null,"زمان انتظار تحلیل تمام شد؛ صفحه را تازه‌سازی و دوباره امتحان کنید."),45000);
  const complete=(result,message)=>{clearTimeout(timeout);finish(result,message);};
  chrome.devtools.inspectedWindow.eval(expr,{useContentScriptContext:false},(result,exceptionInfo)=>{
   try{
    if(exceptionInfo?.isException===true||result?.error){complete(null,exceptionInfo?.description||exceptionInfo?.value||result?.error||"اجرای تحلیل در صفحه با خطا متوقف شد.");return;}
    if(!result||typeof result!=="object"){complete(null,"پاسخی از صفحه دریافت نشد. صفحه را تازه‌سازی کنید و دوباره عنصر را انتخاب کنید.");return;}
    const cssUrls=Array.isArray(result.inaccessible)?result.inaccessible:[],scriptUrls=Array.isArray(result.scriptUrls)?result.scriptUrls:[],urls=[...new Set([...cssUrls,...scriptUrls])];
    if(!urls.length){complete(result);return;}
    chrome.runtime.sendMessage({type:"FETCH_RESOURCES",urls},fetched=>{
     try{
      if(chrome.runtime.lastError){complete(result,"دریافت فایل‌های خارجی ناموفق بود: "+chrome.runtime.lastError.message);return;}
      const resources=Array.isArray(fetched)?fetched:[],cssResources=resources.filter(item=>item&&cssUrls.includes(item.url)),scriptResources=resources.filter(item=>item&&scriptUrls.includes(item.url));
      const expr2=analyzerExpression(cssResources,scriptResources);
      chrome.devtools.inspectedWindow.eval(expr2,{useContentScriptContext:false},(finalResult,secondException)=>{
       if(secondException?.isException===true){complete(result,"تکمیل تحلیل فایل‌های خارجی ناموفق بود: "+(secondException.description||secondException.value||"خطای نامشخص"));return;}
       complete(finalResult&&typeof finalResult==="object"?finalResult:result);
      });
     }catch(error){complete(result,"تکمیل منابع خارجی با خطا مواجه شد: "+(error?.message||String(error)));}
    });
   }catch(error){complete(null,"اجرای تحلیل با خطا مواجه شد: "+(error?.message||String(error)));}
  });
 }catch(error){finish(null,"شروع تحلیل ناموفق بود: "+(error?.message||String(error)));}
}
analyzeButton.addEventListener("click",run);
chrome.runtime.onMessage.addListener(message=>{if(message?.type==="CSS_USED_SELECTION_CHANGED")run();});
run();
copyButton.addEventListener("click",async()=>{try{await navigator.clipboard.writeText(output.value);status.textContent+="\nCSS کپی شد.";}catch(_){output.focus();output.select();document.execCommand("copy");status.textContent+="\nCSS کپی شد."; }});
downloadButton.addEventListener("click",()=>{const blob=new Blob([output.value],{type:"text/css;charset=utf-8"}),url=URL.createObjectURL(blob),a=document.createElement("a");a.href=url;a.download="used.css";a.click();URL.revokeObjectURL(url);});


let lastCodeAudit=null;
const PROJECT_PROFILE=window.PROJECT_STANDARDS||null;
const standardsProfileStatus=$("standardsProfileStatus");
if(standardsProfileStatus&&PROJECT_PROFILE)standardsProfileStatus.textContent=PROJECT_PROFILE.label+" — نسخه "+PROJECT_PROFILE.version;

function analyzeAriaCleanup(doc,script,css,add){
 const suggestions=[];
 const nodeIndexes=new Map(Array.from(doc.querySelectorAll("*")).map((node,index)=>[node,index]));
 const norm=value=>(value||"").replace(/\s+/g," ").trim().toLowerCase();
 const referenced=attr=>new RegExp("\\[\\s*"+attr+"(?:\\s*[~|^$*]?=|\\s*\\])","i").test(css)||new RegExp("(?:getAttribute|hasAttribute|removeAttribute|setAttribute)\\s*\\(\\s*['\"]"+attr+"['\"]","i").test(script)||new RegExp("['\"]\\[\\s*"+attr+"(?:\\s*\\]|\\s*[~|^$*]?=)","i").test(script);
 const push=(node,attribute,action,reason,confidence="review")=>{
  const item={nodeIndex:nodeIndexes.get(node),tag:String(node?.tagName||"").toLowerCase(),id:node.id||"",className:node.className&&typeof node.className==="string"?node.className:"",attribute,value:node.getAttribute(attribute),action,reason,confidence};
  suggestions.push(item);
  add(confidence==="safe"?"review":"warning","HTML / دسترس‌پذیری",item.tag+(item.id?"#"+item.id:"")+(item.className?"."+String(item.className).trim().split(/\s+/).join("."):"")+" — "+reason,"aria-cleanup-"+attribute);
 };
 for(const node of Array.from(doc.querySelectorAll("[aria-label]"))){
  const value=node.getAttribute("aria-label")||"",textContent=norm(node.textContent),tag=String(node?.tagName||"").toLowerCase();
  if(referenced("aria-label"))continue;
  if(node.getAttribute("aria-hidden")==="true"){
   push(node,"aria-label","حذف aria-label","عنصر از قبل با aria-hidden از درخت دسترس‌پذیری پنهان شده و این نام برای کاربر صفحه‌خوان قابل استفاده نیست.","safe");
   continue;
  }
  if(textContent&&norm(value)===textContent){
   push(node,"aria-label","حذف aria-label","نام دسترس‌پذیر با متن قابل مشاهده عنصر یکسان است؛ متن خود عنصر نام آن را تأمین می‌کند.","safe");
  }else if(!textContent&&["button","a","input"].includes(tag)&&!node.getAttribute("aria-labelledby")){
   add("review","HTML / دسترس‌پذیری","aria-label روی "+tag+" بدون متن قابل مشاهده وجود دارد و احتمالاً ضروری است؛ حذف نشود.","aria-label-required");
  }else if(textContent&&norm(value)!==textContent){
   push(node,"aria-label","بازبینی دستی","aria-label با متن قابل مشاهده متفاوت است و ممکن است توضیح دسترس‌پذیر مهمی باشد؛ خودکار حذف نشود.","review");
  }
 }
 for(const node of Array.from(doc.querySelectorAll("[aria-hidden]"))){
  const value=node.getAttribute("aria-hidden"),tag=String(node?.tagName||"").toLowerCase();
  if(value==="false"&&!referenced("aria-hidden")){
   push(node,"aria-hidden","حذف aria-hidden","aria-hidden=false مقدار پیش‌فرض است و نیازی به نگهداری ندارد.","safe");
   continue;
  }
  if(value!=="true"||referenced("aria-hidden"))continue;
  const focusable=node.matches("a[href],button,input,select,textarea,[tabindex]:not([tabindex='-1'])")||node.querySelector("a[href],button,input,select,textarea,[tabindex]:not([tabindex='-1'])");
  const visibleText=norm(node.textContent);
  if(focusable)push(node,"aria-hidden","حذف یا اصلاح aria-hidden","عنصر یا فرزند آن قابل فوکوس است اما از صفحه‌خوان پنهان شده؛ حذف ویژگی یا اصلاح ساختار لازم است.","review");
  else if(visibleText&&tag!=="svg")push(node,"aria-hidden","بازبینی حذف aria-hidden","محتوای متنی قابل مشاهده از صفحه‌خوان پنهان شده؛ اگر متن تزئینی نیست aria-hidden را حذف کن.","review");
  else if(tag==="svg"||node.matches("i,[class*='icon'],[class*='decor']"))add("review","HTML / دسترس‌پذیری","aria-hidden=true روی عنصر تزئینی "+tag+" احتمالاً درست است؛ آن را فقط برای کم‌کردن تعداد ویژگی‌ها حذف نکن.","aria-hidden-decorative");
 }
 for(const node of Array.from(doc.querySelectorAll("[aria-modal]"))){
  const value=node.getAttribute("aria-modal"),tag=String(node?.tagName||"").toLowerCase();
  if(value==="false"&&!referenced("aria-modal"))push(node,"aria-modal","حذف aria-modal","aria-modal=false حالت پیش‌فرض است و معمولاً اضافه محسوب می‌شود.","safe");
  else if(value==="true"&&tag==="dialog"&&/\bshowModal\s*\(/.test(script)&&!referenced("aria-modal"))push(node,"aria-modal","حذف aria-modal","عنصر dialog با showModal() به‌صورت native modal می‌شود و مرورگر نقش modal را فراهم می‌کند.","safe");
  else if(value==="true"&&tag!=="dialog")add("review","HTML / دسترس‌پذیری","aria-modal=true روی عنصر سفارشی وجود دارد؛ فقط اگر واقعاً مودال فعال و پس‌زمینه غیرفعال است نگه دار.","aria-modal-check");
 }
 const nativeRoles={button:["button"],a:["link"],nav:["navigation"],main:["main"],article:["article"],dialog:["dialog"],img:["img"],ul:["list"],ol:["list"],li:["listitem"],table:["table"],tr:["row"],td:["cell"],textarea:["textbox"],progress:["progressbar"],meter:["meter"],hr:["separator"]};
 for(const node of Array.from(doc.querySelectorAll("[role]"))){
  const role=norm(node.getAttribute("role")).split(/\s+/)[0],tag=String(node?.tagName||"").toLowerCase();
  if(referenced("role"))continue;
  let native=(nativeRoles[tag]||[]).includes(role)&&!(tag==="a"&&!node.hasAttribute("href"));
  if(tag==="th")native=role===(node.getAttribute("scope")==="row"?"rowheader":"columnheader");
  if(tag==="select")native=role===((node.hasAttribute("multiple")||Number(node.getAttribute("size")||"1")>1)?"listbox":"combobox");
  if(tag==="header")native=role==="banner"&&!node.closest("article,aside,main,nav,section");
  if(tag==="footer")native=role==="contentinfo"&&!node.closest("article,aside,main,nav,section");
  if(native)push(node,"role","حذف role","تگ "+tag+" به‌صورت native همین نقش "+role+" را دارد؛ role تکراری است.","safe");
  else if(role==="generic"&&["div","span"].includes(tag))push(node,"role","حذف role","نقش generic پیش‌فرض div/span است و نیازی به نوشتن آن نیست.","safe");
 }
 return suggestions;
}
function analyzeCssFactoring(source,add,destination,doc,sourceCount){
 const clean=source;
 if((sourceCount||0)>1||/@[a-z-]+\b/i.test(clean)){add("review","CSS / یکپارچه‌سازی","پیشنهاد گروه‌بندی خودکار تولید نشد؛ چند منبع CSS یا شرایط تو در تو وجود دارد و باید مرز منبع و Cascade حفظ شود.","css-factor-context-guard",destination);return [];}
 const rules=CSS_FACTORIZATION_PARSER(clean);
 const specificity=selector=>{
  const noStrings=selector.replace(/(['"]).*?\1/g,"");
  const ids=(noStrings.match(/#[\w-]+/g)||[]).length;
  const classes=(noStrings.match(/\.[\w-]+|\[[^\]]+\]|:(?!:)[\w-]+(?:\([^)]*\))?/g)||[]).length;
  const elements=(noStrings.replace(/::[\w-]+/g,"").match(/(?:^|[\s>+~,(])(?:[a-z][\w-]*|\*)/gi)||[]).filter(x=>x.trim()!=="*").length;
  return [ids,classes,elements];
 };
 const groups=[];
 let i=0;
 while(i<rules.length){
  let j=i+1,base=specificity(rules[i].selector);
  while(j<rules.length&&JSON.stringify(specificity(rules[j].selector))===JSON.stringify(base))j++;
  if(j-i>=2){
   const candidateRules=rules.slice(i,j),simpleSelectorSet=candidateRules.every(rule=>/^(?:[a-zA-Z][\w-]*|\.[_a-zA-Z][\w-]*)$/.test(rule.selector.trim()));if(!simpleSelectorSet){i=j;continue;}
   const signatures=candidateRules.map(rule=>JSON.stringify(rule.declarations.map(d=>[d.property,d.value,d.important]).sort((a,b)=>JSON.stringify(a).localeCompare(JSON.stringify(b)))));
   const identicalBlocks=new Set(signatures).size===1&&new Set(candidateRules.map(rule=>rule.selector)).size===candidateRules.length;
   if(identicalBlocks){
    const selectors=candidateRules.map(rule=>rule.selector),declarations=candidateRules[0].declarations;
    const declarationText=declarations.map(d=>"  "+d.property+": "+d.value+(d.important?" !important":"")+";").join("\n");
    const group={selectors,commonDeclarations:declarations,remaining:[],specificity:base,proposedCss:selectors.join(",\n")+" {\n"+declarationText+"\n}",ruleCount:j-i,confidence:"high",safe:true,kind:"identical-full-declaration-blocks"};
    groups.push(group);
    add("good","CSS / یکپارچه‌سازی",""+(j-i)+" قانون متوالی با بلوک Declaration کاملاً یکسان و Specificity برابر پیدا شد؛ ادغام selectorها بدون جابه‌جایی ترتیب قوانین، گزینه‌ای کم‌ریسک است.","css-identical-block-group",destination);
    i=j;continue;
   }
   const matchedSets=candidateRules.map(rule=>{try{return doc?Array.from(doc.querySelectorAll(rule.selector)):null;}catch(_){return null;}});
   const disjoint=!!doc&&matchedSets.every((nodes,index)=>nodes&&nodes.length>0&&matchedSets.slice(0,index).every(previous=>!nodes.some(node=>previous.includes(node))));
   if(!disjoint){i=j;continue;}
   const common=rules[i].declarations.filter(d=>rules.slice(i+1,j).every(rule=>rule.declarations.some(x=>x.property===d.property&&x.value===d.value&&x.important===d.important)));
   if(common.length){
    const segment=rules.slice(i,j);
    const residuals=segment.map(rule=>rule.declarations.filter(d=>!common.some(c=>c.property===d.property&&c.value===d.value&&c.important===d.important)));
    const selectors=rules.slice(i,j).map(rule=>rule.selector);
    const commonText=common.map(d=>"  "+d.property+": "+d.value+(d.important?" !important":"")+";").join("\n");
    const proposed=[selectors.join(",\n")+" {\n"+commonText+"\n}"];
    for(const rule of rules.slice(i,j)){
     const remaining=rule.declarations.filter(d=>!common.some(c=>c.property===d.property&&c.value===d.value&&c.important===d.important));
     if(remaining.length)proposed.push(rule.selector+" {\n"+remaining.map(d=>"  "+d.property+": "+d.value+(d.important?" !important":"")+";").join("\n")+"\n}");
    }
    const group={selectors,commonDeclarations:common,remaining:rules.slice(i,j).map(rule=>({selector:rule.selector,declarations:rule.declarations.filter(d=>!common.some(c=>c.property===d.property&&c.value===d.value&&c.important===d.important))})),specificity:base,proposedCss:proposed.join("\n\n"),ruleCount:j-i,confidence:"review"};

    const simple=segment.map((rule,index)=>{
     const match=rule.selector.trim().match(/^\.([_a-zA-Z][\w-]*)$/);
     if(!match||!doc)return null;
     const nodes=Array.from(doc.querySelectorAll("."+CSS.escape(match[1])));
     return nodes.length?{className:match[1],nodes}:null;
    });
    if(simple.every(Boolean)){
     const nodes=simple.flatMap(item=>item.nodes),tags=new Set(nodes.map(node=>String(node?.tagName||"").toLowerCase()));
     const shared=[...nodes[0].classList].filter(cls=>nodes.every(node=>node.classList.contains(cls))&&!simple.some(item=>item.className===cls));
     const propertySet=new Set(residuals.flat().map(d=>d.property));
     if(tags.size===1&&shared.length&&propertySet.size===1&&residuals.every(list=>list.length===1)){
      const property=[...propertySet][0],values=residuals.map(list=>list[0].value),priorities=residuals.map(list=>!!list[0].important);
      if(new Set(values).size===values.length&&new Set(priorities).size===1){
       const baseClass=shared[0];
       const rows=simple.map((item,index)=>{
        const value=values[index],number=(value.match(/[0-9]+(?:\.[0-9]+)?/)||[])[0],modifier="with"+(number?number.replace(".","-")+(value.match(/[a-z%]+$/i)?.[0]||"").replace(/^px$/i,""):value.replace(/[^a-z0-9]+/gi,""));
        return{oldClass:item.className,modifier,value,selector:"."+baseClass+"."+modifier,nodes:item.nodes.map(node=>({tag:String(node?.tagName||"").toLowerCase(),oldClass:node.className,newClass:node.className.split(/\s+/).filter(cls=>cls!==item.className).concat(modifier).join(" ")}))};
       });
       group.modifierProposal={baseClass,property,rows,proposedCss:"."+baseClass+" {\n"+common.map(d=>"  "+d.property+": "+d.value+(d.important?" !important":"")+";").join("\n")+"\n}\n\n"+rows.map(row=>row.selector+" {\n  "+property+": "+row.value+(priorities[0]?" !important":"")+";\n}").join("\n\n")};
      }
     }
    }

    groups.push(group);
    add("review","CSS / یکپارچه‌سازی","بین "+(j-i)+" قانون متوالی، "+common.length+" ویژگی مشترک پیدا شد. می‌توان آن‌ها را در یک selector گروهی قرار داد و فقط تفاوت‌ها را جدا نگه داشت؛ ترتیب cascade و media query را قبل از اعمال کنترل کن.","css-common-declaration-factor",destination);
   }
  }
  i=j;
 }
 return groups;
}

function auditNewCode(){
 const html=$("newHtml")?.value||"",css=$("newCss")?.value||"",rtlCss=$("newRtlCss")?.value||"",script=$("newJs")?.value||"",findings=[];
 const profile=PROJECT_PROFILE;
 const add=(level,area,message,rule,destination)=>findings.push({level,area,message,rule:rule||"",destination:destination||""});
 if(!profile)add("error","پروفایل","فایل standards.js بارگذاری نشده است؛ بررسی بر اساس استاندارد مرجع انجام نمی‌شود.","profile-missing");
 const doc=new DOMParser().parseFromString(html,"text/html"),classNodes=new Map();
 const allNodes=Array.from(doc.querySelectorAll("*"));
 const ariaCleanup=analyzeAriaCleanup(doc,script,css+"\n"+rtlCss,add);
 const cleanupDoc=new DOMParser().parseFromString(html,"text/html"),cleanupNodes=Array.from(cleanupDoc.querySelectorAll("*"));
 for(const item of ariaCleanup)if(item.confidence==="safe"&&cleanupNodes[item.nodeIndex])cleanupNodes[item.nodeIndex].removeAttribute(item.attribute);
 const htmlCleanupProposal=/<html\b/i.test(html)?((/^\s*<!doctype/i.test(html)?"<!doctype html>\n":"")+cleanupDoc.documentElement.outerHTML):cleanupDoc.body.innerHTML;
 const fullDocument=/<html\b/i.test(html);
 if(fullDocument){
  if(!/<html[^>]*\blang\s*=\s*["'][^"']+["']/i.test(html))add("warning","HTML","ویژگی lang معتبر برای سند HTML تعیین نشده است.","html-lang");
  if(!/<html[^>]*\bdir\s*=\s*["'](?:rtl|ltr)["']/i.test(html))add("warning","HTML","جهت سند باید با dir=rtl یا dir=ltr صریح باشد.","html-dir");
  if(!/<meta[^>]+name=["']viewport["'][^>]+content=["'][^"']*width=device-width/i.test(html))add("warning","HTML","meta viewport با width=device-width پیدا نشد.","html-viewport");
  const h1Count=doc.querySelectorAll("h1").length;if(h1Count!==1)add("review","HTML","در سند کامل باید یک H1 اصلی وجود داشته باشد؛ تعداد فعلی: "+h1Count,"html-h1-count");
 }
 for(const button of Array.from(doc.querySelectorAll("button"))){
  if(button.closest("form")&&!button.hasAttribute("type"))add("warning","HTML","button داخل form باید type صریح داشته باشد.","html-button-type");
  if(!button.textContent.trim()&&!button.getAttribute("aria-label")&&!button.getAttribute("aria-labelledby"))add("warning","HTML","دکمه بدون نام قابل دسترس پیدا شد.","html-button-name");
 }
 for(const link of Array.from(doc.querySelectorAll("a"))){
  const href=link.getAttribute("href")||"";
  if(!href.trim()||/^javascript:/i.test(href))add("warning","HTML","لینک خالی یا javascript: پیدا شد.","html-invalid-link");
  if(link.getAttribute("target")==="_blank"&&!/\bnoopener\b/i.test(link.getAttribute("rel")||""))add("warning","HTML","لینک target=_blank باید rel=noopener داشته باشد؛ noreferrer نیز افزوده شود.","html-blank-rel");
 }
 for(const image of Array.from(doc.querySelectorAll("img")))if(!image.hasAttribute("alt"))add("warning","HTML","تصویر بدون ویژگی alt پیدا شد.","html-image-alt");
 for(const node of allNodes){const tab=node.getAttribute("tabindex");if(tab!==null&&Number(tab)>0)add("warning","HTML","tabindex مثبت مجاز نیست؛ ترتیب طبیعی DOM را حفظ کن.","html-positive-tabindex");}
 for(const control of Array.from(doc.querySelectorAll("input,select,textarea"))){
  const id=control.id,hasLabel=(id&&doc.querySelector('label[for="'+CSS.escape(id)+'"]'))||control.closest("label")||control.getAttribute("aria-label")||control.getAttribute("aria-labelledby");
  if(!hasLabel)add("warning","HTML","کنترل فرم بدون label یا نام دسترس‌پذیر پیدا شد.","html-form-label");
 }
 for(const node of Array.from(doc.querySelectorAll("[aria-labelledby],[aria-describedby],[aria-controls]"))){
  for(const attr of ["aria-labelledby","aria-describedby","aria-controls"]){const value=node.getAttribute(attr);if(!value)continue;for(const id of value.trim().split(/\s+/))if(!doc.getElementById(id))add("warning","HTML",attr+" به شناسه ناموجود ارجاع می‌دهد: "+id,"html-invalid-idref");}
 }
 for(const hidden of Array.from(doc.querySelectorAll('[aria-hidden="true"]')))if(hidden.querySelector("a[href],button,input,select,textarea,[tabindex]:not([tabindex='-1'])"))add("warning","HTML","aria-hidden=true شامل کنترل فوکوس‌پذیر است.","html-aria-hidden-focus");
 for(const node of allNodes){
  const tag=String(node?.tagName||"").toLowerCase(),classes=Array.from(node.classList||[]);
  for(const cls of classes){if(!classNodes.has(cls))classNodes.set(cls,[]);classNodes.get(cls).push(node);}
  if((tag==="body"||tag==="main")&&classes.some(cls=>/(?:^|[-_])(home|product|elem|about|contact|page)(?:$|[-_])/i.test(cls)))add("warning","HTML","کلاس نام صفحه روی "+tag+" آمده است؛ بدنه و main باید عمومی بمانند.","html-root-page-class");
  if(node.hasAttribute("style"))add("warning","HTML","استایل inline روی "+tag+" پیدا شد؛ در صورت امکان به کلاس و CSS مشترک منتقل شود.","html-inline-style","theme/style.css");
  if(tag==="section"&&node.classList.contains("section"))add("review","HTML","section.section احتمالاً کلاس زائد دارد؛ اگر نقش مستقلی ندارد از خود تگ section استفاده کن.","html-redundant-section");
  if(tag==="iframe")add("warning","HTML","iframe برخلاف استاندارد فعلی پروژه است؛ فقط با استثنای مستند نگه داشته شود.","html-iframe");
  for(const cls of classes){
   if(/^(?:c\d+|p\d+|b\d+|s\d+)-|-[a-z]\d+$|^(?:temp|test|tmp)-/i.test(cls))add("warning","HTML","نام کلاس موقت یا شماره‌دار است: ."+cls,"html-temporary-class");
   
  }
  if(tag==="section"&&node.id){
   const id=node.id,anchor=Array.from(doc.querySelectorAll("a[href]")).some(a=>a.getAttribute("href")==="#"+id),scriptUse=script.includes(id);
   if(!anchor&&!scriptUse)add("review","HTML","شناسه section#"+id+" در لینک یا JavaScript واردشده استفاده نشده؛ طبق قاعده، id فقط برای ارجاع یا رفتار واقعی لازم است.","html-unused-section-id");
  }
 }
 for(const [cls,nodes] of classNodes){
  if(nodes.every(node=>String(node?.tagName||"").toLowerCase()===cls)&&!script.includes("."+cls)&&!script.includes("'"+cls+"'")&&!script.includes('"'+cls+'"'))add("review","HTML/CSS","کلاس ."+cls+" روی تگ هم‌نام خودش استفاده شده؛ بررسی کن آیا می‌توان کلاس را حذف و selector را به "+cls+" تبدیل کرد.","html-class-same-as-tag");
 }
 for(const row of Array.from(doc.querySelectorAll("tr"))){
  const cells=Array.from(row.children).filter(node=>String(node?.tagName||"").toLowerCase()==="td");
  if(cells.length<2)continue;
  const shared=[...new Set(cells.flatMap(node=>Array.from(node.classList||[])))].filter(cls=>cells.every(node=>node.classList.contains(cls)));
  for(const cls of shared)add("review","HTML/CSS","کلاس ."+cls+" روی تمام tdهای مستقیم یک tr تکرار شده؛ در صورت یکسان بودن رفتار همه ردیف‌ها، selector والد مانند tr.test td را جایگزین کن.","html-repeated-child-class");
 }
 const rtlSelector=/(?:html\s*\[\s*lang\s*[*^$|~]?\s*=\s*["']?(?:fa|ar)|\[\s*lang\s*[*^$|~]?\s*=\s*["']?(?:fa|ar)|\[\s*dir\s*=\s*["']?rtl|:dir\(\s*rtl)/i;
 const rtlDeclaration=/(?:^|[;{])\s*(?:direction\s*:\s*rtl|unicode-bidi\s*:|text-align\s*:\s*right\b)/i;
 const physical=/(?:^|[;{])\s*(?:margin|padding|border)-(?:left|right)\s*:|(?:^|[;{])\s*(?:left|right)\s*:/im;
 const checkCss=(source,area,destination)=>{
  if(!source)return;
  if(/:scope\b|@scope\b/i.test(source))add("error",area,":scope و @scope در استاندارد پروژه مجاز نیستند.","css-scope",destination);
  if(/letter-spacing\s*:/i.test(source))add("error",area,"letter-spacing در استاندارد پروژه ممنوع است.","css-letter-spacing",destination);
  if(/!important\b/i.test(source))add("review",area,"!important پیدا شد؛ فقط در ضرورت واقعی و پس از بررسی cascade استفاده شود.","css-important",destination);
  if(physical.test(source))add("review",area,"ویژگی‌های جهت‌دار left/right پیدا شد؛ تا جای ممکن از margin-inline، padding-inline، inset-inline و text-align:start استفاده کن.","css-physical-direction",destination);
  if(/\b(?:gold|goldenrod)\b|#(?:ffd700|d4af37|c9a227)\b/i.test(source))add("review",area,"رنگ زرد/طلایی در کد پیدا شد؛ با پالت آبی، خنثی و رنگ‌های تأییدشده جایگزین شود.","css-gold-color",destination);
  if(/(?:linear|radial)-gradient\s*\([^)]*(?:#000(?:000)?\b|black|rgba?\(\s*0\s*,\s*0\s*,\s*0)/i.test(source))add("review",area,"گرادیان تیره/سیاه پیدا شد؛ طبق جهت بصری پروژه از overlay ساده و کنترل‌شده استفاده کن.","css-black-gradient",destination);
  for(const m of source.matchAll(/\.([_a-zA-Z][\w-]*)/g)){
   if(/^(?:c\d+|p\d+|b\d+|s\d+)-|-[a-z]\d+$|^(?:temp|test|tmp)-/i.test(m[1]))add("warning",area,"selector دارای کلاس موقت/شماره‌دار است: ."+m[1],"css-temporary-class",destination);
   
  }
  const tokenValues=profile?.referenceTokens?.customPropertyValues||{};
  for(const [name,value] of Object.entries(tokenValues)){
   const escapedName=name.replace(/-/g,"\\-");
   const definition=new RegExp(escapedName+"\\s*:\\s*"+value.replace(/[#]/g,"\\#"),"i");
   const withoutDefinition=source.replace(definition,"");
   if(withoutDefinition.toLowerCase().includes(String(value).toLowerCase())&&!source.includes("var("+name+")"))add("review",area,"رنگ "+value+" از قبل در توکن "+name+" موجود است؛ به‌جای مقدار تکراری از var("+name+") استفاده کن.","css-existing-color-token",destination);
  }
  const vars=[...source.matchAll(/(--[\w-]+)\s*:/g)].map(m=>m[1]),seen=new Set();
  for(const name of vars){if(seen.has(name))add("review",area,"متغیر CSS "+name+" بیش از یک بار تعریف شده؛ تعریف مرکزی موجود را بررسی کن.","css-duplicate-variable",destination);seen.add(name);}
 };
 checkCss(css,"CSS عمومی","theme/style.css");
 checkCss(rtlCss,"CSS مخصوص RTL","theme/rtl.css");
 const cssRefactors=[...analyzeCssFactoring(css,add,"theme/style.css",doc),...analyzeCssFactoring(rtlCss,add,"theme/rtl.css",doc)];
 if(rtlSelector.test(css)||rtlDeclaration.test(css))add("error","تفکیک CSS","قواعد مختص RTL داخل کادر CSS عمومی قرار گرفته‌اند؛ آن‌ها را فقط در کادر RTL و فایل theme/rtl.css نگه دار. این کد نباید به style.css منتقل شود.","rtl-in-shared-css","theme/rtl.css");
 if(rtlCss){
  const blocks=[...rtlCss.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map(m=>m[1].trim()).filter(sel=>sel&&!sel.startsWith("@"));
  const generic=blocks.filter(sel=>!rtlSelector.test(sel)&&!/(?:^|[;{])\s*(?:direction\s*:\s*rtl|unicode-bidi\s*:)/i.test(sel));
  if(generic.length)add("review","تفکیک CSS","در فایل RTL، "+generic.length+" selector بدون محدوده صریح fa/ar یا dir=rtl دیده شد. چون rtl.css فقط برای زبان راست‌به‌چپ بارگذاری می‌شود ممکن است عمدی باشد؛ اما مطمئن شو این قواعد عمومی نیستند و باید در style.css قرار بگیرند.","rtl-generic-selectors","theme/rtl.css");
  if(/:scope\b|@scope\b/i.test(rtlCss))add("error","CSS مخصوص RTL","قواعد :scope و @scope در RTL نیز ممنوع‌اند.","css-scope","theme/rtl.css");
 }
 if(/(?:animation|transition)\s*:/i.test(css)&&!/@media\s*\(\s*prefers-reduced-motion\s*:\s*reduce\s*\)/i.test(css))add("review","CSS","حرکت یا transition تعریف شده اما prefers-reduced-motion: reduce پیدا نشد.","css-reduced-motion","theme/style.css");
 if(/(?:button|a\[|input|select|textarea)/i.test(html)&&!/:focus-visible/i.test(css))add("review","CSS","کنترل تعاملی در HTML وجود دارد اما استایل focus-visible در CSS ورودی دیده نشد.","css-focus-visible","theme/style.css");
 const fontFaces=[...css.matchAll(/@font-face\s*\{([^}]*)\}/gi)];
 for(const face of fontFaces){const family=(face[1].match(/font-family\s*:\s*([^;]+)/i)||[])[1]||"";if(!/Dana/i.test(family))add("review","CSS عمومی","@font-face برای خانواده‌ای غیر از Dana پیدا شد؛ پیش از افزودن فونت جدید، دارایی مرجع را بررسی کن.","css-new-font-face","theme/style.css");}
 if(/@font-face\s*\{/i.test(rtlCss))add("warning","CSS مخصوص RTL","تعریف @font-face در rtl.css دیده شد؛ فونت‌های مشترک Dana در style.css نگهداری شوند و در RTL فقط ارجاع فونت لازم باشد.","rtl-font-face","theme/style.css");
 if(/(?:font-family\s*:\s*[^;]*(?:Yekan|Vazir|Tahoma)[^;]*;)/i.test(css))add("review","CSS عمومی","فونتی غیر از خانواده مرجع Dana در CSS عمومی پیدا شد؛ بررسی کن که override ناخواسته نباشد.","css-font-family","theme/style.css");
 
 if(/classList\.(?:add|remove|toggle)\s*\([^)]*(?:c\d+|p\d+|b\d+|s\d+)-[\w-]*/i.test(script))add("warning","JavaScript","کلاس شماره‌دار/موقت در classList استفاده شده است.","js-temporary-class");
 if(/addEventListener\s*\(/g.test(script)&&!/(?:dataset|WeakSet|initialized|__init|data-ui)/i.test(script))add("review","JavaScript","listener اضافه شده؛ اجرای دوباره، وجود markup و جلوگیری از ثبت چندباره listener را بررسی کن.","js-idempotency");
 if(/(?:style\s*\.\s*(?:left|right|marginLeft|marginRight|paddingLeft|paddingRight)\s*=|setAttribute\s*\(\s*["']style["'])/i.test(script))add("review","JavaScript","JavaScript در حال تولید استایل inline یا ویژگی فیزیکی چپ/راست است؛ تا جای ممکن از کلاس و ویژگی‌های منطقی CSS استفاده کن.","js-inline-style");
 const result={
  checkedAt:new Date().toISOString(),
  profile:{id:profile?.id||"missing",version:profile?.version||"unknown",label:profile?.label||"پروفایل بارگذاری نشد"},
  destinations:{html:"HTML صفحه",sharedCss:"theme/style.css",rtlCss:"theme/rtl.css",javascript:"theme/script.js"},
  counts:{html:html.length,sharedCss:css.length,rtlCss:rtlCss.length,javascript:script.length,findings:findings.length},
  findings,
  ariaCleanup,
  htmlCleanupProposal,
  cssRefactors,
  policy:{rtlCssMustRemainSeparate:true,rtlRulesFoundInSharedCss:rtlSelector.test(css)||rtlDeclaration.test(css),automaticRewrite:false}
 };
 lastCodeAudit=result;
 if(reportButton)reportButton.disabled=false;
 const target=$("codeAuditResult");
 const severity={error:"خطا",warning:"هشدار",review:"بازبینی"};
 target.innerHTML=
  '<div class="item"><b>پروفایل: '+esc(result.profile.label)+' — '+esc(result.profile.version)+'</b><br>'+
  'HTML: '+html.length+' | CSS عمومی: '+css.length+' | CSS RTL: '+rtlCss.length+' | JavaScript: '+script.length+
  '<br>موارد: '+findings.length+'</div>'+
  '<div class="item"><b>مسیر خروجی‌ها</b><div class="small">CSS عمومی ← theme/style.css<br>CSS راست‌به‌چپ ← theme/rtl.css<br>JavaScript ← theme/script.js</div></div>'+
  (ariaCleanup.length?'<div class="item"><b>پیشنهادهای ویژگی‌های ARIA ('+ariaCleanup.length+')</b>'+ariaCleanup.map(x=>'<div class="small">'+esc(x.tag+(x.id?'#'+x.id:'')+' — '+x.attribute+': '+x.action+' — '+x.reason)+'</div>').join('')+'</div>':'')+
  (ariaCleanup.some(x=>x.confidence==="safe")?'<div class="item"><b>HTML پیشنهادی با حذف ویژگی‌های زائد</b><pre class="codebox">'+esc(htmlCleanupProposal)+'</pre></div>':'')+
  (cssRefactors.length?'<div class="item"><b>پیشنهاد یکپارچه‌سازی CSS ('+cssRefactors.length+')</b>'+cssRefactors.map(x=>'<pre class="small">'+esc(x.proposedCss)+'</pre>'+(x.modifierProposal?'<div class="small">پیشنهاد modifier برای کلاس پایه '+esc(x.modifierProposal.baseClass)+': '+x.modifierProposal.rows.map(row=>esc(row.oldClass+' → '+row.modifier)).join('، ')+'</div><pre class="small">'+esc(x.modifierProposal.proposedCss)+'</pre>':'')).join('')+'</div>':'')+
  (findings.map(f=>'<div class="item"><b>'+esc(severity[f.level]||f.level)+' — '+esc(f.area)+'</b><div class="small">'+esc(f.message)+'</div><div class="small">قاعده: '+esc(f.rule)+' | مقصد: '+esc(f.destination||"—")+'</div></div>').join("")||
  '<div class="item">موردی از قواعد فعال پروفایل پیدا نشد.</div>')+
  '<div class="small">این بررسی ایستا است. کد RTL هرگز در CSS عمومی ادغام نمی‌شود؛ ابزار فقط مسیر درست را مشخص می‌کند و بازنویسی خودکار انجام نمی‌دهد.</div>';
}
const auditCodeButton=$("auditCodeButton");
if(auditCodeButton)auditCodeButton.addEventListener("click",auditNewCode);

// Folder-based report export: individual files, no ZIP archive.
const DB_NAME="site-code-analyzer",DB_STORE="settings",DB_KEY="report-folder";
function openSettingsDb(){return new Promise((resolve,reject)=>{const request=indexedDB.open(DB_NAME,1);request.onupgradeneeded=()=>{if(!request.result.objectStoreNames.contains(DB_STORE))request.result.createObjectStore(DB_STORE);};request.onsuccess=()=>resolve(request.result);request.onerror=()=>reject(request.error);});}
async function storeFolderHandle(handle){const db=await openSettingsDb();await new Promise((resolve,reject)=>{const tx=db.transaction(DB_STORE,"readwrite");tx.objectStore(DB_STORE).put(handle,DB_KEY);tx.oncomplete=resolve;tx.onerror=()=>reject(tx.error);});db.close();}
async function loadFolderHandle(){const db=await openSettingsDb();const value=await new Promise((resolve,reject)=>{const tx=db.transaction(DB_STORE,"readonly"),req=tx.objectStore(DB_STORE).get(DB_KEY);req.onsuccess=()=>resolve(req.result||null);req.onerror=()=>reject(req.error);});db.close();return value;}
function reportFiles(r){if(!lastResult&&lastCodeAudit){const stamp=new Date().toISOString(),audit=lastCodeAudit;const report={schemaVersion:"2.10.0",tool:"Site Code Analyzer",generatedAt:stamp,scope:"بررسی کد جدید",summary:audit.counts||{},warnings:[],newCodeAudit:audit,standardsProfile:PROJECT_PROFILE||null,htmlProposalPolicy:"No class is removed automatically."};const readme=["Site Code Analyzer — گزارش بررسی کد جدید","زمان تولید: "+stamp,"HTML: "+(audit.counts?.html||0),"CSS عمومی: "+(audit.counts?.sharedCss||0),"CSS RTL: "+(audit.counts?.rtlCss||0),"JavaScript: "+(audit.counts?.javascript||0),"موارد بررسی: "+(audit.findings||[]).length,"سیاست: پیشنهادها فقط گزارش می‌شوند و خودکار روی سایت اعمال نمی‌شوند."].join("\n");const changes=(audit.findings||[]).map((item,index)=>({id:"new-code-finding-"+(index+1),status:"review-required",level:item.level||"review",area:item.area||"",rule:item.rule||"",destination:item.destination||"",message:item.message||""}));return{stamp,files:[["README-fa.txt",readme],["report.json",JSON.stringify(report,null,2)],["new-code-audit.json",JSON.stringify(audit,null,2)],["new-code-html-proposal.html",audit.htmlCleanupProposal||""],["proposed.html",audit.htmlCleanupProposal||""],["changes.json",JSON.stringify(changes,null,2)],["new-code-inputs.json",JSON.stringify({html:$("newHtml")?.value||"",sharedCss:$("newCss")?.value||"",rtlCss:$("newRtlCss")?.value||"",javascript:$("newJs")?.value||""},null,2)],["standards-profile.json",JSON.stringify(PROJECT_PROFILE||{},null,2)]]};}const stamp=new Date().toISOString();const sharedTotal=(r.duplicates||[]).length,overlapTotal=(r.conflicts||[]).length;
const safe=(r.duplicates||[]).slice(0,2000).map(group=>({property:group.property,value:group.value,important:!!group.important,distinctRules:group.distinctRules,overlapPairs:(group.overlapPairs||[]).slice(0,10),items:(group.items||[]).slice(0,6).map(d=>({selector:d.selector,selectors:d.selectors||[],source:d.source,ruleId:d.ruleId,origin:d.origin,conditions:d.conditions||[],conditionEvaluation:d.conditionEvaluation||[],declarations:(d.declarations||[]).slice(0,8),matchedElementCount:d.matchedElementCount||0})),distinctSources:[...new Set((group.items||[]).map(d=>d.source))]}));
const conflicts=(r.conflicts||[]).slice(0,3000).map(group=>({property:group.property,propertyCount:group.propertyCount||1,properties:(group.properties||[]).slice(0,12),cascadeCandidateProperties:group.cascadeCandidateProperties||0,priorityDifferenceProperties:group.priorityDifferenceProperties||0,unresolvedProperties:group.unresolvedProperties||0,classification:group.classification,cascadeResolutionStatus:group.cascadeResolutionStatus||"unknown",cascadeWinner:group.cascadeWinner||"unknown",samePseudoTarget:group.samePseudoTarget,sameConditions:group.sameConditions,sharedElementCount:group.sharedElementCount,sourceOrderComparable:group.sourceOrderComparable,specificityComparable:group.specificityComparable,sourceOrderComparison:group.sourceOrderComparison,specificityComparison:group.specificityComparison,firstSpecificityConfidence:group.firstSpecificityConfidence,secondSpecificityConfidence:group.secondSpecificityConfidence,priorityOnly:group.priorityOnly,reason:group.reason,distinctValues:[...new Set((group.items||[]).map(d=>d.value))],items:(group.items||[]).slice(0,2).map(d=>({value:d.value,important:d.important,selector:d.selector,source:d.source,ruleId:d.ruleId,sourceOrder:d.sourceOrder,sourceOrderKnown:d.sourceOrderKnown!==false,specificity:d.specificity,specificityKind:d.specificityKind,specificityConfidence:d.specificityConfidence,hasFunctionalPseudo:!!d.hasFunctionalPseudo,origin:d.origin,conditions:d.conditions||[],conditionEvaluation:d.conditionEvaluation||[],pseudoTarget:d.pseudoTarget||"element",pseudoStates:d.pseudoStates||[],matchedElementCount:d.elements?.length||0,sampleElements:(d.sampleElements||[]).slice(0,2)})),cascadeAssessment:group.cascadeResolutionStatus||"unknown"}));
const changes=[
 ...(r.cssRefactors||[]).map((item,index)=>({id:"css-refactor-"+(index+1),type:"css-grouping",status:item.safe?"low-risk-proposal":"review-required",confidence:item.confidence||"review",selectors:item.selectors||[],proposedCss:item.proposedCss||"",modifierProposal:item.modifierProposal||null,reason:item.safe?"بلوک‌های declaration کامل یکسان و قوانین متوالی هستند.":"گروه‌بندی جزئی نیازمند بازبینی ترتیب Cascade و shorthand/longhand است."})),
 ...(r.ariaCleanup||[]).map((item,index)=>({id:"html-aria-"+(index+1),type:"html-attribute",status:item.confidence==="safe"?"included-in-proposed-html":"review-required",confidence:item.confidence||"review",action:item.action||"",attribute:item.attribute||"",reason:item.reason||""})),
 ...(r.simplifications||[]).map((item,index)=>({id:"selector-simplification-"+(index+1),type:"selector-simplification",status:"review-required",from:item.from,to:item.to,specificityBefore:item.specificityBefore,specificityAfter:item.specificityAfter,reason:item.reason})),
 ...(r.classFindings||[]).map((item,index)=>({id:"class-review-"+(index+1),type:"html-class-review",status:"unverified",className:item.className,reason:item.reason||item.message||"نبود ارجاع قابل مشاهده اثبات حذف‌پذیری نیست."}))
];
const proposedCss=(r.cssRefactors||[]).filter(item=>item.proposedCss).map((item,index)=>"/* Proposal "+(index+1)+" | "+(item.safe?"low-risk":"review-required")+" */\n"+item.proposedCss).join("\n\n");
const report={schemaVersion:"2.10.0",extensionVersion:chrome.runtime.getManifest().version,tool:"Site Code Analyzer",generatedAt:stamp,scope:r.selected,pageContext:r.pageContext||{},analysis:{scopeMetrics:r.scopeMetrics||{},selectedElementPath:r.scopeMetrics?.root?.path||"",selectorsScanned:r.selectorsScanned||0,matchedSelectors:(r.selectorAudit||[]).filter(item=>item.coverageKind==="qualified").length,qualifiedMatchedSelectors:(r.selectorAudit||[]).filter(item=>item.coverageKind==="qualified").length,structuralMatchedSelectors:(r.selectorAudit||[]).filter(item=>item.coverageKind==="structural").length,broadMatchedSelectors:(r.selectorAudit||[]).filter(item=>item.coverageKind==="broad").length,allMatchedSelectors:(r.selectorAudit||[]).length,matchedElements:r.matchedElements||0,qualifiedMatchedElements:r.scopeMetrics?.qualifiedMatchedElements||0,structuralMatchedElements:r.scopeMetrics?.structuralMatchedElements||0,broadSelectorMatchedElements:r.scopeMetrics?.broadSelectorMatchedElements||0,selectorMatchedElements:r.scopeMetrics?.selectorMatchedElements||0,allSelectorMatchedElements:r.allSelectorMatchedElements||0,universalOnlyMatchedElements:r.universalOnlyMatchedElements||0,matchedRules:r.ruleCount||0,declarations:r.declarationCount||0,distinctAnalyzedRules:r.relationshipMetrics?.distinctRuleCount||0,sourceCount:r.sourceCount||0,exactDuplicateRuleCount:(r.exactDuplicateRules||[]).length,sharedDeclarationGroupCount:(r.sharedDeclarations||[]).length,possibleOverlapPairCount:(r.possibleOverlaps||[]).length,cascadeCandidateCount:(r.cascadeCandidates||[]).length,priorityDifferenceCount:(r.priorityDifferences||[]).length,unresolvedOverlapCount:(r.unresolvedOverlaps||[]).length,testHarnessExcludedRules:r.testHarnessExcludedRules||0,inlineStyleRuleCount:r.inlineStyleRuleCount||0,inlineStyleDeclarationCount:r.inlineStyleDeclarationCount||0},summary:{rules:r.ruleCount,matchedElements:r.matchedElements,sources:r.sourceCount,declarations:r.declarationCount,distinctAnalyzedRules:r.relationshipMetrics?.distinctRuleCount||0,exactDuplicateRules:(r.exactDuplicateRules||[]).length,sharedDeclarationGroups:(r.sharedDeclarations||[]).length,possibleOverlapPairs:(r.possibleOverlaps||[]).length,cascadeCandidates:(r.cascadeCandidates||[]).length,priorityDifferences:(r.priorityDifferences||[]).length,unresolvedOverlaps:(r.unresolvedOverlaps||[]).length,inlineStyleRules:r.inlineStyleRuleCount||0,inlineStyleDeclarations:r.inlineStyleDeclarationCount||0},sourceInventory:r.sourceInventory||[],scriptInventory:r.scriptInventory||[],selectorAudit:r.selectorAudit||[],classUsageAudit:r.classUsageAudit||[],warnings:r.warnings||[],inaccessibleStylesheets:r.inaccessible||[],selectorSimplifications:r.simplifications||[],suspectedExtraClasses:r.classFindings||[],cleanupFindings:r.cleanupFindings||[],ariaCleanup:r.ariaCleanup||[],cssRefactors:r.cssRefactors||[],codingStandards:r.standards||[],exactDuplicateRules:(r.exactDuplicateRules||[]).map(group=>({selector:group.selector,conditions:group.conditions,pseudoTarget:group.pseudoTarget,declarations:group.declarations,ruleIds:group.ruleIds||[],selectors:group.selectors||[],sources:group.sources||[],ruleCount:group.ruleCount||0,confidence:group.confidence})),relationshipDetailsFile:"duplicates-and-conflicts.json",relationshipExport:{sharedDeclarationGroups:{total:sharedTotal,exported:safe.length,truncated:sharedTotal>safe.length},possibleOverlaps:{total:overlapTotal,exported:conflicts.length,truncated:overlapTotal>conflicts.length}},testHarnessExcludedRules:r.testHarnessExcludedRules||0,standardsProfile:PROJECT_PROFILE||null,newCodeAudit:lastCodeAudit||null,analysisLimits:{selectorMatches:"DOM فعلی؛ pseudo-stateهای ساده relax می‌شوند، اما selectorهای تابعی دست‌نخورده و با specificity نامطمئن علامت می‌خورند.",conditionalRules:"قواعد media و supports حتی در صورت inactive بودن حفظ می‌شوند؛ container و scope بدون context کامل unknown می‌مانند.",shadowDom:"میزبان‌های Shadow DOM و adoptedStyleSheets شمرده می‌شوند اما محتوای Shadow Root هنوز تحلیل نمی‌شود.",classUsage:"فقط ارجاع ایستا در منابع قابل‌خواندن؛ عدم ارجاع دلیل حذف نیست.",cascade:"برای declarationهای دارای origin، شرایط فعال، Specificity و ترتیب منبع قابل‌مقایسه، برنده هر ویژگی برآورد می‌شود. در صورت ابهام در layer، origin، ترتیب منبع، Specificity یا context نتیجه unknown می‌ماند. inheritance و وضعیت‌های تعاملی خارج از DOM فعلی همچنان نیازمند بازبینی‌اند."},htmlProposalPolicy:"No class is removed automatically. Missing a detectable CSS/JS reference is not proof that a class is unused."};const readme=["Site Code Analyzer — گزارش مستقل","زمان تولید: "+stamp,"عنصر انتخاب‌شده: "+(r.selected||""),"قوانین مرتبط: "+r.ruleCount,"نسخه افزونه: "+chrome.runtime.getManifest().version,"عناصر منطبق با selectorهای qualified: "+(r.scopeMetrics?.qualifiedMatchedElements||0),"عناصر منطبق با selector ساختاری: "+(r.scopeMetrics?.structuralMatchedElements||0),"عناصر منطبق با selector تگ عمومی: "+(r.scopeMetrics?.broadSelectorMatchedElements||0),"عناصر منطبق با selectorهای غیرعمومی: "+(r.scopeMetrics?.selectorMatchedElements||0),"عناصر منطبق فقط با selector عمومی *: "+(r.universalOnlyMatchedElements||0),"منابع CSS: "+r.sourceCount,"Declarationها: "+r.declarationCount,"کلاس‌های نیازمند بررسی: "+(r.classFindings||[]).length,"قوانین کاملاً تکراری: "+(r.exactDuplicateRules||[]).length,"گروه‌های declaration مشترک: "+safe.length,"جفت selectorهای دارای هم‌پوشانی: "+conflicts.length,"کاندیداهای تعارض با برنده مشخص: "+(r.cascadeCandidates||[]).length,"اختلاف‌های اولویت قابل‌حل: "+(r.priorityDifferences||[]).length,"موارد حل‌نشده: "+(r.unresolvedOverlaps||[]).length,"قوانین CSS محیط آزمایش حذف‌شده: "+(r.testHarnessExcludedRules||0),"قواعد inline: "+(r.inlineStyleRuleCount||0),"Declarationهای inline: "+(r.inlineStyleDeclarationCount||0),"سیاست ایمنی: هیچ کلاسی خودکار از HTML حذف نشده است."].join("\n");return{stamp,files:[["README-fa.txt",readme],["report.json",JSON.stringify(report,null,2)],["used.css",r.css||""],["selected-original.html",r.originalHtml||""],["selected-proposed.html",r.proposedHtml||""],["proposed.html",r.proposedHtml||""],["proposed.css",proposedCss],["changes.json",JSON.stringify(changes,null,2)],["css-refactors.json",JSON.stringify(r.cssRefactors||[],null,2)],["selector-coverage.json",JSON.stringify({scopeMetrics:r.scopeMetrics||{},selectors:(r.selectorAudit||[]).map(item=>({selector:item.selector,coverageKind:item.coverageKind,scopeMatchCount:item.scopeMatchCount,documentMatchCount:item.documentMatchCount,matchMode:item.matchMode}))},null,2)],["selector-simplifications.json",JSON.stringify(r.simplifications||[],null,2)],["selector-audit.json",JSON.stringify({selectorsScanned:r.selectorsScanned||0,matchedSelectors:(r.selectorAudit||[]).filter(item=>item.coverageKind==="qualified").length,qualifiedMatchedSelectors:(r.selectorAudit||[]).filter(item=>item.coverageKind==="qualified").length,structuralMatchedSelectors:(r.selectorAudit||[]).filter(item=>item.coverageKind==="structural").length,broadMatchedSelectors:(r.selectorAudit||[]).filter(item=>item.coverageKind==="broad").length,allMatchedSelectors:r.selectorAudit?.length||0,items:r.selectorAudit||[]},null,2)],["class-usage-audit.json",JSON.stringify(r.classUsageAudit||[],null,2)],["scope-metrics.json",JSON.stringify(r.scopeMetrics||{},null,2)],["page-context.json",JSON.stringify({page:r.pageContext||{},selected:r.selected||"",selectedPath:r.scopeMetrics?.root?.path||""},null,2)],["source-inventory.json",JSON.stringify(r.sourceInventory||[],null,2)],["script-inventory.json",JSON.stringify(r.scriptInventory||[],null,2)],["html-class-findings.json",JSON.stringify(r.classFindings||[],null,2)],["analysis-metadata.json",JSON.stringify({schemaVersion:"2.10.0",extensionVersion:chrome.runtime.getManifest().version,tool:"Site Code Analyzer",generatedAt:stamp,scope:r.selected,analysisLimits:report.analysisLimits,standardsProfile:PROJECT_PROFILE||null},null,2)],["cleanup-suggestions.json",JSON.stringify({cleanupFindings:r.cleanupFindings||[],ariaCleanup:r.ariaCleanup||[],cssRefactors:r.cssRefactors||[],standards:r.standards||[]},null,2)],["duplicates-and-conflicts.json",JSON.stringify({schemaVersion:"2.10.0",exactDuplicateRules:report.exactDuplicateRules,summary:{sharedDeclarationGroups:{total:sharedTotal,exported:safe.length,truncated:sharedTotal>safe.length},possibleOverlaps:{total:overlapTotal,exported:conflicts.length,truncated:overlapTotal>conflicts.length},cascadeCandidates:(r.cascadeCandidates||[]).length,priorityDifferences:(r.priorityDifferences||[]).length,unresolvedOverlaps:(r.unresolvedOverlaps||[]).length},sharedDeclarationGroups:safe,possibleOverlaps:conflicts},null,2)],["warnings.json",JSON.stringify({warnings:report.warnings,inaccessibleStylesheets:report.inaccessibleStylesheets},null,2)],...(lastCodeAudit?[["new-code-audit.json",JSON.stringify(lastCodeAudit,null,2)],["new-code-html-proposal.html",lastCodeAudit.htmlCleanupProposal||""],["new-code-inputs.json",JSON.stringify({html:$("newHtml")?.value||"",sharedCss:$("newCss")?.value||"",rtlCss:$("newRtlCss")?.value||"",javascript:$("newJs")?.value||""},null,2)]]:[]),["standards-profile.json",JSON.stringify(PROJECT_PROFILE||{},null,2)]]};}
async function storePendingReport(pack){
 const db=await openSettingsDb();
 await new Promise((resolve,reject)=>{
  const tx=db.transaction(DB_STORE,"readwrite");
  tx.objectStore(DB_STORE).put(pack,"pending-report");
  tx.oncomplete=resolve;
  tx.onerror=()=>reject(tx.error);
 });
 db.close();
}
async function uniqueReportFolderName(handle,base){for(let index=0;index<1000;index++){const candidate=index?base+"-"+(index+1):base;try{await handle.getDirectoryHandle(candidate);}catch(error){if(error?.name==="NotFoundError")return candidate;if(error?.name==="TypeMismatchError")continue;throw error;}}throw new Error("برای گزارش، نام پوشه یکتای قابل‌استفاده پیدا نشد.");}
async function saveReportDirectly(){
 if(!lastResult&&!lastCodeAudit){status.textContent="ابتدا تحلیل صفحه یا بررسی کد جدید را اجرا کنید؛ هنوز گزارشی برای ذخیره وجود ندارد.";return;}
 reportButton.disabled=true;
 try{
  const handle=await loadFolderHandle();
  if(!handle){status.textContent="پوشه مقصد هنوز تنظیم نشده است. آن را یک‌بار از «تنظیم پوشه مقصد» انتخاب کنید.";return;}
  const reportSource=lastResult||{selected:"بررسی کد جدید",ruleCount:0,matchedElements:0,sourceCount:0,declarationCount:0,warnings:[],inaccessible:[],simplifications:[],classFindings:[],cleanupFindings:[],standards:[],duplicates:[],conflicts:[],css:"",originalHtml:"",proposedHtml:""};
  const pack=reportFiles(reportSource);
  if(!pack||!Array.isArray(pack.files)||!pack.files.length)throw new Error("فایل‌های گزارش آماده نشدند.");
  const selected=String(reportSource.selected||"new-code");
  let scopeSlug=selected.replace(/^بررسی کد جدید$/,"new-code").replace(/[^a-zA-Z0-9._-]+/g,"-").replace(/^-+|-+$/g,"").replace(/-+/g,"-");
  if(/^div\.test-source\.test-(home|product|elem)$/.test(scopeSlug))scopeSlug="test-source.test-"+scopeSlug.slice("div.test-source.test-".length);
  if(!scopeSlug)scopeSlug="selected-element";
  const timePart=String(pack.stamp||new Date().toISOString()).replace(/[-:.]/g,"").replace("T","-");
  const folderBase="report-"+scopeSlug+"-"+timePart;
  pack.folderName=folderBase;
  let permission="prompt";try{permission=await handle.queryPermission({mode:"readwrite"});}catch(_){permission="prompt";}
  if(permission!=="granted"){
   await storePendingReport(pack);
   chrome.tabs.create({url:chrome.runtime.getURL("folder-export.html")+"?mode=save"});
   status.textContent="دسترسی نوشتن نیاز به تأیید در صفحه مستقل دارد؛ گزارش آماده شده و پس از تأیید همان‌جا ذخیره می‌شود.";
   return;
  }
  const folderName=await uniqueReportFolderName(handle,folderBase);
  pack.folderName=folderName;
  const dir=await handle.getDirectoryHandle(folderName,{create:true});
  for(const [name,content] of pack.files){
   const file=await dir.getFileHandle(name,{create:true});
   const writer=await file.createWritable();
   await writer.write(new Blob([content],{type:"text/plain;charset=utf-8"}));
   await writer.close();
  }
  folderStatus.textContent="پوشه مقصد: "+handle.name+" (آماده)";
  status.textContent="گزارش با موفقیت ذخیره شد.\nپوشه گزارش: "+folderName+"\nتعداد فایل‌ها: "+pack.files.length;
 }catch(error){status.textContent="ذخیره گزارش انجام نشد: "+(error?.message||String(error));}
 finally{reportButton.disabled=false;}
}
async function openReportExportPage(mode){
 try{
  if(mode==="choose"){chrome.tabs.create({url:chrome.runtime.getURL("folder-export.html")+"?mode=choose"});return;}
  await saveReportDirectly();
 }catch(error){status.textContent="آماده‌سازی گزارش ناموفق بود: "+(error?.message||String(error));}
}
async function restoreReportFolder(){
 try{
  const handle=await loadFolderHandle();
  if(!handle){folderStatus.textContent="پوشه گزارش هنوز تنظیم نشده است؛ آن را فقط یک‌بار انتخاب کنید.";return;}
  const permission=await handle.queryPermission({mode:"readwrite"});
  folderStatus.textContent="پوشه مقصد: "+handle.name+(permission==="granted"?" (آماده ذخیره مستقیم)":" (برای ذخیره بعدی ممکن است تأیید دسترسی لازم باشد)");
 }catch(error){folderStatus.textContent="وضعیت پوشه قابل‌خواندن نیست؛ پوشه مقصد را دوباره انتخاب کنید.";}
}

if(chooseFolderButton)chooseFolderButton.addEventListener("click",()=>openReportExportPage("choose"));
if(reportButton)reportButton.addEventListener("click",()=>openReportExportPage("save"));
if(clearReportsButton)clearReportsButton.addEventListener("click",()=>chrome.tabs.create({url:chrome.runtime.getURL("folder-export.html")+"?mode=clear"}));
restoreReportFolder();
