(function(root){
"use strict";
function analyzeDeclarationRelationships(declarations){
 const rows=Array.isArray(declarations)?declarations:[];
 const elementOverlap=(a,b)=>Array.isArray(a.elements)&&Array.isArray(b.elements)&&a.elements.some(node=>b.elements.includes(node));
 const ruleKey=d=>String(d.ruleId)+"|"+String(d.selector||"");
 const byRule=new Map();
 for(const d of rows){const key=ruleKey(d);if(!byRule.has(key))byRule.set(key,[]);byRule.get(key).push(d);}
 const exactMap=new Map();
 for(const items of byRule.values()){
  const first=items[0];
  const decls=items.map(d=>[d.property,d.value,!!d.important]).sort((a,b)=>JSON.stringify(a).localeCompare(JSON.stringify(b)));
  const signature=JSON.stringify([first.selector,first.conditions||[],first.pseudoTarget||"element",first.pseudoStates||[],decls]);
  if(!exactMap.has(signature))exactMap.set(signature,[]);
  exactMap.get(signature).push(...items);
 }
 const exactDuplicateRules=[...exactMap.values()].filter(items=>new Set(items.map(ruleKey)).size>1).map(items=>({
  selector:items[0].selector,conditions:items[0].conditions||[],pseudoTarget:items[0].pseudoTarget||"element",pseudoStates:items[0].pseudoStates||[],
  declarations:items.filter((d,i,a)=>a.findIndex(x=>ruleKey(x)===ruleKey(d)&&x.property===d.property)===i).map(d=>({property:d.property,value:d.value,important:!!d.important})),
  ruleIds:[...new Set(items.map(d=>d.ruleId))],selectors:[...new Set(items.map(d=>d.selector))],
  classification:"exact-selector-full-declaration-set-condition-duplicate",confidence:"high"
 }));
 const groups=new Map();
 for(const d of rows){const key=JSON.stringify([d.property,d.value,!!d.important]);if(!groups.has(key))groups.set(key,[]);groups.get(key).push(d);}
 const sharedDeclarations=[...groups.values()].map(items=>{
  const pairs=[];
  for(let i=0;i<items.length;i++)for(let j=i+1;j<items.length;j++){
   const a=items[i],b=items[j];if(ruleKey(a)===ruleKey(b))continue;
   if(elementOverlap(a,b))pairs.push({firstRuleId:a.ruleId,secondRuleId:b.ruleId,firstSelector:a.selector,secondSelector:b.selector,sharedElements:a.elements.filter(node=>b.elements.includes(node)).length});
  }
  return{property:items[0].property,value:items[0].value,important:!!items[0].important,items,distinctRules:new Set(items.map(ruleKey)).size,overlapPairs:pairs};
 }).filter(group=>group.distinctRules>1);
 const possibleOverlaps=[];
 for(let i=0;i<rows.length;i++)for(let j=i+1;j<rows.length;j++){
  const a=rows[i],b=rows[j];if(a.property!==b.property||ruleKey(a)===ruleKey(b))continue;
  if(a.value===b.value&&!!a.important===!!b.important)continue;
  if(!elementOverlap(a,b))continue;
  const samePseudoTarget=(a.pseudoTarget||"element")===(b.pseudoTarget||"element")&&JSON.stringify(a.pseudoStates||[])===JSON.stringify(b.pseudoStates||[]);
  const sameConditions=JSON.stringify(a.conditions||[])===JSON.stringify(b.conditions||[]);
  const shared=a.elements.filter(node=>b.elements.includes(node));
  possibleOverlaps.push({
   property:a.property,items:[a,b],sharedElementCount:shared.length,
   sampleElements:shared.slice(0,5).map(node=>({tag:String(node?.tagName||"").toLowerCase(),id:node?.id||"",classes:Array.from(node?.classList||[]).slice(0,6)})),
   samePseudoTarget,sameConditions,
   classification:samePseudoTarget&&sameConditions?"cascade-candidate":"non-equivalent-target-or-condition",
   cascadeWinner:"not-inferred",
   reason:samePseudoTarget&&sameConditions?"هر دو declaration روی عنصر و هدف یکسان در شرایط ثبت‌شده منطبق‌اند؛ برنده cascade بدون بررسی کامل origin و layer تعیین نمی‌شود.":"هدف pseudo یا شرایط یکسان نیست؛ تعارض مستقیم cascade محسوب نمی‌شود."
  });
 }
 return{exactDuplicateRules,sharedDeclarations,possibleOverlaps};
}
root.CSS_ANALYSIS_MODEL=analyzeDeclarationRelationships;
})(window);
