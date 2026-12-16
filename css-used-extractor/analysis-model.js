(function(root){
"use strict";
function analyzeDeclarationRelationships(declarations){
 const rows=Array.isArray(declarations)?declarations:[];
 const normalizeArray=value=>Array.isArray(value)?value:[];
 const ruleKey=d=>JSON.stringify([d.source||"",d.ruleId??null,d.selector||"",normalizeArray(d.conditions),d.pseudoTarget||"element",normalizeArray(d.pseudoStates)]);
 const elementSet=d=>Array.isArray(d.elements)?d.elements:[];
 const pairKey=(a,b)=>{const x=ruleKey(a),y=ruleKey(b);return x<y?x+"::"+y:y+"::"+x;};
 const specificityCompare=(a,b)=>{const x=normalizeArray(a.specificity),y=normalizeArray(b.specificity);for(let i=0;i<3;i++){const diff=(Number(x[i])||0)-(Number(y[i])||0);if(diff)return diff;}return 0;};
 const conditionKey=d=>JSON.stringify(normalizeArray(d.conditions));
 const pseudoKey=d=>JSON.stringify([d.pseudoTarget||"element",normalizeArray(d.pseudoStates)]);
 const byRule=new Map();
 for(const d of rows){const key=ruleKey(d);if(!byRule.has(key))byRule.set(key,[]);byRule.get(key).push(d);}
 const exactMap=new Map();
 for(const items of byRule.values()){
  const first=items[0];
  const decls=items.map(d=>[d.property,d.value,!!d.important]).sort((a,b)=>JSON.stringify(a).localeCompare(JSON.stringify(b)));
  const signature=JSON.stringify([first.selector,normalizeArray(first.conditions),first.pseudoTarget||"element",normalizeArray(first.pseudoStates),decls]);
  if(!exactMap.has(signature))exactMap.set(signature,[]);
  exactMap.get(signature).push({key:ruleKey(first),items});
 }
 const exactDuplicateRules=[...exactMap.entries()].filter(([,rules])=>rules.length>1).map(([signature,rules])=>{
  const first=rules[0].items[0];
  const declarations=first?rules[0].items.map(d=>({property:d.property,value:d.value,important:!!d.important})): [];
  return{selector:first?.selector||"",conditions:normalizeArray(first?.conditions),pseudoTarget:first?.pseudoTarget||"element",pseudoStates:normalizeArray(first?.pseudoStates),declarations,ruleIds:[...new Set(rules.map(rule=>rule.items[0].ruleId))],sources:[...new Set(rules.map(rule=>rule.items[0].source||""))],selectors:[...new Set(rules.map(rule=>rule.items[0].selector||""))],ruleCount:rules.length,classification:"exact-selector-full-declaration-set-condition-duplicate",confidence:"high"};
 });
 const sharedMap=new Map();
 for(const d of rows){
  const key=JSON.stringify([d.property,d.value,!!d.important]);
  if(!sharedMap.has(key))sharedMap.set(key,{property:d.property,value:d.value,important:!!d.important,items:new Map(),elementRules:new Map()});
  const group=sharedMap.get(key),rk=ruleKey(d);
  group.items.set(rk,d);
  for(const node of elementSet(d)){if(!group.elementRules.has(node))group.elementRules.set(node,new Set());group.elementRules.get(node).add(rk);}
 }
 const sharedDeclarations=[];
 for(const group of sharedMap.values()){
  if(group.items.size<2)continue;
  const pairCounts=new Map(),lookup=new Map([...group.items].map(([key,d])=>[key,d]));
  for(const [node,keys] of group.elementRules){const list=[...keys];for(let i=0;i<list.length;i++)for(let j=i+1;j<list.length;j++){const key=list[i]<list[j]?list[i]+"::"+list[j]:list[j]+"::"+list[i];pairCounts.set(key,(pairCounts.get(key)||0)+1);}}
  const overlapPairs=[...pairCounts].map(([key,sharedElements])=>{const [a,b]=key.split("::");const first=lookup.get(a),second=lookup.get(b);return{firstRuleId:first?.ruleId,secondRuleId:second?.ruleId,firstSelector:first?.selector,secondSelector:second?.selector,sharedElements,firstSource:first?.source,secondSource:second?.source};});
  sharedDeclarations.push({property:group.property,value:group.value,important:group.important,items:[...group.items.values()],distinctRules:group.items.size,overlapPairs});
 }
 const overlapIndex=new Map();
 for(const d of rows){if(!overlapIndex.has(d.property))overlapIndex.set(d.property,new Map());const byElement=overlapIndex.get(d.property);for(const node of elementSet(d)){if(!byElement.has(node))byElement.set(node,new Map());byElement.get(node).set(ruleKey(d),d);}}
 const overlapPairs=new Map();
 for(const [property,byElement] of overlapIndex){
  for(const [node,byRuleKey] of byElement){
   const entries=[...byRuleKey.values()];
   for(let i=0;i<entries.length;i++)for(let j=i+1;j<entries.length;j++){
    const a=entries[i],b=entries[j];if(ruleKey(a)===ruleKey(b))continue;
    if(a.value===b.value&&!!a.important===!!b.important)continue;
    const key=pairKey(a,b);
    if(!overlapPairs.has(key))overlapPairs.set(key,{property,first:a,second:b,nodes:new Set()});
    overlapPairs.get(key).nodes.add(node);
   }
  }
 }
 const possibleOverlaps=[...overlapPairs.values()].map(({property,first:a,second:b,nodes})=>{
  const samePseudoTarget=pseudoKey(a)===pseudoKey(b),sameConditions=conditionKey(a)===conditionKey(b);
  const sameValue=a.value===b.value,priorityOnly=sameValue&&!!a.important!==!!b.important;
  const classification=priorityOnly?"priority-difference":samePseudoTarget&&sameConditions?"cascade-candidate":!samePseudoTarget&&!sameConditions?"conditional-and-pseudo-overlap-unresolved":!samePseudoTarget?"different-pseudo-target":"conditional-overlap-unresolved";
  const shared=[...nodes];
  return{property,items:[a,b],sharedElementCount:shared.length,sampleElements:shared.slice(0,5).map(node=>({tag:String(node?.tagName||"").toLowerCase(),id:node?.id||"",classes:Array.from(node?.classList||[]).slice(0,6)})),samePseudoTarget,sameConditions,sameValue,priorityOnly,importantDifference:!!a.important!==!!b.important,specificityComparison:specificityCompare(a,b),sourceOrderComparison:(Number(a.sourceOrder)||0)-(Number(b.sourceOrder)||0),classification,cascadeWinner:"not-inferred",reason:priorityOnly?"مقدار یکسان است اما اولویت !important متفاوت است.":samePseudoTarget&&sameConditions?"دو مقدار متفاوت روی عنصر و هدف یکسان و در شرایط ثبت‌شده یکسان دیده شده‌اند؛ نتیجه نهایی Cascade به origin، layer، specificity و ترتیب وابسته است.":"شرایط یا هدف pseudo یکسان نیست؛ امکان هم‌زمانی و نتیجه Cascade بدون ارزیابی محیط کامل قطعی نیست."};
 });
 return{exactDuplicateRules,sharedDeclarations,possibleOverlaps,metrics:{declarationCount:rows.length,distinctRuleCount:byRule.size,sharedDeclarationGroupCount:sharedDeclarations.length,possibleOverlapPairCount:possibleOverlaps.length,exactDuplicateRuleGroupCount:exactDuplicateRules.length}};
}
root.CSS_ANALYSIS_MODEL=analyzeDeclarationRelationships;
})(window);
