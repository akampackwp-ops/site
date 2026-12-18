const crypto=require('node:crypto');
const API_KEY_VERSION=1,FORMAT='electron-safeStorage-v1',TOKEN_PATTERN=/^ssk_[A-Za-z0-9_-]{43}$/;
function clone(v){return JSON.parse(JSON.stringify(v));}
function validateApiToken(token){if(typeof token!=='string'||!TOKEN_PATTERN.test(token))throw new Error('کلید API معتبر نیست؛ کلید باید از پنل مدیریت سایت صادر شده باشد.');return token;}
function createApiKeyManager(adapter){
 function validateStore(data){if(!data||typeof data!=='object'||Array.isArray(data)||data.version!==API_KEY_VERSION||!data.entries||typeof data.entries!=='object'||Array.isArray(data.entries))throw new Error('ساختار مخزن کلیدهای API معتبر نیست؛ هیچ داده‌ای بازنویسی نشد.');for(const [id,e] of Object.entries(data.entries)){if(!/^[A-Za-z0-9-]{1,64}$/.test(id)||!e||typeof e.ciphertext!=='string'||e.format!==FORMAT||typeof e.fingerprint!=='string'||!/^[a-f0-9]{16}$/.test(e.fingerprint))throw new Error('یک ورودی در مخزن کلیدهای API معتبر نیست؛ داده‌ها دست‌نخورده باقی ماندند.');}return data;}
 function has(data,id){validateStore(data);return Object.prototype.hasOwnProperty.call(data.entries,id);}
 function update(data,id,token){validateStore(data);if(!/^[A-Za-z0-9-]{1,64}$/.test(id))throw new Error('شناسه سایت معتبر نیست.');validateApiToken(token);if(!adapter.isAvailable())throw new Error('رمزنگاری امن سیستم‌عامل در دسترس نیست؛ کلید API ذخیره نشد.');const next=clone(data);next.entries[id]={ciphertext:adapter.encrypt(token),format:FORMAT,fingerprint:crypto.createHash('sha256').update(token).digest('hex').slice(0,16),updatedAt:new Date().toISOString()};return next;}
 function get(data,id){validateStore(data);const e=data.entries[id];if(!e)return null;if(!adapter.isAvailable())throw new Error('رمزنگاری امن سیستم‌عامل در دسترس نیست؛ کلید API قابل خواندن نیست.');let token;try{token=adapter.decrypt(e.ciphertext);}catch{throw new Error('کلید API ذخیره‌شده با حساب سیستم‌عامل فعلی قابل بازگشایی نیست.');}validateApiToken(token);if(crypto.createHash('sha256').update(token).digest('hex').slice(0,16)!==e.fingerprint)throw new Error('صحت کلید API ذخیره‌شده تأیید نشد.');return token;}
 function remove(data,id){validateStore(data);const next=clone(data);delete next.entries[id];return next;}
 return {validateStore,has,update,get,remove};
}
module.exports={createApiKeyManager,validateApiToken,API_KEY_VERSION,FORMAT};
