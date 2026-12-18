'use strict';
const { validatePage, MAX_PAGE_RECORDS, MAX_BATCH_BYTES } = require('./data-sync-store');
const API_PATH='/api/site-sync/v1';
const MAX_RESPONSE_BYTES=5*1024*1024;
const COLLECTION=/^[a-z][a-z0-9._-]{0,63}$/;
function apiBase(publicUrl){
 let u;try{u=new URL(publicUrl);}catch{throw new Error('آدرس API سایت معتبر نیست.');}
 if(u.protocol!=='https:'||!u.hostname||u.username||u.password||u.search||u.hash||!['','/'].includes(u.pathname))throw new Error('API همگام‌سازی فقط روی HTTPS و origin معتبر سایت مجاز است.');
 return u.origin+API_PATH;
}
function validateCapabilities(v){
 if(!v||typeof v!=='object'||Array.isArray(v)||v.apiVersion!=='1.0'||typeof v.serverId!=='string'||!v.serverId.length||v.serverId.length>128||typeof v.generatedAt!=='string'||!Number.isFinite(Date.parse(v.generatedAt))||!Array.isArray(v.features)||!v.limits||typeof v.limits!=='object')throw new Error('نسخه یا ساختار capabilities API پشتیبانی نمی‌شود.');
 const l=v.limits;if(!Number.isInteger(l.maxPageSize)||l.maxPageSize<1||l.maxPageSize>200||!Number.isInteger(l.maxBatchOperations)||l.maxBatchOperations<1||l.maxBatchOperations>100||!Number.isInteger(l.maxRecordBytes)||l.maxRecordBytes<1024||l.maxRecordBytes>1048576||!Number.isInteger(l.maxRequestBytes)||l.maxRequestBytes<4096||l.maxRequestBytes>MAX_BATCH_BYTES)throw new Error('محدودیت‌های اعلام‌شده API معتبر نیستند.');
 if(new Set(v.features).size!==v.features.length||v.features.some(x=>!['read','preview','apply','tombstones','stable-cursors'].includes(x)))throw new Error('قابلیت ناشناخته‌ای از API دریافت شد.');
 return v;
}
function validateCollections(v){
 if(!v||typeof v!=='object'||Array.isArray(v)||v.apiVersion!=='1.0'||!Array.isArray(v.collections)||v.collections.length>200)throw new Error('فهرست collectionهای API معتبر نیست.');
 const seen=new Set();
 for(const c of v.collections){
  if(!c||typeof c!=='object'||Array.isArray(c)||!COLLECTION.test(c.name||'')||seen.has(c.name)||!['opaque-string','uuid','ulid'].includes(c.recordIdFormat)||!Array.isArray(c.readableFields)||!Array.isArray(c.writableFields)||!['pull-only','push-only','bidirectional'].includes(c.syncDirection)||!Number.isInteger(c.maxRecordBytes)||c.maxRecordBytes<1024||c.maxRecordBytes>1048576||!Number.isInteger(c.maxBatchOperations)||c.maxBatchOperations<1||c.maxBatchOperations>100||typeof c.supportsDelete!=='boolean'||!c.recordSchema||typeof c.recordSchema!=='object'||Array.isArray(c.recordSchema))throw new Error('تعریف یکی از collectionهای API معتبر نیست.');
  for(const fields of [c.readableFields,c.writableFields]){const fieldSet=new Set();for(const f of fields){if(typeof f!=='string'||!f.length||f.length>128||fieldSet.has(f))throw new Error('فهرست فیلدهای collection معتبر نیست.');fieldSet.add(f);}}
  if(c.label!==undefined&&(typeof c.label!=='string'||c.label.length>120))throw new Error('عنوان collection معتبر نیست.');
  seen.add(c.name);
 }
 return v.collections;
}
async function readBounded(response,maxBytes){
 const length=response.headers?.get?.('content-length');if(length&&(!/^\d+$/.test(length)||Number(length)>maxBytes))throw new Error('پاسخ API از سقف اندازه مجاز بیشتر است.');
 if(response.body&&typeof response.body.getReader==='function'){
  const reader=response.body.getReader(),chunks=[];let total=0;
  try{while(true){const {done,value}=await reader.read();if(done)break;total+=value.byteLength;if(total>maxBytes){await reader.cancel().catch(()=>{});throw new Error('پاسخ API از سقف اندازه مجاز بیشتر است.');}chunks.push(Buffer.from(value));}}
  finally{reader.releaseLock?.();}
  try{return new TextDecoder('utf-8',{fatal:true}).decode(Buffer.concat(chunks,total));}catch{throw new Error('پاسخ API متن UTF-8 معتبر نیست.');}
 }
 const text=await response.text();if(Buffer.byteLength(text,'utf8')>maxBytes)throw new Error('پاسخ API از سقف اندازه مجاز بیشتر است.');return text;
}
function createSiteApiClient({publicUrl,token,fetchImpl=globalThis.fetch,timeoutMs=15000,maxResponseBytes=MAX_RESPONSE_BYTES}){
 const base=apiBase(publicUrl);
 if(typeof token!=='string'||!/^ssk_[A-Za-z0-9_-]{43}$/.test(token))throw new Error('کلید API ذخیره‌شده معتبر نیست.');
 if(typeof fetchImpl!=='function')throw new Error('HTTP client در این نسخه از محیط اجرا در دسترس نیست.');
 async function request(route,{query,limit=maxResponseBytes}={}){
  if(typeof route!=='string'||!route.startsWith('/')||route.startsWith('//')||route.includes('..')||route.includes('\\'))throw new Error('مسیر درخواست API معتبر نیست.');
  const url=new URL(base+route);
  if(url.origin!==new URL(base).origin||url.searchParams.has('token')||url.searchParams.has('key')||url.searchParams.has('authorization'))throw new Error('مقصد درخواست API خارج از محدوده مجاز است.');
  if(query)for(const [k,v] of Object.entries(query))if(v!==null&&v!==undefined)url.searchParams.set(k,String(v));
  let response;
  try{response=await fetchImpl(url,{method:'GET',headers:{Accept:'application/json','Authorization':'Bearer '+token},redirect:'manual',credentials:'omit',cache:'no-store',signal:AbortSignal.timeout(timeoutMs)});}
  catch(error){if(error?.name==='TimeoutError'||error?.name==='AbortError')throw Object.assign(new Error('مهلت اتصال به API سایت تمام شد.'),{code:'API_TIMEOUT'});throw Object.assign(new Error('اتصال امن به API سایت برقرار نشد.'),{code:'API_NETWORK_ERROR'});}
  if(response.status>=300&&response.status<400)throw Object.assign(new Error('API تغییر مسیر داد؛ برای جلوگیری از ارسال کلید به مقصد دیگر، درخواست متوقف شد.'),{code:'API_REDIRECT_BLOCKED'});
  if(response.url){let final;try{final=new URL(response.url);}catch{throw new Error('آدرس پاسخ API معتبر نیست.');}if(final.origin!==url.origin)throw new Error('مقصد پاسخ API با origin سایت مطابقت ندارد.');}
  const contentType=(response.headers?.get?.('content-type')||'').split(';')[0].trim().toLowerCase();
  if(response.status===401)throw Object.assign(new Error('کلید API توسط سایت پذیرفته نشد؛ کلید و دسترسی آن را بررسی کن.'),{code:'API_UNAUTHORIZED',status:401});
  if(response.status===403)throw Object.assign(new Error('کلید API دسترسی لازم برای این عملیات را ندارد.'),{code:'API_FORBIDDEN',status:403});
  if(response.status===404)throw Object.assign(new Error('endpoint همگام‌سازی داده روی این سایت نصب یا فعال نیست.'),{code:'API_NOT_IMPLEMENTED',status:404});
  if(!response.ok)throw Object.assign(new Error('API سایت درخواست را نپذیرفت (HTTP '+response.status+').'),{code:'API_HTTP_ERROR',status:response.status});
  if(contentType!=='application/json')throw Object.assign(new Error('نوع محتوای پاسخ API باید application/json باشد.'),{code:'API_CONTENT_TYPE'});
  const raw=await readBounded(response,limit);let data;try{data=JSON.parse(raw);}catch{throw Object.assign(new Error('پاسخ API JSON معتبر نیست.'),{code:'API_INVALID_JSON'});}
  return data;
 }
 let definitionsPromise=null,capabilitiesPromise=null;
 return{
  async getCapabilities(){if(!capabilitiesPromise)capabilitiesPromise=Promise.resolve(validateCapabilities(await request('/capabilities')));return capabilitiesPromise;},
  async listCollections(){definitionsPromise=Promise.resolve(validateCollections(await request('/collections')));return definitionsPromise;},
  async listRecords(collection,{cursor=null,snapshot=null,limit:pageLimit=100}={}){
   if(typeof collection!=='string'||!COLLECTION.test(collection))throw new Error('نام collection معتبر نیست.');
   if(!Number.isInteger(pageLimit)||pageLimit<1||pageLimit>MAX_PAGE_RECORDS)throw new Error('اندازه صفحه درخواستی معتبر نیست.');
   const page=validatePage(await request('/collections/'+encodeURIComponent(collection)+'/records',{query:{cursor,snapshot,limit:pageLimit}}));
   if(page.collection!==collection)throw new Error('API صفحه‌ای متعلق به collection دیگری برگرداند.');
   const definitions=definitionsPromise||Promise.resolve(validateCollections(await request('/collections')));
   const definition=(await definitions).find(x=>x.name===collection);if(!definition)throw new Error('collection در allowlist دریافتی سایت وجود ندارد.');
   const readable=new Set(definition.readableFields);
   for(const record of page.records)for(const field of Object.keys(record.data))if(!readable.has(field))throw new Error('API فیلدی خارج از allowlist قابل‌خواندن برگرداند.');
   if(page.records.some(record=>record.state==='deleted')){const caps=await this.getCapabilities();if(!definition.supportsDelete||!caps.features.includes('tombstones'))throw new Error('سایت tombstone را برای این collection در capabilities فعال نکرده است.');}
   return page;
  }
 };
}
module.exports={createSiteApiClient,apiBase,validateCapabilities,validateCollections,MAX_RESPONSE_BYTES};
