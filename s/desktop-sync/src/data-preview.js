'use strict';
const {compareDataSnapshots}=require('./data-conflict');
function buildDataPreview({baseline,remote}){
 if(!Array.isArray(baseline)||!Array.isArray(remote)||remote.length>200)throw new Error('ورودی پیش‌نمایش داده معتبر نیست.');
 const remoteIds=new Set();
 for(const record of remote){if(!record||typeof record.id!=='string'||remoteIds.has(record.id))throw new Error('شناسه تکراری یا نامعتبر در صفحه ریموت.');remoteIds.add(record.id);}
 const baselineById=new Map(baseline.map(record=>[record.id,record]));
 const matched=remote.map(record=>baselineById.get(record.id)).filter(Boolean);
 const comparison=compareDataSnapshots({base:matched,local:matched,remote});
 const records=comparison.results.map(result=>{
  const remoteRecord=remote.find(record=>record.id===result.recordId);
  return{...result,remoteDataPreview:remoteRecord?JSON.stringify(remoteRecord.data).slice(0,1200):'',remoteDeletedAt:remoteRecord?.deletedAt??null};
 });
 const counts={};for(const item of records)counts[item.status]=(counts[item.status]||0)+1;
 return{readOnly:true,applyEnabled:false,physicalDeleteEnabled:false,baselineRecordsMatched:matched.length,remoteRecords:remote.length,counts,conflictCount:counts.conflict||0,records};
}
module.exports={buildDataPreview};
