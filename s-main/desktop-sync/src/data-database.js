'use strict';
const fs=require('node:fs/promises');
const path=require('node:path');
const crypto=require('node:crypto');
const {DatabaseSync}=require('node:sqlite');
const {randomUUID,createHash}=crypto;
const COLLECTION=/^[a-z][a-z0-9._-]{0,63}$/;
const MAX_RECORDS=200,MAX_RECORD_BYTES=1024*1024;
function profileKey(id){if(typeof id!=='string'||!id||id.length>64)throw new Error('شناسه سایت معتبر نیست.');return createHash('sha256').update(id).digest('hex');}
function digest(value){return createHash('sha256').update(value).digest('hex');}
function stable(value){
 if(value===null)return 'null';
 if(typeof value==='string'||typeof value==='boolean')return JSON.stringify(value);
 if(typeof value==='number'&&Number.isFinite(value))return JSON.stringify(value);
 if(Array.isArray(value))return '['+value.map(stable).join(',')+']';
 if(!value||typeof value!=='object'||Object.getPrototypeOf(value)!==Object.prototype)throw new Error('داده baseline باید JSON معتبر باشد.');
 return '{'+Object.keys(value).sort().map(k=>JSON.stringify(k)+':'+stable(value[k])).join(',')+'}';
}
function validateRecord(record){
 if(!record||typeof record!=='object'||Array.isArray(record)||typeof record.id!=='string'||!record.id.length||record.id.length>191||!['active','deleted'].includes(record.state)||!record.data||typeof record.data!=='object'||Array.isArray(record.data))throw new Error('ساختار رکورد baseline معتبر نیست.');
 if(typeof record.revision!=='string'||!record.revision.length||record.revision.length>255)throw new Error('revision رکورد معتبر نیست.');
 if(record.state==='deleted'){
  if(Object.keys(record.data).length||typeof record.deletedAt!=='string'||!Number.isFinite(Date.parse(record.deletedAt)))throw new Error('tombstone باید data خالی و deletedAt معتبر داشته باشد.');
 }else if(record.deletedAt!==undefined&&record.deletedAt!==null)throw new Error('رکورد فعال نمی‌تواند deletedAt داشته باشد.');
 const json=stable(record.data);if(Buffer.byteLength(json,'utf8')>MAX_RECORD_BYTES)throw new Error('اندازه رکورد از سقف ۱ مگابایت بیشتر است.');
 return {...record,data:JSON.parse(json)};
}
const MIGRATIONS=[
 {version:1,name:'record-baselines-and-cursors',up(db){db.exec(
 "CREATE TABLE record_baselines(profile_key TEXT NOT NULL,collection TEXT NOT NULL,record_id TEXT NOT NULL,state TEXT NOT NULL CHECK(state IN ('active','deleted')),data_ciphertext TEXT,fingerprint TEXT NOT NULL CHECK(length(fingerprint)=64),revision TEXT NOT NULL,deleted_at TEXT,source_snapshot_revision TEXT NOT NULL,updated_at TEXT NOT NULL,PRIMARY KEY(profile_key,collection,record_id),CHECK((state='active' AND data_ciphertext IS NOT NULL AND deleted_at IS NULL) OR (state='deleted' AND data_ciphertext IS NULL AND deleted_at IS NOT NULL)));"+
 "CREATE TABLE data_cursors(profile_key TEXT NOT NULL,collection TEXT NOT NULL,snapshot_revision TEXT NOT NULL,next_cursor TEXT,last_page_id TEXT NOT NULL,updated_at TEXT NOT NULL,PRIMARY KEY(profile_key,collection));"+
 "CREATE TABLE data_conflicts(profile_key TEXT NOT NULL,collection TEXT NOT NULL,record_id TEXT NOT NULL,status TEXT NOT NULL,reason TEXT NOT NULL,base_fingerprint TEXT,local_fingerprint TEXT,remote_fingerprint TEXT,created_at TEXT NOT NULL,resolved_at TEXT,PRIMARY KEY(profile_key,collection,record_id));"
 );}},
 {version:2,name:'explicit-tombstones-and-query-indexes',up(db){db.exec(
 "CREATE TABLE record_tombstones(profile_key TEXT NOT NULL,collection TEXT NOT NULL,record_id TEXT NOT NULL,revision TEXT NOT NULL,deleted_at TEXT NOT NULL,source_snapshot_revision TEXT NOT NULL,PRIMARY KEY(profile_key,collection,record_id),FOREIGN KEY(profile_key,collection,record_id) REFERENCES record_baselines(profile_key,collection,record_id) ON DELETE CASCADE);"+
 "CREATE INDEX idx_record_baselines_collection_state ON record_baselines(profile_key,collection,state);"+
 "CREATE INDEX idx_data_conflicts_status ON data_conflicts(profile_key,status,created_at);"+
 "CREATE INDEX idx_record_tombstones_deleted_at ON record_tombstones(profile_key,deleted_at);"
 );}}
];
function openDatabase(filePath){const db=new DatabaseSync(filePath);db.exec('PRAGMA foreign_keys=ON; PRAGMA journal_mode=DELETE; PRAGMA synchronous=FULL; PRAGMA busy_timeout=5000;');return db;}
function tableExists(db,name){return !!db.prepare("SELECT 1 AS yes FROM sqlite_master WHERE type='table' AND name=?").get(name);}
function nowIso(clock){const value=clock();const date=value instanceof Date?value:new Date(value);if(!Number.isFinite(date.getTime()))throw new Error('ساعت سیستم معتبر نیست.');return date.toISOString();}
function createDataDatabase({filePath,backupDirectory,adapter,clock=()=>new Date(),migrations=MIGRATIONS}){
 if(typeof filePath!=='string'||!path.isAbsolute(filePath)||typeof backupDirectory!=='string'||!path.isAbsolute(backupDirectory))throw new Error('مسیر دیتابیس و Backup باید مطلق باشد.');
 let db=null,initialized=false;
 async function initialize(){
  if(initialized)return getStatus();
  await fs.mkdir(path.dirname(filePath),{recursive:true,mode:0o700});await fs.mkdir(backupDirectory,{recursive:true,mode:0o700});
  let exists=true;try{await fs.access(filePath);}catch(e){if(e.code==='ENOENT')exists=false;else throw e;}
  const existedAtStart=exists;
  if(exists){const info=await fs.lstat(filePath);if(!info.isFile()||info.isSymbolicLink())throw new Error('فایل دیتابیس باید فایل عادی باشد؛ مسیر مشکوک رد شد.');}
  db=openDatabase(filePath);
  const integrity=db.prepare('PRAGMA quick_check').get();if(!integrity||integrity.quick_check!=='ok'){db.close();db=null;throw new Error('صحت ساختاری دیتابیس تأیید نشد؛ migration متوقف شد.');}
  if(exists&&!tableExists(db,'schema_migrations')){db.close();db=null;throw new Error('ساختار دیتابیس موجود ناشناخته است؛ برای جلوگیری از بازنویسی متوقف شد.');}
  if(!exists)db.exec('CREATE TABLE schema_migrations(version INTEGER PRIMARY KEY,name TEXT NOT NULL,checksum TEXT NOT NULL,applied_at TEXT NOT NULL);');
  await fs.chmod(filePath,0o600);
  const applied=db.prepare('SELECT version,name,checksum FROM schema_migrations ORDER BY version').all();let current=0;
  for(const row of applied){
   const migration=migrations.find(item=>item.version===row.version);
   if(!migration||migration.name!==row.name||digest(migration.up.toString())!==row.checksum){db.close();db=null;throw new Error('تاریخچه migration ناسازگار یا ناشناخته است؛ دیتابیس تغییر نکرد.');}
   if(row.version!==current+1){db.close();db=null;throw new Error('نسخه‌های migration پیوسته نیستند؛ دیتابیس تغییر نکرد.');}
   current=row.version;
  }
  if(applied.length&&applied.at(-1).version>migrations.at(-1).version){db.close();db=null;throw new Error('نسخه دیتابیس از نسخه برنامه جدیدتر است.');}
  for(const migration of migrations.filter(item=>item.version>current).sort((a,b)=>a.version-b.version)){
   if(existedAtStart){
    db.close();db=null;
    const backupPath=path.join(backupDirectory,Date.now()+'-'+randomUUID()+'-before-v'+migration.version+'.sqlite');
    await fs.copyFile(filePath,backupPath,fs.constants.COPYFILE_EXCL);await fs.chmod(backupPath,0o600);db=openDatabase(filePath);
   }
   const checksum=digest(migration.up.toString());
   try{
    db.exec('BEGIN IMMEDIATE');migration.up(db);
    db.prepare('INSERT INTO schema_migrations(version,name,checksum,applied_at) VALUES(?,?,?,?)').run(migration.version,migration.name,checksum,nowIso(clock));
    db.exec('COMMIT');
   }catch(error){try{db.exec('ROLLBACK');}catch{}db.close();db=null;throw new Error('اجرای migration نسخه '+migration.version+' ناموفق بود؛ تراکنش برگشت داده شد و Backup حفظ شد.',{cause:error});}
   exists=true;
  }
  initialized=true;return getStatus();
 }
 function requireReady(){if(!initialized||!db)throw new Error('دیتابیس هنوز آماده نشده است.');}
 function validateCollection(collection){if(typeof collection!=='string'||!COLLECTION.test(collection))throw new Error('نام collection معتبر نیست.');}
 function storeBaselinePage(profileId,collection,snapshotRevision,records){
  requireReady();const key=profileKey(profileId);validateCollection(collection);
  if(typeof snapshotRevision!=='string'||!snapshotRevision.length||snapshotRevision.length>255||!Array.isArray(records)||records.length>MAX_RECORDS)throw new Error('صفحه baseline معتبر نیست.');
  if(!adapter||typeof adapter.isAvailable!=='function'||!adapter.isAvailable()||typeof adapter.encrypt!=='function'||typeof adapter.decrypt!=='function')throw new Error('رمزگذاری امن سیستم‌عامل در دسترس نیست؛ داده ذخیره نشد.');
  const normalized=records.map(validateRecord),ids=new Set();for(const record of normalized){if(ids.has(record.id))throw new Error('شناسه رکورد در صفحه تکراری است.');ids.add(record.id);}
  const timestamp=nowIso(clock);
  try{
   db.exec('BEGIN IMMEDIATE');
   const upsert=db.prepare("INSERT INTO record_baselines(profile_key,collection,record_id,state,data_ciphertext,fingerprint,revision,deleted_at,source_snapshot_revision,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?) ON CONFLICT(profile_key,collection,record_id) DO UPDATE SET state=excluded.state,data_ciphertext=excluded.data_ciphertext,fingerprint=excluded.fingerprint,revision=excluded.revision,deleted_at=excluded.deleted_at,source_snapshot_revision=excluded.source_snapshot_revision,updated_at=excluded.updated_at");
   const addTomb=db.prepare('INSERT INTO record_tombstones(profile_key,collection,record_id,revision,deleted_at,source_snapshot_revision) VALUES(?,?,?,?,?,?) ON CONFLICT(profile_key,collection,record_id) DO UPDATE SET revision=excluded.revision,deleted_at=excluded.deleted_at,source_snapshot_revision=excluded.source_snapshot_revision');
   const clearTomb=db.prepare('DELETE FROM record_tombstones WHERE profile_key=? AND collection=? AND record_id=?');
   for(const record of normalized){
    const deleted=record.state==='deleted',payload=deleted?null:adapter.encrypt(JSON.stringify(record.data));
    if(!deleted&&(typeof payload!=='string'||!payload.length))throw new Error('رمزگذاری baseline ناموفق بود.');
    const fingerprint=digest(deleted?'deleted':stable(record.data));
    upsert.run(key,collection,record.id,record.state,payload,fingerprint,record.revision,deleted?record.deletedAt:null,snapshotRevision,timestamp);
    if(deleted)addTomb.run(key,collection,record.id,record.revision,record.deletedAt,snapshotRevision);else clearTomb.run(key,collection,record.id);
   }
   db.exec('COMMIT');return{stored:normalized.length,tombstones:normalized.filter(r=>r.state==='deleted').length};
  }catch(error){try{db.exec('ROLLBACK');}catch{}throw error;}
 }
 function listBaselineRecords(profileId,collection,recordIds){
  requireReady();const key=profileKey(profileId);validateCollection(collection);
  if(recordIds!==undefined&&(!Array.isArray(recordIds)||recordIds.length>200||recordIds.some(id=>typeof id!=='string'||!id.length||id.length>191)||new Set(recordIds).size!==recordIds.length))throw new Error('فهرست شناسه‌های baseline معتبر نیست.');
  if(recordIds&&recordIds.length===0)return[];
  const query='SELECT record_id,state,data_ciphertext,fingerprint,revision,deleted_at,source_snapshot_revision,updated_at FROM record_baselines WHERE profile_key=? AND collection=?'+(recordIds?' AND record_id IN ('+recordIds.map(()=>'?').join(',')+')':'')+' ORDER BY record_id';
  const rows=db.prepare(query).all(key,collection,...(recordIds||[]));
  return rows.map(row=>{
   let data={};
   if(row.state==='active'){
    if(!adapter||!adapter.isAvailable())throw new Error('رمزگشایی امن سیستم‌عامل در دسترس نیست.');
    try{data=JSON.parse(adapter.decrypt(row.data_ciphertext));}catch{throw new Error('رمز baseline خراب است؛ داده افشا یا بازنویسی نشد.');}
    if(digest(stable(data))!==row.fingerprint)throw new Error('صحت baseline تأیید نشد.');
   }
   return{id:row.record_id,state:row.state,data,revision:row.revision,deletedAt:row.deleted_at,sourceSnapshotRevision:row.source_snapshot_revision,updatedAt:row.updated_at};
  });
 }
 function getStatus(){
  requireReady();const version=db.prepare('SELECT COALESCE(MAX(version),0) AS version FROM schema_migrations').get().version;
  const count=(table,where='')=>tableExists(db,table)?db.prepare('SELECT COUNT(*) AS n FROM '+table+' '+where).get().n:0;
  return{schemaVersion:version,counts:{records:count('record_baselines'),tombstones:count('record_tombstones'),conflicts:count('data_conflicts','WHERE resolved_at IS NULL'),cursors:count('data_cursors')},backupDirectory};
 }
 function getProfileStatus(profileId){
  requireReady();const key=profileKey(profileId);const count=(table,where='')=>db.prepare('SELECT COUNT(*) AS n FROM '+table+' WHERE profile_key=? '+where).get(key).n;
  return{schemaVersion:db.prepare('SELECT COALESCE(MAX(version),0) AS version FROM schema_migrations').get().version,counts:{records:count('record_baselines'),tombstones:count('record_tombstones'),conflicts:count('data_conflicts','AND resolved_at IS NULL'),cursors:count('data_cursors')}};
 }
 function removeProfile(profileId){
  requireReady();const key=profileKey(profileId);db.exec('BEGIN IMMEDIATE');
  try{for(const table of ['record_tombstones','record_baselines','data_cursors','data_conflicts'])db.prepare('DELETE FROM '+table+' WHERE profile_key=?').run(key);db.exec('COMMIT');return{removed:true};}
  catch(error){try{db.exec('ROLLBACK');}catch{}throw error;}
 }
 function close(){if(db){db.close();db=null;}initialized=false;}
 return{initialize,getStatus,getProfileStatus,storeBaselinePage,listBaselineRecords,removeProfile,close};
}
module.exports={createDataDatabase,MIGRATIONS,profileKey,stable,digest};
