(function(root){
"use strict";
function analyzeDeclarationRelationships(input){
 const rows=Array.isArray(input)?input:[];
 const arr=v=>Array.isArray(v)?v:[];
 const cssRuleKey=d=>JSON.stringify([d.source||"",d.ruleId??null]);
 const selectorKey=d=>JSON.stringify([cssRuleKey(d),d.selector||"",d.pseudoTarget||"element",arr(d.pseudoStates)]);
 const conditionKey=d=>JSON.stringify(arr(d.conditions));
 const pseudoKey=d=>JSON.stringify([d.pseudoTarget||"element",arr(d.pseudoStates)]);
 const sortedPair=(a,b)=>a<b?[a,b]:[b,a];
 const compareSpec=(a,b)=>{const x=arr(a.specificity),y=arr(b.specificity);for(let i=0;i<3;i++){const n=(Number(x[i])||0)-(Number(y[i])||0);if(n)return n;}return 0;};
 const hasSourceOrder=d=>d.sourceOrder!==null&&d.sourceOrder!==undefined&&d.sourceOrder!==""&&Number.isFinite(Number(d.sourceOrder));
 const ruleBuckets=new Map();
 for(const d of rows){const key=cssRuleKey(d);if(!ruleBuckets.has(key))ruleBuckets.set(key,[]);ruleBuckets.get(key).push(d);}
 const rules=[...ruleBuckets.values()].map(items=>{
  const first=items[0],declarations=new Map(),selectors=new Set(),elements=new Set();
  for(const d of items){selectors.add(d.selector||"");for(const node of arr(d.elements))elements.add(node);declarations.set(JSON.stringify([d.property,d.value,!!d.important]),{property:d.property,value:d.value,important:!!d.important});}
  return{key:cssRuleKey(first),source:first.source||"",ruleId:first.ruleId,origin:first.origin||"author-stylesheet",selector:first.ruleSelectorText||[...selectors].join(", "),selectors:[...selectors],conditions:arr(first.conditions),conditionEvaluation:arr(first.conditionEvaluation),declarations:[...declarations.values()].sort((a,b)=>JSON.stringify(a).localeCompare(JSON.stringify(b))),declarationRows:items,elements};
 });
 const exactMap=new Map();
 for(const rule of rules){if(rule.origin!=="author-stylesheet")continue;const first=rule.declarationRows[0],signature=JSON.stringify([rule.selector,rule.conditions,first?.pseudoTarget||"element",arr(first?.pseudoStates),rule.declarations.map(d=>[d.property,d.value,d.important])]);if(!exactMap.has(signature))exactMap.set(signature,[]);exactMap.get(signature).push(rule);}
 const exactDuplicateRules=[...exactMap.values()].filter(group=>group.length>1).map(group=>({selector:group[0].selector,conditions:group[0].conditions,pseudoTarget:group[0].declarationRows[0]?.pseudoTarget||"element",pseudoStates:arr(group[0].declarationRows[0]?.pseudoStates),declarations:group[0].declarations,ruleIds:group.map(r=>r.ruleId),sources:group.map(r=>r.source),selectors:group.map(r=>r.selector),ruleCount:group.length,classification:"exact-selector-full-declaration-set-condition-duplicate",confidence:"high"}));
 const sharedIndex=new Map();
 for(const rule of rules)for(const d of rule.declarations){const key=JSON.stringify([d.property,d.value,d.important]);if(!sharedIndex.has(key))sharedIndex.set(key,{property:d.property,value:d.value,important:d.important,rules:new Map()});sharedIndex.get(key).rules.set(rule.key,rule);}
 const sharedDeclarations=[];
 for(const group of sharedIndex.values()){
  if(group.rules.size<2)continue;
  const items=[...group.rules.values()],pairs=new Map();
  for(let i=0;i<items.length;i++)for(let j=i+1;j<items.length;j++){
   const a=items[i],b=items[j],nodes=[...a.elements].filter(node=>b.elements.has(node));
   if(!nodes.length)continue;
   const [ka,kb]=sortedPair(a.key,b.key),key=JSON.stringify([ka,kb]);
   if(!pairs.has(key))pairs.set(key,{firstRule:a,secondRule:b,nodes:new Set()});
   nodes.forEach(node=>pairs.get(key).nodes.add(node));
  }
  sharedDeclarations.push({property:group.property,value:group.value,important:group.important,distinctRules:items.length,items:items.map(rule=>({source:rule.source,ruleId:rule.ruleId,selector:rule.selector,selectors:rule.selectors,conditions:rule.conditions,declarations:rule.declarations,matchedElementCount:rule.elements.size,origin:rule.origin})),overlapPairs:[...pairs.values()].map(p=>({firstRuleId:p.firstRule.ruleId,secondRuleId:p.secondRule.ruleId,firstSelector:p.firstRule.selector,secondSelector:p.secondRule.selector,firstSource:p.firstRule.source,secondSource:p.secondRule.source,sharedElements:p.nodes.size}))});
 }
 const elementIndex=new Map();
 for(const d of rows){const key=d.property;if(!elementIndex.has(key))elementIndex.set(key,new Map());const byNode=elementIndex.get(key);for(const node of arr(d.elements)){if(!byNode.has(node))byNode.set(node,new Map());const bySelector=byNode.get(node),sk=selectorKey(d);if(!bySelector.has(sk))bySelector.set(sk,d);}}
 const overlapMap=new Map();
 for(const [property,byNode] of elementIndex)for(const [node,bySelector] of byNode){
  const entries=[...bySelector.values()];
  for(let i=0;i<entries.length;i++)for(let j=i+1;j<entries.length;j++){
   const a=entries[i],b=entries[j];if(cssRuleKey(a)===cssRuleKey(b))continue;
   if(a.value===b.value&&!!a.important===!!b.important)continue;
   const [ka,kb]=sortedPair(selectorKey(a),selectorKey(b)),key=JSON.stringify([ka,kb]);
   if(!overlapMap.has(key))overlapMap.set(key,{first:a,second:b,properties:new Map(),elements:new Set()});
   const pair=overlapMap.get(key);pair.elements.add(node);
   const propertyKey=JSON.stringify([property,a.value,!!a.important,b.value,!!b.important]);
   if(!pair.properties.has(propertyKey))pair.properties.set(propertyKey,{property,firstValue:a.value,firstImportant:!!a.important,secondValue:b.value,secondImportant:!!b.important,nodes:new Set(),priorityOnly:a.value===b.value&&!!a.important!==!!b.important});
   pair.properties.get(propertyKey).nodes.add(node);
  }
 }
 const possibleOverlaps=[...overlapMap.values()].map(({first:a,second:b,properties,elements})=>{
  const samePseudoTarget=pseudoKey(a)===pseudoKey(b),sameConditions=conditionKey(a)===conditionKey(b);
  const specificityComparable=(a.origin||"author-stylesheet")===(b.origin||"author-stylesheet")&&!String(a.specificityConfidence||"").startsWith("unknown")&&!String(b.specificityConfidence||"").startsWith("unknown");
  const sourceOrderComparable=a.sourceOrderKnown!==false&&b.sourceOrderKnown!==false&&hasSourceOrder(a)&&hasSourceOrder(b);
  const propertyRows=[...properties.values()].map(p=>{
   const sameContext=samePseudoTarget&&sameConditions;
   const conditions=[...arr(a.conditionEvaluation),...arr(b.conditionEvaluation)];
   const inactive=conditions.some(c=>c.status==="inactive");
   const fullyActive=conditions.every(c=>(c.status==="active"||c.status==="")&&c.type!=="layer");
   const sameOrigin=(a.origin||"author-stylesheet")===(b.origin||"author-stylesheet");
   const resolvedContext=sameContext&&fullyActive&&sameOrigin;
   let cascadeResolution={status:"unknown",winner:null,by:null,reason:"اطلاعات کافی برای تعیین برنده Cascade وجود ندارد."};
   if(!inactive&&resolvedContext){
    if(p.firstImportant!==p.secondImportant)cascadeResolution={status:"resolved",winner:p.firstImportant?"first":"second",by:"important",reason:"اعلان دارای !important اولویت بالاتری دارد."};
    else if(!String(a.specificityConfidence||"").startsWith("unknown")&&!String(b.specificityConfidence||"").startsWith("unknown")){
     const spec=compareSpec(a,b);
     if(spec!==0)cascadeResolution={status:"resolved",winner:spec>0?"first":"second",by:"specificity",reason:"Selector با Specificity بالاتر برنده می‌شود."};
     else if(a.sourceOrderKnown!==false&&b.sourceOrderKnown!==false&&hasSourceOrder(a)&&hasSourceOrder(b)&&Number(a.sourceOrder)!==Number(b.sourceOrder))cascadeResolution={status:"resolved",winner:Number(a.sourceOrder)>Number(b.sourceOrder)?"first":"second",by:"source-order",reason:"با Specificity برابر، قانون دیرتر در ترتیب منبع برنده می‌شود."};
     else cascadeResolution={status:"unknown",winner:null,by:null,reason:"Specificity برابر است یا ترتیب منبع قابل‌اعتماد نیست."};
    }else cascadeResolution={status:"unknown",winner:null,by:null,reason:"Specificity یکی از selectorها با اطمینان کافی قابل محاسبه نیست."};
   }
   const classification=p.priorityOnly?(cascadeResolution.status==="resolved"?"priority-difference":"priority-difference-unresolved"):cascadeResolution.status==="resolved"?"cascade-candidate":!samePseudoTarget?"different-pseudo-target":resolvedContext?"cascade-resolution-unknown":"conditional-overlap-unresolved";
   return{property:p.property,firstValue:p.firstValue,firstImportant:p.firstImportant,secondValue:p.secondValue,secondImportant:p.secondImportant,sharedElementCount:p.nodes.size,sharedNodes:[...p.nodes],classification,cascadeResolution,inactiveConditions:inactive,reason:inactive?"حداقل یکی از شرط‌های ثبت‌شده در محیط فعلی غیرفعال است؛ این دو declaration هم‌زمان اعمال نمی‌شوند.":resolvedContext?cascadeResolution.reason:"هم‌پوشانی عناصر دیده شده، اما تفاوت context، pseudo یا شرط‌ها مانع نتیجه‌گیری قطعی است."};
  }).filter(p=>!p.inactiveConditions);
  const shared=[...new Set(propertyRows.flatMap(p=>p.sharedNodes))],cleanProperties=propertyRows.map(({sharedNodes,...p})=>p),propertyRowsAll=[...properties.values()].map(p=>({property:p.property,firstValue:p.firstValue,firstImportant:p.firstImportant,secondValue:p.secondValue,secondImportant:p.secondImportant,sharedElementCount:p.nodes.size,priorityOnly:p.priorityOnly}));
  const primary=propertyRows[0]||null;
  return{property:primary?.property||"",propertyCount:cleanProperties.length,properties:cleanProperties,allProperties:propertyRowsAll,items:[a,b],sharedElementCount:shared.length,sampleElements:shared.slice(0,5).map(node=>({tag:String(node?.tagName||"").toLowerCase(),id:node?.id||"",classes:Array.from(node?.classList||[]).slice(0,6)})),samePseudoTarget,sameConditions,specificityComparable,specificityComparison:specificityComparable?compareSpec(a,b):null,firstSpecificityConfidence:a.specificityConfidence||"estimated",secondSpecificityConfidence:b.specificityConfidence||"estimated",sourceOrderComparable,sourceOrderComparison:sourceOrderComparable?Number(a.sourceOrder)-Number(b.sourceOrder):null,classification:propertyRows.some(p=>p.classification==="cascade-candidate")?"cascade-candidate":propertyRows.some(p=>p.classification==="priority-difference")?"priority-difference":propertyRows[0]?.classification||"conditional-overlap-unresolved",cascadeCandidateProperties:cleanProperties.filter(p=>p.classification==="cascade-candidate").length,priorityDifferenceProperties:cleanProperties.filter(p=>p.classification==="priority-difference").length,unresolvedProperties:cleanProperties.filter(p=>p.cascadeResolution?.status!=="resolved").length,cascadeWinner:cleanProperties.every(p=>p.cascadeResolution?.status==="resolved")?(new Set(cleanProperties.map(p=>p.cascadeResolution.winner)).size===1?cleanProperties[0].cascadeResolution.winner:"mixed"):"unknown",cascadeResolutionStatus:cleanProperties.every(p=>p.cascadeResolution?.status==="resolved")?"resolved":"partial-or-unknown",reason:cleanProperties.map(p=>p.property+": "+p.reason).join(" ")};
 }).filter(group=>group.properties.length);
 const cascadeCandidates=possibleOverlaps.filter(group=>group.cascadeCandidateProperties>0&&group.unresolvedProperties===0);
 const unresolvedOverlaps=possibleOverlaps.filter(group=>group.unresolvedProperties>0);
 const priorityDifferences=possibleOverlaps.filter(group=>group.priorityDifferenceProperties>0);

 return{exactDuplicateRules,sharedDeclarations,possibleOverlaps,cascadeCandidates,unresolvedOverlaps,priorityDifferences,metrics:{declarationCount:rows.length,distinctRuleCount:rules.length,sharedDeclarationGroupCount:sharedDeclarations.length,possibleOverlapPairCount:possibleOverlaps.length,cascadeCandidateCount:cascadeCandidates.length,priorityDifferenceCount:priorityDifferences.length,unresolvedOverlapCount:unresolvedOverlaps.length,exactDuplicateRuleGroupCount:exactDuplicateRules.length}};
}
function parseCssRulesForFactoring(source){
 const raw=String(source||"");let text="",stripQuote="",stripEscape=false,stripComment=false;for(let i=0;i<raw.length;i++){const ch=raw[i],next=raw[i+1];if(stripComment){if(ch==="*"&&next==="/"){stripComment=false;i++;text+=" ";}continue;}if(stripQuote){text+=ch;if(stripEscape)stripEscape=false;else if(ch.charCodeAt(0)===92)stripEscape=true;else if(ch===stripQuote)stripQuote="";continue;}if(ch==="\\"){text+=ch;if(next!==undefined){text+=next;i++;}continue;}if(ch.charCodeAt(0)===39||ch.charCodeAt(0)===34){stripQuote=ch;text+=ch;continue;}if(ch==="/"&&next==="*"){stripComment=true;i++;continue;}text+=ch;}const rules=[];
 const split=(value,delimiter)=>{const parts=[];let start=0,quote="",escape=false,round=0,square=0;for(let i=0;i<value.length;i++){const ch=value[i];if(quote){if(escape)escape=false;else if(ch==="\\")escape=true;else if(ch===quote)quote="";continue;}if(ch==="\\"){i++;continue;}if(ch==="'"||ch==='"'){quote=ch;continue;}if(ch==="(")round++;else if(ch===")")round=Math.max(0,round-1);else if(ch==="[")square++;else if(ch==="]")square=Math.max(0,square-1);else if(ch===delimiter&&round===0&&square===0){parts.push(value.slice(start,i));start=i+1;}}parts.push(value.slice(start));return parts;};
 const declarations=body=>split(body,";").map(part=>{const pair=split(part,":");if(pair.length<2)return null;const property=pair.shift().trim();let value=pair.join(":").trim();if(!property||!value)return null;const important=/\s*!important\s*$/i.test(value);if(important)value=value.replace(/\s*!important\s*$/i,"").trim();return{property:property.startsWith("--")?property:property.toLowerCase(),value,important};}).filter(Boolean);
 let i=0,start=0,quote="",escape=false,comment=false,round=0,square=0;
 while(i<text.length){
  const ch=text[i],next=text[i+1];
  if(comment){if(ch==="*"&&next==="/"){comment=false;i+=2;continue;}i++;continue;}
  if(quote){if(escape)escape=false;else if(ch==="\\")escape=true;else if(ch===quote)quote="";i++;continue;}
  if(ch==="\\"){i+=2;continue;}if(ch==="/"&&next==="*"){comment=true;i+=2;continue;}
  if(ch==="'"||ch==='"'){quote=ch;i++;continue;}
  if(ch==="(")round++;else if(ch===")")round=Math.max(0,round-1);else if(ch==="[")square++;else if(ch==="]")square=Math.max(0,square-1);
  if(ch==="{"&&round===0&&square===0){
   const selector=text.slice(start,i).trim();let j=i+1,depth=1,q="",esc=false,com=false,nested=false;
   for(;j<text.length&&depth>0;j++){const c=text[j],n=text[j+1];if(com){if(c==="*"&&n==="/"){com=false;j++;}continue;}if(q){if(esc)esc=false;else if(c==="\\")esc=true;else if(c===q)q="";continue;}if(c==="/"&&n==="*"){com=true;j++;continue;}if(c==="\\"){j++;continue;}if(c==="'"||c==='"'){q=c;continue;}if(c==="{"){depth++;nested=true;}else if(c==="}")depth--;}
   if(depth===0&&!selector.startsWith("@")&&!nested){const body=text.slice(i+1,j-1);const parsed=declarations(body);if(parsed.length)rules.push({selector,body,declarations:parsed,sourceIndex:rules.length});}
   start=j;i=j;continue;
  }
  if(ch==="}"&&round===0&&square===0){start=i+1;}
  i++;
 }
 return rules;
}
function selectorMetadata(selector){
 const text=String(selector||""),pseudoTargets=[],pseudoStates=[],removals=[];
 let quote="",escape=false,bracket=0,functional=false;
 const stateNames=new Set("hover focus focus-visible focus-within active visited link target checked indeterminate disabled enabled default required optional valid invalid in-range out-of-range read-only read-write placeholder-shown autofill user-valid user-invalid open modal popover-open fullscreen picture-in-picture playing paused seeking buffering stalled muted volume-locked current past future".split(" "));
 const legacyElements=new Set(["before","after","first-line","first-letter"]);
 const readName=start=>{let i=start;while(i<text.length&&/[\w-]/.test(text[i]))i++;return{text:text.slice(start,i),end:i};};
 const balancedEnd=start=>{let depth=0,q="",esc=false;for(let i=start;i<text.length;i++){const c=text[i];if(q){if(esc)esc=false;else if(c==="\\")esc=true;else if(c===q)q="";continue;}if(c==="'"||c==='"'){q=c;continue;}if(c==="(")depth++;else if(c===")"&&--depth===0)return i;}return text.length-1;};
 for(let i=0;i<text.length;i++){
  const c=text[i];
  if(quote){if(escape)escape=false;else if(c==="\\")escape=true;else if(c===quote)quote="";continue;}
  if(c==="'"||c==='"'){quote=c;continue;}
  if(c==="\\"){i++;continue;}
  if(c==="["){bracket++;continue;}if(c==="]"){bracket=Math.max(0,bracket-1);continue;}
  if(c!==":"||bracket)continue;
  const double=text[i+1]===":",nameStart=i+(double?2:1),name=readName(nameStart);
  if(!name.text)continue;
  const isLegacy=!double&&legacyElements.has(name.text.toLowerCase()),isElement=double||isLegacy;
  let end=name.end,hasArgs=text[end]==="(";
  if(hasArgs){functional=true;end=balancedEnd(end);}
  if(isElement){pseudoTargets.push("::"+name.text+(hasArgs?text.slice(name.end,end+1):""));removals.push([i,end+1]);}
  else if(!hasArgs&&stateNames.has(name.text.toLowerCase())){pseudoStates.push(":"+name.text.toLowerCase());removals.push([i,end]);}
  if(hasArgs){i=end;}else if(double){i=name.end-1;}
 }
 const uniqueStates=[...new Set(pseudoStates)].sort();
 const relaxed=functional?text:removals.length?(()=>{let out="",last=0;for(const [start,end] of removals.sort((a,b)=>a[0]-b[0])){out+=text.slice(last,start);last=end;}return out+text.slice(last);})():text;
 return{pseudoTarget:pseudoTargets.join("")||"element",pseudoStates:uniqueStates,relaxed,hasFunctionalPseudo:functional,relaxationSafe:!functional};
}
function splitCssSelectorList(text){
 const out=[];let start=0,depth=0,quote="",escape=false,comment=false;const value=String(text||"");
 for(let i=0;i<value.length;i++){const c=value[i],next=value[i+1];if(comment){if(c==="*"&&next==="/"){comment=false;i++;}continue;}if(quote){if(escape)escape=false;else if(c==="\\")escape=true;else if(c===quote)quote="";continue;}if(c==="\\"){i++;continue;}if(c==="/"&&next==="*"){comment=true;i++;continue;}if(c==='"'||c==="'")quote=c;else if(c==="("||c==="[")depth++;else if(c===")"||c==="]")depth=Math.max(0,depth-1);else if(c===","&&depth===0){out.push(value.slice(start,i).trim());start=i+1;}}
 out.push(value.slice(start).trim());return out.filter(Boolean);
}
function evaluateCssConditions(conditions,environment){
 const env=environment||{},rows=[];
 for(const raw of Array.isArray(conditions)?conditions:[]){
  const condition=String(raw||"").trim();let type="other",status="unknown",reason="";
  try{
   if(/^@media\b/i.test(condition)){type="media";const query=condition.replace(/^@media\s*/i,"");if(typeof env.media==="function")status=env.media(query)?"active":"inactive";}
   else if(/^@supports\b/i.test(condition)){type="supports";const query=condition.replace(/^@supports\s*/i,"");if(typeof env.supports==="function")status=env.supports(query)?"active":"inactive";}
   else if(/^@container\b/i.test(condition)){type="container";reason="وابسته به اندازه و context کانتینر است.";}
   else if(/^@layer\b/i.test(condition)){type="layer";status="cascade-context";reason="ترتیب layer بر Cascade اثر دارد.";}
   else if(/^@scope\b/i.test(condition)){type="scope";reason="محدوده @scope به context انتخابگر وابسته است.";}
  }catch(error){reason=String(error);}
  rows.push({condition,type,status,...(reason?{reason}:{})});
 }
 return rows;
}
function classifySelectorCoverage(selector,metadata){
 const text=String(selector||"").trim(),meta=metadata||{};
 if(!text||text==="*")return "universal";
 if((meta.pseudoTarget||"element")!=="element")return "pseudo-element";
 let depth=0,quote="",escaped=false,pendingSpace=false,hasRelation=false;
 for(let i=0;i<text.length;i++){
  const ch=text[i];
  if(escaped){escaped=false;continue;}
  if(ch==="\\"){escaped=true;continue;}
  if(quote){if(ch===quote)quote="";continue;}
  if(ch==="\""||ch==="'"){quote=ch;continue;}
  if(ch==="("||ch==="["){depth++;continue;}
  if(ch===")"||ch==="]"){depth=Math.max(0,depth-1);continue;}
  if(depth!==0)continue;
  if(/\s/.test(ch)){if(i>0)pendingSpace=true;continue;}
  if(/[>+~]/.test(ch)){hasRelation=true;pendingSpace=false;continue;}
  if(pendingSpace){hasRelation=true;pendingSpace=false;}
 }
 if(hasRelation)return "structural";
 if(/[.#\[]/.test(text)||(Array.isArray(meta.pseudoStates)&&meta.pseudoStates.length>0))return "qualified";
 if(/:(?!root\b)[a-zA-Z-]+/.test(text))return "qualified";
 return "broad";
}
root.CSS_SELECTOR_COVERAGE_KIND=classifySelectorCoverage;
root.CSS_CONDITION_EVALUATOR=evaluateCssConditions;
root.CSS_SELECTOR_LIST_SPLITTER=splitCssSelectorList;
root.CSS_SELECTOR_METADATA=selectorMetadata;
root.CSS_FACTORIZATION_PARSER=parseCssRulesForFactoring;
root.CSS_ANALYSIS_MODEL=analyzeDeclarationRelationships;
})(window);
