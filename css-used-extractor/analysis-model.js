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
 const ruleBuckets=new Map();
 for(const d of rows){const key=cssRuleKey(d);if(!ruleBuckets.has(key))ruleBuckets.set(key,[]);ruleBuckets.get(key).push(d);}
 const rules=[...ruleBuckets.values()].map(items=>{
  const first=items[0],declarations=new Map(),selectors=new Set(),elements=new Set();
  for(const d of items){selectors.add(d.selector||"");for(const node of arr(d.elements))elements.add(node);declarations.set(JSON.stringify([d.property,d.value,!!d.important]),{property:d.property,value:d.value,important:!!d.important});}
  return{key:cssRuleKey(first),source:first.source||"",ruleId:first.ruleId,origin:first.origin||"author-stylesheet",selector:first.ruleSelectorText||[...selectors].join(", "),selectors:[...selectors],conditions:arr(first.conditions),declarations:[...declarations.values()].sort((a,b)=>JSON.stringify(a).localeCompare(JSON.stringify(b))),declarationRows:items,elements};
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
  sharedDeclarations.push({property:group.property,value:group.value,important:group.important,distinctRules:items.length,items:items.map(rule=>({source:rule.source,ruleId:rule.ruleId,selector:rule.selector,selectors:rule.selectors,conditions:rule.conditions,declarations:rule.declarations})),overlapPairs:[...pairs.values()].map(p=>({firstRuleId:p.firstRule.ruleId,secondRuleId:p.secondRule.ruleId,firstSelector:p.firstRule.selector,secondSelector:p.secondRule.selector,firstSource:p.firstRule.source,secondSource:p.secondRule.source,sharedElements:p.nodes.size}))});
 }
 const elementIndex=new Map();
 for(const d of rows){const key=d.property;if(!elementIndex.has(key))elementIndex.set(key,new Map());const byNode=elementIndex.get(key);for(const node of arr(d.elements)){if(!byNode.has(node))byNode.set(node,new Map());const bySelector=byNode.get(node),sk=selectorKey(d);if(!bySelector.has(sk))bySelector.set(sk,d);}}
 const overlapMap=new Map();
 for(const [property,byNode] of elementIndex)for(const [node,bySelector] of byNode){
  const entries=[...bySelector.values()];
  for(let i=0;i<entries.length;i++)for(let j=i+1;j<entries.length;j++){
   const a=entries[i],b=entries[j];if(cssRuleKey(a)===cssRuleKey(b))continue;
   if(a.value===b.value&&!!a.important===!!b.important)continue;
   const [ka,kb]=sortedPair(selectorKey(a),selectorKey(b)),key=JSON.stringify([property,ka,kb]);
   if(!overlapMap.has(key))overlapMap.set(key,{property,first:a,second:b,nodes:new Set()});
   overlapMap.get(key).nodes.add(node);
  }
 }
 const possibleOverlaps=[...overlapMap.values()].map(({property,first:a,second:b,nodes})=>{
  const samePseudoTarget=pseudoKey(a)===pseudoKey(b),sameConditions=conditionKey(a)===conditionKey(b),sameValue=a.value===b.value;
  const priorityOnly=sameValue&&!!a.important!==!!b.important;
  const classification=priorityOnly?"priority-difference":samePseudoTarget&&sameConditions?"cascade-candidate":!samePseudoTarget&&!sameConditions?"conditional-and-pseudo-overlap-unresolved":!samePseudoTarget?"different-pseudo-target":"conditional-overlap-unresolved";
  const shared=[...nodes];
  return{property,items:[a,b],sharedElementCount:shared.length,sampleElements:shared.slice(0,5).map(node=>({tag:String(node?.tagName||"").toLowerCase(),id:node?.id||"",classes:Array.from(node?.classList||[]).slice(0,6)})),samePseudoTarget,sameConditions,sameValue,priorityOnly,importantDifference:!!a.important!==!!b.important,specificityComparable:(a.origin||"author-stylesheet")===(b.origin||"author-stylesheet"),specificityComparison:(a.origin||"author-stylesheet")===(b.origin||"author-stylesheet")?compareSpec(a,b):null,firstOrigin:a.origin||"author-stylesheet",secondOrigin:b.origin||"author-stylesheet",sourceOrderComparison:(Number(a.sourceOrder)||0)-(Number(b.sourceOrder)||0),classification,cascadeWinner:"not-inferred",reason:priorityOnly?"مقدار یکسان است اما اولویت !important متفاوت است.":samePseudoTarget&&sameConditions?"دو مقدار متفاوت روی عنصر و هدف یکسان و در شرایط ثبت‌شده یکسان دیده شده‌اند؛ نتیجه نهایی Cascade به origin، layer، specificity و ترتیب وابسته است.":"شرایط یا هدف pseudo یکسان نیست؛ امکان هم‌زمانی و نتیجه Cascade بدون ارزیابی محیط کامل قطعی نیست."};
 });
 return{exactDuplicateRules,sharedDeclarations,possibleOverlaps,metrics:{declarationCount:rows.length,distinctRuleCount:rules.length,sharedDeclarationGroupCount:sharedDeclarations.length,possibleOverlapPairCount:possibleOverlaps.length,exactDuplicateRuleGroupCount:exactDuplicateRules.length}};
}
root.CSS_ANALYSIS_MODEL=analyzeDeclarationRelationships;
})(window);
