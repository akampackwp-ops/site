'use strict';
const fs=require('node:fs/promises');
const path=require('node:path');
const crypto=require('node:crypto');
const {randomUUID,randomBytes,createHash}=crypto;
const VERSION=1,MAX_BATCHES=500,MAX_PAGES=2000,MAX_BATCH_BYTES=5*1024*1024,MAX_RECORD_BYTES=1024*1024,MAX_OPERATIONS=100,MAX_PAGE_RECORDS=200;
const UUID=/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const COLLECTION=/^[a-z][a-z0-9._-]{0,63}$/;
const HASH=/^[a-f0-9]{64}$/;
function digest(value){return createHash('sha256').update(value).digest('hex');}
function profileKey(id){if(typeof id!=='string'||!id||id.length>64)throw new Error('شناسه سایت معتبر نیست.');return digest(id);}
function jsonBytes(value){let text;try{text=JSON.stringify(value);}catch{throw new Error('داده صف قابل تبدیل به JSON نیست.');}if(typeof text!=='string')throw new Error('داده صف معتبر نیست.');return Buffer.byteLength(text,'utf8');}
function iso(value){const d=new Date(value);return Number.isFinite(d.getTime())&&typeof value==='string';}
function validateBatch(batch){
 if(!batch||typeof batch!=='object'||Array.isArray(batch)||!UUID.test(batch.batchId||'')||!UUID.test(batch.clientId||'')||!Array.isArray(batch.operations)||batch.operations.length<1||batch.operations.length>MAX_OPERATIONS)throw new Error('ساختار batch داده معتبر نیست.');
 const seen=new Set();
 for(const op of batch.operations){
  if(!op||typeof op!=='object'||Array.isArray(op)||!UUID.test(op.operationId||'')||!COLLECTION.test(op.collection||'')||typeof op.recordId!=='string'||!op.recordId.length||op.recordId.length>191||!['upsert','delete'].includes(op.action)||(op.expectedRevision!==null&&(typeof op.expectedRevision!=='string'||op.expectedRevision.length>255)))throw new Error('یکی از عملیات batch داده معتبر نیست.');
  if(seen.has(op.operationId))throw new Error('شناسه عملیات در یک batch تکراری است.');seen.add(op.operationId);
  if(op.action==='upsert'&&(!op.data||typeof op.data!=='object'||Array.isArray(op.data)))throw new Error('داده upsert باید یک شیء JSON باشد.');
  if(op.action==='delete'&&Object.prototype.hasOwnProperty.call(op,'data'))throw new Error('عملیات حذف نباید payload داده داشته باشد.');
  if(op.action==='upsert'&&jsonBytes(op.data)>MAX_RECORD_BYTES)throw new Error('اندازه یک رکورد از سقف قرارداد بیشتر است.');
 }
 if(jsonBytes(batch)>MAX_BATCH_BYTES)throw new Error('اندازه batch از سقف ۵ مگابایت بیشتر است.');
 return batch;
}
function validatePage(page){
 if(!page||typeof page!=='object'||Array.isArray(page)||page.apiVersion!=='1.0'||!COLLECTION.test(page.collection||'')||typeof page.snapshotRevision!=='string'||!page.snapshotRevision.length||page.snapshotRevision.length>255||!Array.isArray(page.records)||page.records.length>MAX_PAGE_RECORDS||(page.nextCursor!==null&&(typeof page.nextCursor!=='string'||page.nextCursor.length>2048)))throw new Error('ساختار صفحه دریافتی API معتبر نیست.');
 const ids=new Set();
 for(const record of page.records){
  if(!record||typeof record!=='object'||Array.isArray(record)||typeof record.id!=='string'||!record.id.length||record.id.length>191||typeof record.revision!=='string'||!record.revision.length||record.revision.length>255||!iso(record.updatedAt)||!['active','deleted'].includes(record.state)||!record.data||typeof record.data!=='object'||Array.isArray(record.data))throw new Error('یکی از رکوردهای صفحه API معتبر نیست.');
  if(record.state==='deleted'&&(Object.keys(record.data).length||typeof record.deletedAt!=='string'||!iso(record.deletedAt)||typeof record.revision!=='string'||!record.revision.length))throw new Error('رکورد tombstone باید data خالی، revision و deletedAt معتبر داشته باشد.');
  if(record.state==='active'&&record.deletedAt!==undefined&&record.deletedAt!==null)throw new Error('رکورد فعال نمی‌تواند deletedAt داشته باشد.');
  if(ids.has(record.id))throw new Error('شناسه رکورد در یک صفحه تکراری است.');ids.add(record.id);
  if(jsonBytes(record)>MAX_RECORD_BYTES)throw new Error('اندازه یک رکورد دریافتی از سقف قرارداد بیشتر است.');
 }
 if(jsonBytes(page)>MAX_BATCH_BYTES)throw new Error('اندازه صفحه دریافتی از سقف ۵ مگابایت بیشتر است.');
 return page;
}
function createDataSyncStore({directory,adapter,clock=()=>Date.now(),leaseMs=120000}){
 if(typeof directory!=='string'||!path.isAbsolute(directory))throw new Error('مسیر مخزن صف داده باید absolute باشد.');
 if(!adapter||typeof adapter.isAvailable!=='function'||typeof adapter.encrypt!=='function'||typeof adapter.decrypt!=='function')throw new Error('سرویس رمزنگاری مخزن صف داده معتبر نیست.');
 const locks=new Map();
 function withLock(key,fn){const previous=locks.get(key)||Promise.resolve();let release;const current=new Promise(resolve=>release=resolve);locks.set(key,current);return previous.then(fn).finally(()=>{release();if(locks.get(key)===current)locks.delete(key);});}
 function fileFor(id){return path.join(directory,profileKey(id)+'.json');}
 function empty(){return{version:VERSION,outbox:[],inbox:[],idempotencyLedger:[],inboxLedger:[],cursors:{}};}
 function validateState(s){
  if(!s||typeof s!=='object'||Array.isArray(s)||s.version!==VERSION||!Array.isArray(s.outbox)||!Array.isArray(s.inbox)||!Array.isArray(s.idempotencyLedger)||!Array.isArray(s.inboxLedger)||!s.cursors||typeof s.cursors!=='object'||Array.isArray(s.cursors))throw new Error('مخزن صف داده خراب یا دارای نسخه پشتیبانی‌نشده است؛ هیچ داده‌ای بازنویسی نشد.');
  if(s.outbox.length>MAX_BATCHES||s.inbox.length>MAX_PAGES)throw new Error('تعداد ورودی‌های مخزن صف داده از حد مجاز بیشتر است.');
  const batchIds=new Set(),idem=new Set(),pageIds=new Set();
  for(const e of s.outbox){
   if(!e||!UUID.test(e.batchId||'')||! /^[a-f0-9]{64}$/.test(e.idempotencyKey||'')||!HASH.test(e.payloadHash||'')||!['queued','sending','applied','conflict','failed'].includes(e.status)||!Number.isSafeInteger(e.attempts)||e.attempts<0||typeof e.createdAt!=='string'||typeof e.updatedAt!=='string'||(e.ciphertext!==null&&typeof e.ciphertext!=='string'))throw new Error('یک ورودی outbox خراب است؛ مخزن دست‌نخورده باقی ماند.');
   if(batchIds.has(e.batchId)||idem.has(e.idempotencyKey))throw new Error('شناسه یا idempotency key تکراری در outbox وجود دارد.');if(['queued','sending'].includes(e.status)&&typeof e.ciphertext!=='string')throw new Error('payload یک batch فعال در outbox موجود نیست.');if(e.status==='sending'&&!Number.isFinite(e.leaseUntil))throw new Error('lease یک batch در حال ارسال معتبر نیست.');batchIds.add(e.batchId);idem.add(e.idempotencyKey);
  }
  for(const e of s.inbox){
   if(!e||! /^[a-f0-9]{32}$/.test(e.pageId||'')||!COLLECTION.test(e.collection||'')||!HASH.test(e.payloadHash||'')||!['pending','applied'].includes(e.status)||(e.ciphertext!==null&&typeof e.ciphertext!=='string'))throw new Error('یک ورودی inbox خراب است؛ مخزن دست‌نخورده باقی ماند.');
   if(pageIds.has(e.pageId))throw new Error('شناسه صفحه تکراری در inbox وجود دارد.');if(e.status==='pending'&&typeof e.ciphertext!=='string')throw new Error('payload صفحه pending در inbox موجود نیست.');pageIds.add(e.pageId);
  }
  for(const e of s.idempotencyLedger){if(!e||!UUID.test(e.batchId||'')||!HASH.test(e.payloadHash||'')||! /^[a-f0-9]{64}$/.test(e.idempotencyKey||'')||!['applied','conflict','failed'].includes(e.status)||batchIds.has(e.batchId)||idem.has(e.idempotencyKey))throw new Error('ledger مربوط به idempotency خراب است.');batchIds.add(e.batchId);idem.add(e.idempotencyKey);}
  for(const e of s.inboxLedger){if(!e||! /^[a-f0-9]{32}$/.test(e.pageId||'')||!COLLECTION.test(e.collection||'')||!HASH.test(e.payloadHash||'')||e.status!=='applied'||pageIds.has(e.pageId))throw new Error('ledger مربوط به inbox خراب است.');pageIds.add(e.pageId);}
  for(const [collection,c] of Object.entries(s.cursors))if(!COLLECTION.test(collection)||!c||typeof c.snapshotRevision!=='string'||!c.snapshotRevision.length||c.snapshotRevision.length>255||(c.nextCursor!==null&&(typeof c.nextCursor!=='string'||c.nextCursor.length>2048))||! /^[a-f0-9]{32}$/.test(c.lastPageId||'')||!iso(c.updatedAt))throw new Error('وضعیت cursor در مخزن معتبر نیست.');
  return s;
 }
 async function load(id){let s;try{s=JSON.parse(await fs.readFile(fileFor(id),'utf8'));}catch(e){if(e.code==='ENOENT')return empty();if(e instanceof SyntaxError)throw new Error('فایل صف داده خراب است؛ برای جلوگیری از حذف داده‌ها ذخیره‌سازی متوقف شد.');throw e;}return validateState(s);}
 async function save(id,s){validateState(s);await fs.mkdir(directory,{recursive:true,mode:0o700});const file=fileFor(id),tmp=file+'.tmp-'+randomUUID();try{await fs.writeFile(tmp,JSON.stringify(s,null,2),{flag:'wx',mode:0o600});await fs.rename(tmp,file);}catch(e){await fs.rm(tmp,{force:true}).catch(()=>{});throw e;}}
 function encrypt(value){if(!adapter.isAvailable())throw new Error('رمزنگاری امن سیستم‌عامل در دسترس نیست؛ داده در صف ذخیره نشد.');try{return adapter.encrypt(JSON.stringify(value));}catch{throw new Error('رمزگذاری payload صف داده ناموفق بود؛ هیچ درخواست شبکه‌ای انجام نشد.');}}
 function decrypt(ciphertext,expectedHash){if(!adapter.isAvailable())throw new Error('رمزنگاری امن سیستم‌عامل در دسترس نیست؛ payload صف داده قابل بازیابی نیست.');let value;try{const raw=adapter.decrypt(ciphertext);if(digest(raw)!==expectedHash)throw Error();value=JSON.parse(raw);}catch{throw new Error('صحت یا رمزگشایی payload صف داده تأیید نشد؛ عملیات متوقف شد.');}return value;}
 function trimOutbox(s){while(s.outbox.length>=MAX_BATCHES){const i=s.outbox.findIndex(e=>['applied','conflict','failed'].includes(e.status));if(i<0)throw new Error('ظرفیت outbox پر است؛ عملیات معلقی حذف نشد.');const [e]=s.outbox.splice(i,1);s.idempotencyLedger.push({batchId:e.batchId,payloadHash:e.payloadHash,idempotencyKey:e.idempotencyKey,status:e.status,createdAt:e.createdAt,updatedAt:e.updatedAt});}}
 function trimInbox(s){while(s.inbox.length>=MAX_PAGES){const i=s.inbox.findIndex(e=>e.status==='applied');if(i<0)throw new Error('ظرفیت inbox پر است؛ صفحه تأییدنشده حذف نشد.');const [e]=s.inbox.splice(i,1);s.inboxLedger.push({pageId:e.pageId,collection:e.collection,payloadHash:e.payloadHash,status:'applied'});}}
 const summary=e=>({batchId:e.batchId,idempotencyKey:e.idempotencyKey,status:e.status,attempts:e.attempts,createdAt:e.createdAt,updatedAt:e.updatedAt,nextAttemptAt:e.nextAttemptAt||null,lastErrorCode:e.lastErrorCode||null});
 async function enqueueOutbox(profileId,batch){
  validateBatch(batch);const raw=JSON.stringify(batch),hash=digest(raw),id=profileKey(profileId);
  return withLock(id,async()=>{const s=await load(profileId),existing=s.outbox.find(e=>e.batchId===batch.batchId),archived=s.idempotencyLedger.find(e=>e.batchId===batch.batchId);if(existing||archived){const prior=existing||archived;if(prior.payloadHash!==hash)throw new Error('batchId قبلاً با payload متفاوت ثبت شده است؛ idempotency conflict.');return{...(existing?summary(existing):{batchId:archived.batchId,idempotencyKey:archived.idempotencyKey,status:archived.status}),duplicate:true,archived:!existing};}
   trimOutbox(s);const now=new Date(clock()).toISOString(),entry={batchId:batch.batchId,idempotencyKey:randomBytes(32).toString('hex'),payloadHash:hash,ciphertext:encrypt(batch),status:'queued',attempts:0,createdAt:now,updatedAt:now,nextAttemptAt:clock(),leaseUntil:null,lastErrorCode:null};s.outbox.push(entry);await save(profileId,s);return{...summary(entry),duplicate:false};
  });
 }
 async function claimOutbox(profileId,batchId){
  const id=profileKey(profileId);return withLock(id,async()=>{const s=await load(profileId),e=s.outbox.find(x=>x.batchId===batchId);if(!e)throw new Error('batch موردنظر در outbox پیدا نشد.');
   const now=clock();if(e.status==='sending'&&e.leaseUntil<=now){e.status='queued';e.leaseUntil=null;e.nextAttemptAt=now;}
   if(e.status!=='queued'||e.nextAttemptAt>now)return null;
   const payload=decrypt(e.ciphertext,e.payloadHash);e.status='sending';e.attempts++;e.leaseUntil=now+leaseMs;e.updatedAt=new Date(now).toISOString();await save(profileId,s);
   return{batchId:e.batchId,idempotencyKey:e.idempotencyKey,payload,attempt:e.attempts,leaseUntil:e.leaseUntil};
  });
 }
 async function recoverInflight(profileId){
  const id=profileKey(profileId);return withLock(id,async()=>{const s=await load(profileId);let count=0;const now=clock();for(const e of s.outbox)if(e.status==='sending'){e.status='queued';e.leaseUntil=null;e.nextAttemptAt=now;e.updatedAt=new Date(now).toISOString();count++;}if(count)await save(profileId,s);return{recovered:count};});
 }
 async function settleOutbox(profileId,batchId,outcome){
  if(!outcome||!['applied','conflict','retryable','failed'].includes(outcome.status))throw new Error('نتیجه پردازش batch معتبر نیست.');
  const id=profileKey(profileId);return withLock(id,async()=>{const s=await load(profileId),e=s.outbox.find(x=>x.batchId===batchId);if(!e||e.status!=='sending')throw new Error('batch در وضعیت ارسال نیست و نتیجه نمی‌تواند ثبت شود.');
   const now=clock();e.updatedAt=new Date(now).toISOString();e.leaseUntil=null;
   if(outcome.status==='applied'){
    if(outcome.result?.status!=='applied'||outcome.result?.atomic!==true||outcome.result?.batchId!==batchId)throw new Error('پاسخ موفق سرور اتمیک یا منطبق با batch نیست.');
    e.status='applied';e.ciphertext=null;e.committedAt=iso(outcome.result.committedAt)?outcome.result.committedAt:null;e.resultHash=digest(JSON.stringify(outcome.result));
   }else if(outcome.status==='conflict'){e.status='conflict';e.lastErrorCode='REVISION_CONFLICT';}
   else if(outcome.status==='retryable'){const delay=Number.isFinite(outcome.retryAfterMs)?Math.max(1000,Math.min(3600000,Math.floor(outcome.retryAfterMs))):Math.min(3600000,1000*Math.pow(2,Math.min(e.attempts,10)));e.status='queued';e.nextAttemptAt=now+delay;e.lastErrorCode=/^[A-Z][A-Z0-9_]{1,63}$/.test(outcome.code||'')?outcome.code:'TRANSIENT_FAILURE';}
   else{e.status='failed';e.lastErrorCode=/^[A-Z][A-Z0-9_]{1,63}$/.test(outcome.code||'')?outcome.code:'PERMANENT_FAILURE';}
   await save(profileId,s);return summary(e);
  });
 }
 async function getOutboxPayload(profileId,batchId){const s=await load(profileId),e=s.outbox.find(x=>x.batchId===batchId);if(!e||!e.ciphertext)throw new Error('payload این batch دیگر در outbox موجود نیست.');return decrypt(e.ciphertext,e.payloadHash);}
 async function acceptInboxPage(profileId,page,requestCursor=null){
  validatePage(page);if(requestCursor!==null&&(typeof requestCursor!=='string'||requestCursor.length>2048))throw new Error('cursor درخواست معتبر نیست.');
  const raw=JSON.stringify(page),hash=digest(raw),id=profileKey(profileId),pageId=digest(page.collection+'\n'+page.snapshotRevision+'\n'+(requestCursor||'')).slice(0,32);
  return withLock(id,async()=>{const s=await load(profileId),existing=s.inbox.find(e=>e.pageId===pageId),archived=s.inboxLedger.find(e=>e.pageId===pageId);if(existing||archived){const prior=existing||archived;if(prior.payloadHash!==hash)throw new Error('صفحه تکراری با محتوای متفاوت دریافت شد؛ cursor جلو نرفت.');return{pageId,status:prior.status,duplicate:true,archived:!existing};}
   if(s.inbox.some(e=>e.collection===page.collection&&e.status==='pending'))throw new Error('ابتدا صفحه pending همین collection باید در مقصد محلی اعمال و تأیید شود.');
   const cursor=s.cursors[page.collection];const expected=cursor?.nextCursor??null;
   if(requestCursor!==expected)throw new Error('cursor صفحه با آخرین cursor تأییدشده منطبق نیست.');
   if(cursor?.nextCursor!==null&&cursor?.snapshotRevision&&cursor.snapshotRevision!==page.snapshotRevision)throw new Error('snapshot هنگام صفحه‌بندی تغییر کرده است؛ دریافت متوقف شد.');
   trimInbox(s);const now=new Date(clock()).toISOString();s.inbox.push({pageId,collection:page.collection,snapshotRevision:page.snapshotRevision,requestCursor,nextCursor:page.nextCursor,payloadHash:hash,ciphertext:encrypt(page),status:'pending',recordCount:page.records.length,receivedAt:now,appliedAt:null});await save(profileId,s);return{pageId,status:'pending',duplicate:false,recordCount:page.records.length};
  });
 }
 async function getPendingInboxPage(profileId,collection){if(!COLLECTION.test(collection||''))throw new Error('نام collection معتبر نیست.');const s=await load(profileId),e=s.inbox.find(x=>x.collection===collection&&x.status==='pending');if(!e)return null;return{pageId:e.pageId,receivedAt:e.receivedAt,page:decrypt(e.ciphertext,e.payloadHash)};}
 async function readInboxPage(profileId,pageId){const s=await load(profileId),e=s.inbox.find(x=>x.pageId===pageId);if(!e||e.status!=='pending'||!e.ciphertext)throw new Error('صفحه pending موردنظر در inbox موجود نیست.');return decrypt(e.ciphertext,e.payloadHash);}
 async function acknowledgeInboxPage(profileId,pageId){
  const id=profileKey(profileId);return withLock(id,async()=>{const s=await load(profileId),e=s.inbox.find(x=>x.pageId===pageId);if(!e)throw new Error('صفحه inbox پیدا نشد.');if(e.status==='applied')return{pageId,status:'applied',duplicate:true,nextCursor:e.nextCursor};if(e.status!=='pending')throw new Error('وضعیت صفحه inbox معتبر نیست.');
   const pending=s.inbox.find(x=>x.collection===e.collection&&x.status==='pending');if(pending?.pageId!==pageId)throw new Error('ترتیب تأیید صفحه‌های inbox معتبر نیست.');
   const now=new Date(clock()).toISOString();e.status='applied';e.appliedAt=now;e.ciphertext=null;s.cursors[e.collection]={snapshotRevision:e.snapshotRevision,nextCursor:e.nextCursor,lastPageId:e.pageId,updatedAt:now};await save(profileId,s);return{pageId,status:'applied',duplicate:false,nextCursor:e.nextCursor};
  });
 }
 async function resetInboxCollection(profileId,collection){
  if(!COLLECTION.test(collection||''))throw new Error('نام collection معتبر نیست.');const id=profileKey(profileId);return withLock(id,async()=>{const s=await load(profileId);if(s.inbox.some(e=>e.collection===collection&&e.status==='pending'))throw new Error('تا زمان اعمال صفحه pending، reset cursor مجاز نیست.');delete s.cursors[collection];s.inbox=s.inbox.filter(e=>e.collection!==collection);s.inboxLedger=s.inboxLedger.filter(e=>e.collection!==collection);await save(profileId,s);return{reset:true};});
 }
 async function getStatus(profileId){const s=await load(profileId);const count=(status)=>s.outbox.filter(e=>e.status===status).length;return{outbox:{queued:count('queued'),sending:count('sending'),applied:count('applied'),conflict:count('conflict'),failed:count('failed'),total:s.outbox.length,archived:s.idempotencyLedger.length},inbox:{pending:s.inbox.filter(e=>e.status==='pending').length,applied:s.inbox.filter(e=>e.status==='applied').length,total:s.inbox.length,archived:s.inboxLedger.length},collections:Object.fromEntries(Object.entries(s.cursors).map(([k,v])=>[k,{snapshotRevision:v.snapshotRevision,nextCursor:v.nextCursor,lastPageId:v.lastPageId,updatedAt:v.updatedAt}]))};}
 async function removeProfile(profileId){const id=profileKey(profileId);return withLock(id,async()=>{await fs.rm(fileFor(profileId),{force:true});return{removed:true};});}
 return{enqueueOutbox,claimOutbox,recoverInflight,settleOutbox,getOutboxPayload,acceptInboxPage,getPendingInboxPage,readInboxPage,acknowledgeInboxPage,resetInboxCollection,getStatus,removeProfile};
}
module.exports={createDataSyncStore,validateBatch,validatePage,VERSION,MAX_BATCH_BYTES,MAX_RECORD_BYTES,MAX_OPERATIONS,MAX_PAGE_RECORDS};
