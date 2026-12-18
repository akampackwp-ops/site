'use strict';
const crypto=require('node:crypto');
const COLLECTION=/^[a-z][a-z0-9._-]{0,63}$/;
const MAX_RECORDS=100000;
function iso(value){return typeof value==='string'&&Number.isFinite(Date.parse(value));}
function stable(value){
 if(value===null)return 'null';
 if(typeof value==='string'||typeof value==='boolean')return JSON.stringify(value);
 if(typeof value==='number'&&Number.isFinite(value))return JSON.stringify(value);
 if(Array.isArray(value))return '['+value.map(stable).join(',')+']';
 if(typeof value!=='object'||Object.getPrototypeOf(value)!==Object.prototype)throw new Error('مقدار غیر JSON در snapshot وجود دارد.');
 const keys=Object.keys(value).sort();
 return '{'+keys.map(k=>JSON.stringify(k)+':'+stable(value[k])).join(',')+'}';
}
function normalizeRecord(record,side){
 if(!record||typeof record!=='object'||Array.isArray(record)||typeof record.id!=='string'||!record.id.length||record.id.length>191||!['active','deleted'].includes(record.state)||!record.data||typeof record.data!=='object'||Array.isArray(record.data))throw new Error('رکورد '+side+' معتبر نیست.');
 if(record.revision!==undefined&&(typeof record.revision!=='string'||!record.revision.length||record.revision.length>255))throw new Error('revision رکورد '+side+' معتبر نیست.');
 if(record.state==='deleted'){
  if(Object.keys(record.data).length||!iso(record.deletedAt)||typeof record.revision!=='string'||!record.revision.length)throw new Error('tombstone '+side+' باید data خالی، revision و deletedAt معتبر داشته باشد.');
 }else if(record.deletedAt!==undefined&&record.deletedAt!==null)throw new Error('رکورد فعال نمی‌تواند deletedAt داشته باشد.');
 let dataHash;
 try{dataHash=crypto.createHash('sha256').update(stable(record.state==='active'?record.data:null)).digest('hex');}catch{throw new Error('محتوای رکورد '+side+' قابل fingerprint نیست.');}
 return{id:record.id,state:record.state,data:record.data,revision:record.revision??null,deletedAt:record.deletedAt??null,fingerprint:crypto.createHash('sha256').update(record.state+'\n'+dataHash).digest('hex')};
}
function snapshotMap(records,side){
 if(!Array.isArray(records)||records.length>MAX_RECORDS)throw new Error('snapshot '+side+' معتبر یا بیش از حد بزرگ است.');
 const map=new Map();
 for(const input of records){const r=normalizeRecord(input,side);if(map.has(r.id))throw new Error('شناسه تکراری در snapshot '+side+': '+r.id);map.set(r.id,r);}
 return map;
}
function compareDataSnapshots({base,local,remote}){
 const b=snapshotMap(base,'baseline'),l=snapshotMap(local,'local'),r=snapshotMap(remote,'remote');
 const ids=[...new Set([...b.keys(),...l.keys(),...r.keys()])].sort();
 const results=[];
 for(const id of ids){
  const before=b.get(id),left=l.get(id),right=r.get(id);
  let status,reason;
  if(!before){
   if(!left&&!right)continue;
   if(left&&!right){status=left.state==='deleted'?'conflict':'local-only-create';reason=left.state==='deleted'?'unbased-local-tombstone':'record-not-in-baseline';}
   else if(!left&&right){status=right.state==='deleted'?'conflict':'remote-only-create';reason=right.state==='deleted'?'unbased-remote-tombstone':'record-not-in-baseline';}
   else if(left.fingerprint===right.fingerprint&&left.state==='active'){status='same-create';reason='both-created-identical';}
   else if(left.state==='deleted'||right.state==='deleted'){status='conflict';reason='unbased-tombstone';}
   else{status='conflict';reason='concurrent-create-different';}
  }else if(!left||!right){status='incomplete';reason=!left&&!right?'missing-on-both-sides-without-tombstone':!left?'local-record-missing-without-tombstone':'remote-record-missing-without-tombstone';}
  else{
   const lc=left.fingerprint!==before.fingerprint,rc=right.fingerprint!==before.fingerprint;
   if(!lc&&!rc){status='unchanged';reason='no-side-changed';}
   else if(lc&&!rc){status='local-only-change';reason=left.state==='deleted'?'local-tombstone':'local-content-change';}
   else if(!lc&&rc){status='remote-only-change';reason=right.state==='deleted'?'remote-tombstone':'remote-content-change';}
   else if(left.fingerprint===right.fingerprint){status='same-change';reason=left.state==='deleted'?'both-deleted-identically':'both-changed-identically';}
   else if(left.state==='deleted'&&right.state==='active'){status='conflict';reason='local-delete-vs-remote-modify';}
   else if(left.state==='active'&&right.state==='deleted'){status='conflict';reason='local-modify-vs-remote-delete';}
   else{status='conflict';reason='concurrent-different-changes';}
  }
  results.push({recordId:id,status,reason,baseRevision:before?.revision??null,localRevision:left?.revision??null,remoteRevision:right?.revision??null,localState:left?.state??'missing',remoteState:right?.state??'missing'});
 }
 const counts={};for(const item of results)counts[item.status]=(counts[item.status]||0)+1;
 return{readOnly:true,physicalDeleteEnabled:false,results,counts,conflictCount:counts.conflict||0,incompleteCount:counts.incomplete||0};
}
function validateTombstone(record,side='remote'){
 const normalized=normalizeRecord(record,side);
 if(normalized.state!=='deleted')throw new Error('رکورد موردنظر tombstone نیست.');
 return normalized;
}
function inspectTombstones(records){
 if(!Array.isArray(records))throw new Error('فهرست رکوردها معتبر نیست.');
 const tombstones=records.filter(r=>r?.state==='deleted').map(r=>validateTombstone(r));
 return{count:tombstones.length,recordIds:tombstones.map(r=>r.id),physicalDeleteEnabled:false,retention:'retain-until-explicit-local-apply'};
}
module.exports={compareDataSnapshots,validateTombstone,inspectTombstones,normalizeRecord,MAX_RECORDS};
