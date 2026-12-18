'use strict';
const NAME=/^[a-z][a-z0-9._-]{0,63}$/;
function publicCollections(collections){
 if(!Array.isArray(collections))throw new Error('فهرست collectionها معتبر نیست.');
 return collections.map(c=>({name:c.name,label:typeof c.label==='string'?c.label:c.name,syncDirection:c.syncDirection,readableFields:[...c.readableFields],writableFields:[...c.writableFields],maxRecordBytes:c.maxRecordBytes,maxBatchOperations:c.maxBatchOperations,supportsDelete:c.supportsDelete,pullEnabled:c.syncDirection==='pull-only'||c.syncDirection==='bidirectional'}));
}
function normalizeSelection(collections,selected){
 if(!Array.isArray(selected)||selected.length>200)throw new Error('انتخاب collectionها معتبر نیست.');
 const available=new Map(collections.map(c=>[c.name,c]));const seen=new Set(),result=[];
 for(const name of selected){if(typeof name!=='string'||!NAME.test(name)||seen.has(name))throw new Error('نام collection انتخاب‌شده تکراری یا نامعتبر است.');const c=available.get(name);if(!c)throw new Error('collection انتخاب‌شده در allowlist فعلی سایت وجود ندارد: '+name);if(!['pull-only','bidirectional'].includes(c.syncDirection))throw new Error('این collection برای دریافت داده مجاز نیست: '+name);seen.add(name);result.push(name);}
 return result.sort();
}
module.exports={publicCollections,normalizeSelection};
