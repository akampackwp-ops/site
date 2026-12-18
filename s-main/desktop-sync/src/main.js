const { app, BrowserWindow, ipcMain, dialog, safeStorage } = require('electron');
const fs = require('node:fs/promises');
const path = require('node:path');
const { randomUUID, createHash } = require('node:crypto');
const { normalizeProfile, canonicalLocalRoot, assertNoDuplicate } = require('./profile-validation');
const { createCredentialManager } = require('./credential-manager');
const { createApiKeyManager, API_KEY_VERSION } = require('./api-key-manager');
const { createDataSyncStore } = require('./data-sync-store');
const { createDataDatabase } = require('./data-database');
const { createSiteApiClient } = require('./site-api-client');
const { buildDataPreview } = require('./data-preview');
const { publicCollections, normalizeSelection } = require('./data-sync-selection');
const { normalizePathPolicy } = require('./path-policy');
const { scanLocalRoot } = require('./local-scanner');
const { createSharedBaseline, compareThreeWay } = require('./three-way-compare');
const { buildTransferPlan } = require('./transfer-plan');
const { selectDestructiveOperations } = require('./transfer-approval');
const { buildBackupPlan, createBackupSession, verifyBackupSession } = require('./backup-manager');
const { executePushBatch, MAX_BATCH } = require('./push-executor');
const { executePullBatch } = require('./pull-executor');
const { createSftpConnector, fingerprintsMatch } = require('./sftp-connection');
const { createFtpsConnector } = require('./ftps-connection');
const { appendOperationHistory, readOperationHistory } = require('./operation-history');
const { listBackupSessions, loadBackupSession, restoreBackupSession } = require('./rollback-manager');

const PROFILE_VERSION = 4;
const SECRET_VERSION = 3;
let dataDirectory;
let profilesFile;
let secretsFile;
let apiKeysFile;
let dataQueueDirectory;
let dataSyncSettingsDirectory;
let dataSyncStore;
let dataDatabase;
let manifestsDirectory;
let backupDirectory;
let historyDirectory;
const pendingHostKeys = new Map();
const transferApprovals = new Map();
const activeTransferProfiles = new Set();
const backupSessions = new Map();
const sftpConnector = createSftpConnector();
const ftpsConnector = createFtpsConnector();

async function readJson(file, fallback) {
  try {
    return JSON.parse(await fs.readFile(file, 'utf8'));
  } catch (error) {
    if (error.code === 'ENOENT') return fallback;
    if (error instanceof SyntaxError) throw new Error(`فایل داده خراب یا JSON نامعتبر است: ${path.basename(file)}`);
    throw error;
  }
}

async function writeJsonAtomic(file, value) {
  const temporary = `${file}.tmp-${process.pid}-${randomUUID()}`;
  try {
    await fs.writeFile(temporary, JSON.stringify(value, null, 2), { mode: 0o600, flag: 'wx' });
    await fs.rename(temporary, file);
  } catch (error) {
    await fs.rm(temporary, { force: true }).catch(() => {});
    throw error;
  }
}

async function getProfiles() {
  const data = await readJson(profilesFile, { version: PROFILE_VERSION, profiles: [] });
  if (!data || typeof data !== 'object' || Array.isArray(data) || !Array.isArray(data.profiles)) {
    throw new Error('ساختار فایل پروفایل‌ها معتبر نیست.');
  }
  const version = data.version ?? 1;
  if (!Number.isInteger(version) || version < 1 || version > PROFILE_VERSION) {
    throw new Error('نسخه فایل پروفایل‌ها پشتیبانی نمی‌شود؛ برای جلوگیری از آسیب، ذخیره‌سازی متوقف شد.');
  }
  const profiles = data.profiles.map(profile => ({
    ...profile,
    ...normalizePathPolicy(profile),
    trustedHostFingerprint: typeof profile.trustedHostFingerprint === 'string' ? profile.trustedHostFingerprint : ''
  }));
  const migrated = { ...data, version: PROFILE_VERSION, profiles };
  if (version !== PROFILE_VERSION || JSON.stringify(profiles) !== JSON.stringify(data.profiles)) {
    await writeJsonAtomic(profilesFile, migrated);
  }
  return migrated;
}

async function getSecrets() {
  const data = await readJson(secretsFile, { version: SECRET_VERSION, entries: {} });
  if (!data || typeof data !== 'object' || Array.isArray(data) ||
      !data.entries || typeof data.entries !== 'object' || Array.isArray(data.entries)) {
    throw new Error('ساختار مخزن رمزها معتبر نیست.');
  }
  const version = data.version ?? 1;
  if (!Number.isInteger(version) || version < 1 || version > SECRET_VERSION) {
    throw new Error('نسخه مخزن رمزها پشتیبانی نمی‌شود؛ هیچ داده‌ای بازنویسی نشد.');
  }
  const entries = {};
  for (const [id, value] of Object.entries(data.entries)) {
    if (typeof value === 'string') {
      entries[id] = { ciphertext: value, format: 'electron-safeStorage-v1', updatedAt: null };
    } else if (value && typeof value === 'object' && typeof value.ciphertext === 'string') {
      entries[id] = value;
    } else {
      throw new Error('یک ورودی در مخزن رمزها ساختار معتبر ندارد؛ داده‌ها دست‌نخورده باقی ماندند.');
    }
  }
  const migrated = { version: SECRET_VERSION, entries };
  if (version !== SECRET_VERSION || JSON.stringify(entries) !== JSON.stringify(data.entries)) {
    await writeJsonAtomic(secretsFile, migrated);
  }
  return migrated;
}

const apiKeys = createApiKeyManager({isAvailable:()=>safeStorage.isEncryptionAvailable(),encrypt:value=>safeStorage.encryptString(value).toString('base64'),decrypt:value=>safeStorage.decryptString(Buffer.from(value,'base64'))});

const credentials = createCredentialManager({
  isAvailable: () => safeStorage.isEncryptionAvailable(),
  encrypt: value => safeStorage.encryptString(value).toString('base64'),
  decrypt: value => safeStorage.decryptString(Buffer.from(value, 'base64'))
});

async function getApiKeys(){const data=await readJson(apiKeysFile,{version:API_KEY_VERSION,entries:{}});apiKeys.validateStore(data);return data;}
async function getDataQueueStatus(profileId){const data=await getProfiles();if(!data.profiles.some(item=>item.id===profileId))throw new Error('پروفایل سایت پیدا نشد.');return dataSyncStore.getStatus(profileId);}
function dataSettingsFile(profileId){if(typeof profileId!=='string'||!profileId||profileId.length>64)throw new Error('شناسه سایت معتبر نیست.');return path.join(dataSyncSettingsDirectory,createHash('sha256').update(profileId).digest('hex')+'.json');}
async function getDataSyncSettings(profileId){const data=await getProfiles();if(!data.profiles.some(x=>x.id===profileId))throw new Error('پروفایل سایت پیدا نشد.');const settings=await readJson(dataSettingsFile(profileId),{version:1,selectedCollections:[]});if(!settings||settings.version!==1||!Array.isArray(settings.selectedCollections)||settings.selectedCollections.some(x=>typeof x!=='string'))throw new Error('تنظیمات همگام‌سازی داده خراب است؛ داده‌ها بازنویسی نشدند.');return{selectedCollections:settings.selectedCollections};}
async function getSiteDataClient(profileId){assertProfileNotPushing(profileId);const data=await getProfiles(),profile=data.profiles.find(x=>x.id===profileId);if(!profile)throw new Error('پروفایل سایت پیدا نشد.');if(!profile.publicUrl)throw new Error('آدرس عمومی سایت در پروفایل ثبت نشده است.');const keys=await getApiKeys(),token=apiKeys.get(keys,profileId);if(!token)throw new Error('برای این سایت کلید API ذخیره نشده است.');return{profile,client:createSiteApiClient({publicUrl:profile.publicUrl,token})};}
async function discoverSiteData(profileId){const x=await getSiteDataClient(profileId),cap=await x.client.getCapabilities();if(!cap.features.includes('read'))throw new Error('API سایت قابلیت خواندن داده را فعال نکرده است.');const collections=await x.client.listCollections();return{apiVersion:cap.apiVersion,serverId:cap.serverId,limits:cap.limits,collections:publicCollections(collections)};}
async function saveSiteDataSelection(profileId,selected){const d=await discoverSiteData(profileId),selectedCollections=normalizeSelection(d.collections,selected);await fs.mkdir(dataSyncSettingsDirectory,{recursive:true,mode:0o700});await writeJsonAtomic(dataSettingsFile(profileId),{version:1,selectedCollections,updatedAt:new Date().toISOString()});return{selectedCollections};}
function summarizePendingPage(p){if(!p)return null;const page=p.page;return{pageId:p.pageId,collection:page.collection,snapshotRevision:page.snapshotRevision,recordCount:page.records.length,tombstoneCount:page.records.filter(r=>r.state==='deleted').length,nextPageAvailable:page.nextCursor!==null,receivedAt:p.receivedAt,records:page.records.slice(0,20).map(r=>({id:r.id,revision:r.revision,updatedAt:r.updatedAt,deletedAt:r.deletedAt??null,state:r.state,dataPreview:JSON.stringify(r.data).slice(0,1200)}))};}
async function previewSiteDataPage(profileId,collection){
 const settings=await getDataSyncSettings(profileId);if(!settings.selectedCollections.includes(collection))throw new Error('این collection در فهرست انتخاب‌شده برای همگام‌سازی نیست.');
 const pending=await dataSyncStore.getPendingInboxPage(profileId,collection);if(!pending)throw new Error('برای این مجموعه صفحه pending در Inbox وجود ندارد؛ ابتدا صفحه داده را دریافت کن.');
 const remote=pending.page.records;const baseline=dataDatabase.listBaselineRecords(profileId,collection,remote.map(record=>record.id));
 const preview=buildDataPreview({baseline,remote});
 return{collection,pageId:pending.pageId,snapshotRevision:pending.page.snapshotRevision,receivedAt:pending.receivedAt,...preview};
}
async function getDataDatabaseOverview(profileId){
 const data=await getProfiles();if(!data.profiles.some(profile=>profile.id===profileId))throw new Error('پروفایل سایت پیدا نشد.');
 const [database,queue]=await Promise.all([Promise.resolve(dataDatabase.getProfileStatus(profileId)),dataSyncStore.getStatus(profileId)]);
 return{database,queue:{inbox:queue.inbox,outbox:queue.outbox,collections:queue.collections}};
}
async function fetchSiteDataPage(profileId,collection){const settings=await getDataSyncSettings(profileId);if(!settings.selectedCollections.includes(collection))throw new Error('این collection در فهرست انتخاب‌شده برای همگام‌سازی نیست.');const pending=await dataSyncStore.getPendingInboxPage(profileId,collection);if(pending)return{status:'pending-existing',page:summarizePendingPage(pending)};const q=await dataSyncStore.getStatus(profileId),cursor=q.collections[collection];if(cursor&&cursor.nextCursor===null&&cursor.lastPageId)return{status:'snapshot-complete',page:null};const x=await getSiteDataClient(profileId),cap=await x.client.getCapabilities();if(!cap.features.includes('read'))throw new Error('API سایت قابلیت خواندن داده را فعال نکرده است.');const defs=await x.client.listCollections();normalizeSelection(defs,[collection]);const page=await x.client.listRecords(collection,{cursor:cursor?.nextCursor??null,snapshot:cursor?.snapshotRevision??null,limit:Math.min(100,cap.limits.maxPageSize)});const accepted=await dataSyncStore.acceptInboxPage(profileId,page,cursor?.nextCursor??null);const saved=await dataSyncStore.getPendingInboxPage(profileId,collection);return{status:accepted.duplicate?'duplicate':'received',page:summarizePendingPage(saved),pageId:accepted.pageId};}
async function saveApiKey(profileId,token){
 assertProfileNotPushing(profileId);const d=await getProfiles(),p=d.profiles.find(x=>x.id===profileId);if(!p)throw Error('پروفایل سایت پیدا نشد.');
 if(!p.publicUrl||new URL(p.publicUrl).protocol!=='https:')throw Error('برای ذخیره کلید API، ابتدا آدرس عمومی HTTPS سایت را در پروفایل ثبت کن.');
 const current=await getApiKeys(),replacing=apiKeys.has(current,profileId),win=BrowserWindow.getFocusedWindow();if(!win)throw Error('پنجره برنامه برای تأیید ذخیره کلید در دسترس نیست.');
 const c=await dialog.showMessageBox(win,{type:'warning',title:replacing?'جایگزینی کلید API':'ذخیره کلید API',message:replacing?'کلید API ذخیره‌شده برای این سایت جایگزین شود؟':'کلید API این سایت روی این دستگاه ذخیره شود؟',detail:'کلید فقط در مخزن رمزگذاری‌شده سیستم‌عامل ذخیره می‌شود و هرگز به رابط کاربری یا تاریخچه برگردانده نمی‌شود. ابتدا کلید را از پنل مدیریت همین سایت صادر کن.',buttons:['تأیید و ذخیره','انصراف'],defaultId:1,cancelId:1,noLink:true});
 if(c.response!==0)return{status:'cancelled'};await writeJsonAtomic(apiKeysFile,apiKeys.update(current,profileId,token));return{status:'saved',hasApiKey:true};
}
async function removeApiKey(profileId){
 assertProfileNotPushing(profileId);const d=await getProfiles();if(!d.profiles.some(x=>x.id===profileId))throw Error('پروفایل سایت پیدا نشد.');
 const current=await getApiKeys();if(!apiKeys.has(current,profileId))return{status:'absent'};const win=BrowserWindow.getFocusedWindow();if(!win)throw Error('پنجره برنامه برای تأیید حذف کلید در دسترس نیست.');
 const c=await dialog.showMessageBox(win,{type:'warning',title:'حذف کلید از این دستگاه',message:'کلید API فقط از این دستگاه حذف شود؟',detail:'این کار کلید را در سرور سایت باطل نمی‌کند. برای ابطال واقعی، از پنل مدیریت سایت استفاده کن.',buttons:['حذف از این دستگاه','انصراف'],defaultId:1,cancelId:1,noLink:true});
 if(c.response!==0)return{status:'cancelled'};await writeJsonAtomic(apiKeysFile,apiKeys.remove(current,profileId));return{status:'removed',hasApiKey:false};
}

async function listProfiles() {
  const [data, secrets, apiKeyData] = await Promise.all([getProfiles(), getSecrets(), getApiKeys()]);
  return data.profiles.map(({ id, name, localRoot, publicUrl, transport, remoteHost, port, remoteRoot, username, updatedAt, excludePatterns, protectedPatterns, trustedHostFingerprint }) => ({
    id, name, localRoot, publicUrl, transport, remoteHost, port, remoteRoot, username, updatedAt,
    excludePatterns: excludePatterns || [],
    protectedPatterns: protectedPatterns || [],
    trustedHostFingerprint: trustedHostFingerprint || '',
    hasCredential: credentials.hasCredential(secrets, id),
    hasApiKey: apiKeys.has(apiKeyData, id)
  }));
}

async function saveProfile(input) {
  if (typeof input?.id === 'string') { assertProfileNotPushing(input.id); invalidateTransferApproval(input.id); }
  const profile = normalizeProfile(input);
  Object.assign(profile, normalizePathPolicy(input));
  profile.localRoot = await canonicalLocalRoot(profile.localRoot);
  const profilesData = await getProfiles();
  const id = typeof input.id === 'string' && profilesData.profiles.some(item => item.id === input.id)
    ? input.id : randomUUID();

  assertNoDuplicate(profilesData.profiles, profile, id);
  const existing = profilesData.profiles.find(item => item.id === id);
  const password = typeof input.password === 'string' ? input.password : '';
  if (password.length > 4096) throw new Error('رمز اتصال بیش از حد طولانی است.');
  if (input.clearCredential === true && password.length) {
    throw new Error('برای حذف رمز، فیلد رمز جدید را خالی بگذار.');
  }

  const saved = {
    id, ...profile,
    trustedHostFingerprint: existing && existing.transport === 'sftp' &&
      existing.remoteHost === profile.remoteHost && existing.port === profile.port
      ? (existing.trustedHostFingerprint || '') : '',
    createdAt: existing?.createdAt || new Date().toISOString(),
    updatedAt: new Date().toISOString()
  };

  const secrets = await getSecrets();
  const nextSecrets = credentials.update(secrets, id, {
    password,
    clear: input.clearCredential === true
  });

  // Commit credential changes first; restore the previous secret file if profile persistence fails.
  const secretsChanged = JSON.stringify(nextSecrets) !== JSON.stringify(secrets);
  if (secretsChanged) await writeJsonAtomic(secretsFile, nextSecrets);
  try {
    const nextProfiles = {
      version: PROFILE_VERSION,
      profiles: existing
        ? profilesData.profiles.map(item => item.id === id ? saved : item)
        : [...profilesData.profiles, saved]
    };
    await writeJsonAtomic(profilesFile, nextProfiles);
  } catch (error) {
    if (secretsChanged) await writeJsonAtomic(secretsFile, secrets).catch(() => {});
    throw error;
  }
  return { id };
}

async function deleteProfile(id){
 assertProfileNotPushing(id);invalidateTransferApproval(id);if(typeof id!=='string'||id.length>64)throw Error('شناسه سایت معتبر نیست.');
 const pd=await getProfiles();if(!pd.profiles.some(x=>x.id===id))throw Error('سایت موردنظر پیدا نشد.');pendingHostKeys.delete(id);
 const [secrets,keys]=await Promise.all([getSecrets(),getApiKeys()]);await writeJsonAtomic(secretsFile,credentials.remove(secrets,id));
 try{await writeJsonAtomic(apiKeysFile,apiKeys.remove(keys,id));await writeJsonAtomic(profilesFile,{version:PROFILE_VERSION,profiles:pd.profiles.filter(x=>x.id!==id)});await dataSyncStore.removeProfile(id);await fs.rm(dataSettingsFile(id),{force:true});await dataDatabase.removeProfile(id);}
 catch(error){await writeJsonAtomic(secretsFile,secrets).catch(()=>{});await writeJsonAtomic(apiKeysFile,keys).catch(()=>{});await writeJsonAtomic(profilesFile,pd).catch(()=>{});throw error;}
 return{success:true};
}

async function rotateCredentials() {
  const secrets = await getSecrets();
  const rotated = credentials.rotate(secrets);
  await writeJsonAtomic(secretsFile, rotated.data);
  return { count: rotated.count };
}


async function scanLocalProfile(profileId, internal = false) {
  if (!internal) {
    assertProfileNotPushing(profileId);
    invalidateTransferApproval(profileId);
  }
  if (typeof profileId !== 'string' || profileId.length > 64) throw new Error('شناسه سایت معتبر نیست.');
  const data = await getProfiles();
  const profile = data.profiles.find(item => item.id === profileId);
  if (!profile) throw new Error('پروفایل سایت پیدا نشد.');
  const policy = normalizePathPolicy(profile);
  const manifest = await scanLocalRoot(profile.localRoot, policy);
  manifest.scopeFingerprint = profileScopeFingerprint(profile);
  const safeId = createHash('sha256').update(profileId).digest('hex');
  await writeJsonAtomic(path.join(manifestsDirectory, safeId + '.json'), manifest);
  return { createdAt: manifest.createdAt, summary: manifest.summary, schemaVersion: manifest.schemaVersion };
}


async function testSftpProfile(profileId) {
  if (typeof profileId !== 'string' || profileId.length > 64) throw new Error('شناسه سایت معتبر نیست.');
  const data = await getProfiles();
  const profile = data.profiles.find(item => item.id === profileId);
  if (!profile) throw new Error('پروفایل سایت پیدا نشد.');
  if (profile.transport !== 'sftp') return { ok: false, code: 'WRONG_TRANSPORT', message: 'برای بررسی SFTP، نوع اتصال این پروفایل باید SFTP باشد.' };
  const secrets = await getSecrets();
  const password = credentials.get(secrets, profileId);
  const result = await sftpConnector.testConnection({ profile, password });
  const pendingKey = profileId;
  if (result.code === 'HOST_KEY_UNTRUSTED' && result.fingerprint) {
    pendingHostKeys.set(pendingKey, {
      fingerprint: result.fingerprint,
      host: profile.remoteHost,
      port: profile.port,
      createdAt: Date.now()
    });
  } else {
    pendingHostKeys.delete(pendingKey);
  }
  return result;
}

async function trustSftpHostKey(profileId, fingerprint) {
  assertProfileNotPushing(profileId);
  invalidateTransferApproval(profileId);
  if (typeof profileId !== 'string' || profileId.length > 64 || typeof fingerprint !== 'string') {
    throw new Error('درخواست تأیید کلید میزبان معتبر نیست.');
  }
  const pending = pendingHostKeys.get(profileId);
  if (!pending || pending.createdAt < Date.now() - 5 * 60 * 1000 ||
      !fingerprintsMatch(pending.fingerprint, fingerprint)) {
    throw new Error('اثر انگشت برای تأیید معتبر یا تازه نیست؛ ابتدا اتصال را دوباره بررسی کنید.');
  }
  const data = await getProfiles();
  const profile = data.profiles.find(item => item.id === profileId);
  if (!profile || profile.transport !== 'sftp' ||
      profile.remoteHost !== pending.host || profile.port !== pending.port) {
    pendingHostKeys.delete(profileId);
    throw new Error('مشخصات میزبان از زمان دریافت اثر انگشت تغییر کرده است؛ اتصال را دوباره بررسی کنید.');
  }
  const next = {
    version: PROFILE_VERSION,
    profiles: data.profiles.map(item => item.id === profileId
      ? { ...item, trustedHostFingerprint: pending.fingerprint, updatedAt: new Date().toISOString() }
      : item)
  };
  await writeJsonAtomic(profilesFile, next);
  pendingHostKeys.delete(profileId);
  return { success: true };
}

async function testFtpsProfile(profileId) {
  if (typeof profileId !== 'string' || profileId.length > 64) throw new Error('شناسه سایت معتبر نیست.');
  const data = await getProfiles();
  const profile = data.profiles.find(item => item.id === profileId);
  if (!profile) throw new Error('پروفایل سایت پیدا نشد.');
  if (profile.transport !== 'ftps') return { ok: false, code: 'WRONG_TRANSPORT', message: 'برای بررسی FTPS، نوع اتصال این پروفایل باید FTPS باشد.' };
  const secrets = await getSecrets();
  const password = credentials.get(secrets, profileId);
  return ftpsConnector.testConnection({ profile, password });
}


async function scanRemoteProfile(profileId, internal = false) {
  if (!internal) {
    assertProfileNotPushing(profileId);
    invalidateTransferApproval(profileId);
  }
  if (typeof profileId !== 'string' || profileId.length > 64) throw new Error('شناسه سایت معتبر نیست.');
  const data = await getProfiles();
  const profile = data.profiles.find(item => item.id === profileId);
  if (!profile) throw new Error('پروفایل سایت پیدا نشد.');
  const secrets = await getSecrets();
  const password = credentials.get(secrets, profileId);
  const policy = normalizePathPolicy(profile);
  let manifest;
  if (profile.transport === 'sftp') {
    if (!profile.trustedHostFingerprint) throw new Error('ابتدا fingerprint کلید میزبان SFTP را تأیید کن.');
    manifest = await sftpConnector.scanRemote({ profile, password, policy });
  } else if (profile.transport === 'ftps') {
    manifest = await ftpsConnector.scanRemote({ profile, password, policy });
  } else throw new Error('نوع اتصال برای اسکن ریموت پشتیبانی نمی‌شود.');
  manifest.scopeFingerprint = profileScopeFingerprint(profile);
  const safeId = createHash('sha256').update(profileId).digest('hex');
  await writeJsonAtomic(path.join(manifestsDirectory, safeId + '.remote.json'), manifest);
  return { createdAt: manifest.createdAt, summary: manifest.summary, schemaVersion: manifest.schemaVersion };
}


function profileScopeFingerprint(profile) {
  const scope = {
    localRoot: profile.localRoot,
    transport: profile.transport,
    remoteHost: profile.remoteHost,
    port: profile.port,
    remoteRoot: profile.remoteRoot,
    username: profile.username,
    trustedHostFingerprint: profile.trustedHostFingerprint || '',
    excludePatterns: profile.excludePatterns || [],
    protectedPatterns: profile.protectedPatterns || []
  };
  return createHash('sha256').update(JSON.stringify(scope)).digest('hex');
}

async function compareProfileManifests(profileId) {
  if (typeof profileId !== 'string' || profileId.length > 64) throw new Error('شناسه سایت معتبر نیست.');
  const data = await getProfiles();
  const profile = data.profiles.find(item => item.id === profileId);
  if (!profile) throw new Error('پروفایل سایت پیدا نشد.');
  const safeId = createHash('sha256').update(profileId).digest('hex');
  const readManifest = async suffix => {
    const file = path.join(manifestsDirectory, safeId + suffix);
    const value = await readJson(file, null);
    if (!value) throw new Error('ابتدا هر دو اسکن لوکال و ریموت را با موفقیت اجرا کن.');
    return value;
  };
  const [local, remote, baseline] = await Promise.all([
    readManifest('.json'), readManifest('.remote.json'), readJson(path.join(manifestsDirectory, safeId + '.baseline.json'), null)
  ]);
  const scope = profileScopeFingerprint(profile);
  if (!baseline) return compareThreeWay(null, local, remote);
  if (local.scopeFingerprint !== scope || remote.scopeFingerprint !== scope || baseline.scopeFingerprint !== scope) {
    throw new Error('تنظیمات مسیر یا اتصال سایت پس از اسکن تغییر کرده است؛ هر دو سمت را دوباره اسکن و baseline را بازبینی کن.');
  }
  return compareThreeWay(baseline, local, remote);
}

function assertProfileNotPushing(profileId) {
  if (activeTransferProfiles.has(profileId)) {
    throw new Error('برای جلوگیری از تداخل، تا پایان انتقال امکان تغییر پروفایل، اسکن، Backup یا ساخت طرح جدید این سایت وجود ندارد.');
  }
}

function invalidateTransferApproval(profileId) {
  transferApprovals.delete(profileId);
  backupSessions.delete(profileId);
}

async function buildProfileTransferPlan(profileId) {
  const comparison = await compareProfileManifests(profileId);
  return buildTransferPlan(comparison);
}

async function createProfileTransferPlan(profileId) {
  assertProfileNotPushing(profileId);
  invalidateTransferApproval(profileId);
  return buildProfileTransferPlan(profileId);
}

async function approveProfileDestructiveOperations(profileId, fingerprint, operationIds) {
  assertProfileNotPushing(profileId);
  if (typeof profileId !== 'string' || profileId.length > 64) {
    throw new Error('شناسه سایت معتبر نیست.');
  }
  const plan = await buildProfileTransferPlan(profileId);
  const selected = selectDestructiveOperations(plan, fingerprint, operationIds);

  const summary = selected.slice(0, 12).map(item =>
    (item.direction === 'push' ? 'Push' : 'Pull') + ' · ' + item.action + ' · ' +
    (item.fromPath ? item.fromPath + ' → ' + item.toPath : item.targetPath || item.sourcePath)
  ).join('\n');
  const window = BrowserWindow.getFocusedWindow();
  if (!window) throw new Error('پنجره برنامه برای دریافت تأیید در دسترس نیست.');
  const result = await dialog.showMessageBox(window, {
    type: 'warning',
    title: 'تأیید جداگانه عملیات مخرب',
    message: 'آیا موارد انتخاب‌شده را برای مراحل بعد تأیید می‌کنی؟',
    detail: summary + (selected.length > 12 ? '\nو ' + (selected.length - 12) + ' مورد دیگر' : '') +
      '\n\nاین تأیید هیچ فایلی را تغییر نمی‌دهد و به‌تنهایی مجوز اجرای انتقال نیست.',
    buttons: ['تأیید موارد انتخاب‌شده', 'انصراف'],
    defaultId: 1,
    cancelId: 1,
    noLink: true
  });
  if (result.response !== 0) return { approved: false, cancelled: true };

  const approval = {
    profileId,
    planFingerprint: fingerprint,
    operationIds: selected.map(item => item.id),
    approvedAt: new Date().toISOString(),
    expiresAt: Date.now() + 10 * 60 * 1000,
    executionEnabled: false
  };
  transferApprovals.set(profileId, approval);
  return {
    approved: true,
    approvedCount: selected.length,
    approvedAt: approval.approvedAt,
    expiresAt: new Date(approval.expiresAt).toISOString(),
    executionEnabled: false
  };
}


async function createProfileBackup(profileId, fingerprint) {
  assertProfileNotPushing(profileId);
  if (typeof profileId !== 'string' || profileId.length > 64 ||
      typeof fingerprint !== 'string' || !/^[a-f0-9]{64}$/.test(fingerprint)) {
    throw new Error('درخواست تهیه Backup معتبر نیست.');
  }
  const approval = transferApprovals.get(profileId);
  if (!approval || approval.expiresAt <= Date.now() ||
      approval.planFingerprint !== fingerprint || approval.executionEnabled !== false) {
    invalidateTransferApproval(profileId);
    throw new Error('تأیید عملیات مخرب وجود ندارد یا منقضی شده است؛ طرح را دوباره بررسی و تأیید کن.');
  }
  const plan = await buildProfileTransferPlan(profileId);
  if (plan.fingerprint !== fingerprint) {
    invalidateTransferApproval(profileId);
    throw new Error('طرح انتقال از زمان تأیید تغییر کرده است؛ ابتدا Dry-run و تأیید را تکرار کن.');
  }
  const backupPlan = buildBackupPlan(plan, approval);
  const data = await getProfiles();
  const profile = data.profiles.find(item => item.id === profileId);
  if (!profile) throw new Error('پروفایل سایت پیدا نشد.');
  const needsRemoteBackup = backupPlan.items.some(item => item.side === 'remote');
  const secrets = needsRemoteBackup ? await getSecrets() : null;
  const password = needsRemoteBackup ? credentials.get(secrets, profileId) : null;
  const readRemoteFile = async (relativePath, sink) => {
    const remotePath = path.posix.join(profile.remoteRoot, ...relativePath.split('/'));
    const reader = profile.transport === 'sftp' ? sftpConnector.readRemoteFile :
      profile.transport === 'ftps' ? ftpsConnector.readRemoteFile : null;
    if (!reader) throw new Error('روش امن خواندن فایل ریموت پشتیبانی نمی‌شود.');
    await reader({ profile, password, remotePath, sink });
  };
  const result = await createBackupSession({
    backupRoot: backupDirectory, profileId, transferPlan: plan, approval,
    localRoot: profile.localRoot, readRemoteFile
  });
  if (transferApprovals.get(profileId) !== approval || approval.expiresAt <= Date.now()) {
    throw new Error('در زمان تهیه Backup، تأیید عملیات تغییر یا منقضی شد؛ نسخه پشتیبان ذخیره شده اما برای اجرای بعدی معتبر نیست.');
  }
  const verifiedCurrentPlan = await buildProfileTransferPlan(profileId);
  if (verifiedCurrentPlan.fingerprint !== fingerprint) {
    invalidateTransferApproval(profileId);
    throw new Error('پس از تهیه Backup، وضعیت طرح تغییر کرده است؛ نسخه پشتیبان ذخیره شد اما طرح باید دوباره بررسی شود.');
  }
  backupSessions.set(profileId, {
    sessionId: result.sessionId,
    transferFingerprint: result.transferFingerprint,
    backupFingerprint: result.backupFingerprint,
    operationIds: [...approval.operationIds],
    completedAt: new Date().toISOString(),
    executionEnabled: false
  });
  return result;
}


async function executeProfilePushInternal(profileId, fingerprint) {
  if (typeof profileId !== 'string' || profileId.length > 64 ||
      typeof fingerprint !== 'string' || !/^[a-f0-9]{64}$/.test(fingerprint)) {
    throw new Error('درخواست اجرای Push معتبر نیست.');
  }
  const plan = await buildProfileTransferPlan(profileId);
  if (plan.fingerprint !== fingerprint) {
    invalidateTransferApproval(profileId);
    throw new Error('طرح Push از زمان پیش‌نمایش تغییر کرده است؛ Dry-run را دوباره اجرا کن.');
  }
  const operations = plan.operations.filter(item => item.direction === 'push');
  if (!operations.length) throw new Error('در طرح فعلی عملیات Push وجود ندارد.');

  const destructive = operations.filter(item => item.destructive);
  let approval = null;
  let backup = null;
  if (destructive.length) {
    approval = transferApprovals.get(profileId);
    const requiredIds = destructive.map(item => item.id);
    if (!approval || approval.expiresAt <= Date.now() ||
        approval.planFingerprint !== fingerprint ||
        requiredIds.some(id => !approval.operationIds.includes(id))) {
      throw new Error('تمام عملیات مخرب Push باید در همین طرح جداگانه تأیید شده باشند.');
    }
    backup = backupSessions.get(profileId);
    if (!backup || backup.transferFingerprint !== fingerprint ||
        requiredIds.some(id => !backup.operationIds.includes(id))) {
      throw new Error('پیش از Push مخرب، Backup کامل و منطبق با همین طرح لازم است.');
    }
    const verified = await verifyBackupSession({
      backupRoot: backupDirectory, profileId, sessionId: backup.sessionId,
      transferFingerprint: fingerprint, operationIds: backup.operationIds
    });
    if (backup.backupFingerprint !== verified.manifest.backupFingerprint) {
      throw new Error('اثر انگشت نسخه پشتیبان با رسید ثبت‌شده مطابقت ندارد.');
    }
    const backedRemoteIds = new Set(verified.manifest.items.filter(item => item.side === 'remote').map(item => item.operationId));
    if (requiredIds.some(id => !backedRemoteIds.has(id))) {
      throw new Error('برای یکی از مقصدهای ریموت Backup معتبر وجود ندارد؛ Push متوقف شد.');
    }
  }

  const details = operations.slice(0, 10).map(item =>
    item.action + ' · ' + (item.action === 'rename-remote' ? item.fromPath + ' → ' + item.toPath : item.targetPath) +
    (item.destructive ? ' · Backup تأیید شده' : ' · افزودن فایل')
  ).join('\n');
  const window = BrowserWindow.getFocusedWindow();
  if (!window) throw new Error('پنجره برنامه برای تأیید اجرای Push در دسترس نیست.');
  const confirmation = await dialog.showMessageBox(window, {
    type:'warning', title:'اجرای Push روی هاست',
    message:'آیا عملیات Push نمایش‌داده‌شده را روی هاست اجرا می‌کنی؟',
    detail:details + (operations.length > 10 ? '\nو ' + (operations.length - 10) + ' عملیات دیگر' : '') +
      '\n\nفایل‌های مقصد پیش از تغییر بررسی می‌شوند. عملیات مخرب فقط با Backup کامل و hash منطبق اجرا می‌شود. در صورت خطا، ادامه بسته متوقف خواهد شد.',
    buttons:['اجرای Push','انصراف'], defaultId:1, cancelId:1, noLink:true
  });
  if (confirmation.response !== 0) return { status:'cancelled', executionEnabled:false };

  const currentPlan = await buildProfileTransferPlan(profileId);
  if (currentPlan.fingerprint !== fingerprint) {
    invalidateTransferApproval(profileId);
    throw new Error('طرح پیش از اجرای Push تغییر کرده است؛ هیچ عملیاتی اجرا نشد.');
  }
  if (destructive.length) {
    const currentApproval = transferApprovals.get(profileId);
    if (currentApproval !== approval || approval.expiresAt <= Date.now()) {
      invalidateTransferApproval(profileId);
      throw new Error('تأیید عملیات مخرب منقضی یا باطل شده است؛ Push اجرا نشد.');
    }
    await verifyBackupSession({
      backupRoot: backupDirectory, profileId, sessionId: backup.sessionId,
      transferFingerprint: fingerprint, operationIds: backup.operationIds
    });
  }

  const profiles = await getProfiles();
  const profile = profiles.profiles.find(item => item.id === profileId);
  if (!profile) throw new Error('پروفایل سایت پیدا نشد.');
  const secrets = await getSecrets();
  const password = credentials.get(secrets, profileId);
  const connector = profile.transport === 'sftp' ? sftpConnector :
    profile.transport === 'ftps' ? ftpsConnector : null;
  if (!connector || typeof connector.createPushAdapter !== 'function') {
    throw new Error('روش اتصال امن برای Push پشتیبانی نمی‌شود.');
  }
  const adapter = await connector.createPushAdapter({ profile, password });
  const verifiedBackupResult = backup ? await verifyBackupSession({
    backupRoot:backupDirectory,profileId,sessionId:backup.sessionId,
    transferFingerprint:fingerprint,operationIds:backup.operationIds
  }) : null;
  if (backup && backup.backupFingerprint !== verifiedBackupResult.manifest.backupFingerprint) {
    invalidateTransferApproval(profileId);
    throw new Error('نسخه پشتیبان پیش از Push تغییر کرده است؛ عملیات متوقف شد.');
  }
  const verifiedBackup = verifiedBackupResult?.manifest || null;
  const aggregate = [];
  try {
    for (let offset=0; offset<operations.length; offset+=MAX_BATCH) {
      const batch = operations.slice(offset,offset+MAX_BATCH);
      try {
        const result = await executePushBatch({
          operations:batch, localRoot:profile.localRoot, remoteRoot:profile.remoteRoot, adapter,
          backupSession:verifiedBackup ? { items:verifiedBackup.items } : null,
          approvedOperationIds:approval?.operationIds || []
        });
        aggregate.push(...result.results);
      } catch (error) {
        aggregate.push(...(Array.isArray(error.results) ? error.results : []));
        invalidateTransferApproval(profileId);
        return {
          status:'partial', executionEnabled:false, total:operations.length,
          completed:aggregate.filter(item=>item.status==='complete'||item.status==='already-applied').length,
          results:aggregate,
          message:'Push در میانه کار متوقف شد؛ عملیات بعدی اجرا نشد. وضعیت هاست را دوباره اسکن و مقایسه کن.'
        };
      }
    }
    invalidateTransferApproval(profileId);
    return {
      status:'complete', executionEnabled:true, total:operations.length, results:aggregate,
      message:'Push تکمیل شد. برای مقایسه وضعیت جدید، هر دو سمت را دوباره اسکن کن.'
    };
  } finally {
    try { adapter.close(); } catch {}
  }
}


async function executeProfilePush(profileId, fingerprint) {
  if (typeof profileId !== 'string' || profileId.length > 64) throw new Error('شناسه سایت معتبر نیست.');
  assertProfileNotPushing(profileId);
  activeTransferProfiles.add(profileId);
  try { return await executeProfilePushInternal(profileId, fingerprint); }
  finally { activeTransferProfiles.delete(profileId); }
}


async function executeProfilePullInternal(profileId, fingerprint) {
  if (typeof profileId !== 'string' || profileId.length > 64 ||
      typeof fingerprint !== 'string' || !/^[a-f0-9]{64}$/.test(fingerprint)) {
    throw new Error('درخواست اجرای Pull معتبر نیست.');
  }
  const plan = await buildProfileTransferPlan(profileId);
  if (plan.fingerprint !== fingerprint) {
    invalidateTransferApproval(profileId);
    throw new Error('طرح Pull از زمان پیش‌نمایش تغییر کرده است؛ Dry-run را دوباره اجرا کن.');
  }
  const operations = plan.operations.filter(item => item.direction === 'pull');
  if (!operations.length) throw new Error('در طرح فعلی عملیات Pull وجود ندارد.');

  const destructive = operations.filter(item => item.destructive);
  let approval = null;
  let backup = null;
  if (destructive.length) {
    approval = transferApprovals.get(profileId);
    const requiredIds = destructive.map(item => item.id);
    if (!approval || approval.expiresAt <= Date.now() ||
        approval.planFingerprint !== fingerprint ||
        requiredIds.some(id => !approval.operationIds.includes(id))) {
      throw new Error('تمام عملیات مخرب Pull باید در همین طرح جداگانه تأیید شده باشند.');
    }
    backup = backupSessions.get(profileId);
    if (!backup || backup.transferFingerprint !== fingerprint ||
        requiredIds.some(id => !backup.operationIds.includes(id))) {
      throw new Error('پیش از Pull مخرب، Backup کامل محلی و منطبق با همین طرح لازم است.');
    }
    const verified = await verifyBackupSession({
      backupRoot:backupDirectory,profileId,sessionId:backup.sessionId,
      transferFingerprint:fingerprint,operationIds:backup.operationIds
    });
    if (backup.backupFingerprint !== verified.manifest.backupFingerprint) {
      throw new Error('اثر انگشت نسخه پشتیبان با رسید ثبت‌شده مطابقت ندارد.');
    }
    const backedLocalIds = new Set(verified.manifest.items.filter(item => item.side === 'local').map(item => item.operationId));
    if (requiredIds.some(id => !backedLocalIds.has(id))) {
      throw new Error('برای یکی از مقصدهای محلی Backup معتبر وجود ندارد؛ Pull متوقف شد.');
    }
  }

  const details = operations.slice(0,10).map(item =>
    item.action + ' · ' + (item.action === 'rename-local' ? item.fromPath + ' → ' + item.toPath : item.targetPath) +
    (item.destructive ? ' · Backup محلی تأیید شده' : ' · دریافت فایل')
  ).join('\n');
  const window = BrowserWindow.getFocusedWindow();
  if (!window) throw new Error('پنجره برنامه برای تأیید اجرای Pull در دسترس نیست.');
  const confirmation = await dialog.showMessageBox(window,{
    type:'warning',title:'اجرای Pull و تغییر فایل‌های محلی',
    message:'آیا عملیات Pull نمایش‌داده‌شده را در پوشه محلی اجرا می‌کنی؟',
    detail:details+(operations.length>10?'\nو '+(operations.length-10)+' عملیات دیگر':'')+
      '\n\nفایل‌های مبدأ ریموت و مقصد محلی دوباره بررسی می‌شوند. overwrite، حذف و rename فقط با Backup محلی کامل و تأیید جداگانه انجام می‌شوند.',
    buttons:['اجرای Pull','انصراف'],defaultId:1,cancelId:1,noLink:true
  });
  if(confirmation.response!==0)return {status:'cancelled',executionEnabled:false};

  const currentPlan=await buildProfileTransferPlan(profileId);
  if(currentPlan.fingerprint!==fingerprint){
    invalidateTransferApproval(profileId);
    throw new Error('طرح پیش از اجرای Pull تغییر کرده است؛ هیچ عملیاتی اجرا نشد.');
  }
  if(destructive.length){
    const currentApproval=transferApprovals.get(profileId);
    if(currentApproval!==approval||approval.expiresAt<=Date.now()){
      invalidateTransferApproval(profileId);
      throw new Error('تأیید عملیات مخرب منقضی یا باطل شده است؛ Pull اجرا نشد.');
    }
    await verifyBackupSession({
      backupRoot:backupDirectory,profileId,sessionId:backup.sessionId,
      transferFingerprint:fingerprint,operationIds:backup.operationIds
    });
  }

  const profiles=await getProfiles();
  const profile=profiles.profiles.find(item=>item.id===profileId);
  if(!profile)throw new Error('پروفایل سایت پیدا نشد.');
  const secrets=await getSecrets();
  const password=credentials.get(secrets,profileId);
  const connector=profile.transport==='sftp'?sftpConnector:
    profile.transport==='ftps'?ftpsConnector:null;
  if(!connector||typeof connector.createPullAdapter!=='function'){
    throw new Error('روش اتصال امن برای Pull پشتیبانی نمی‌شود.');
  }
  const verifiedBackupResult=backup?await verifyBackupSession({
    backupRoot:backupDirectory,profileId,sessionId:backup.sessionId,
    transferFingerprint:fingerprint,operationIds:backup.operationIds
  }):null;
  if(backup&&backup.backupFingerprint!==verifiedBackupResult.manifest.backupFingerprint){
    invalidateTransferApproval(profileId);
    throw new Error('نسخه پشتیبان پیش از Pull تغییر کرده است؛ عملیات متوقف شد.');
  }
  const verifiedBackup=verifiedBackupResult?.manifest||null;
  const adapter=await connector.createPullAdapter({profile,password});
  const aggregate=[];
  try{
    for(let offset=0;offset<operations.length;offset+=MAX_BATCH){
      const batch=operations.slice(offset,offset+MAX_BATCH);
      try{
        const result=await executePullBatch({
          operations:batch,localRoot:profile.localRoot,remoteRoot:profile.remoteRoot,adapter,
          backupSession:verifiedBackup?{items:verifiedBackup.items}:null,
          approvedOperationIds:approval?.operationIds||[]
        });
        aggregate.push(...result.results);
      }catch(error){
        aggregate.push(...(Array.isArray(error.results)?error.results:[]));
        invalidateTransferApproval(profileId);
        return {
          status:'partial',executionEnabled:false,total:operations.length,
          completed:aggregate.filter(item=>item.status==='complete'||item.status==='already-applied').length,
          results:aggregate,
          message:'Pull در میانه کار متوقف شد؛ عملیات بعدی اجرا نشد. وضعیت هر دو سمت را دوباره اسکن و مقایسه کن.'
        };
      }
    }
    invalidateTransferApproval(profileId);
    return {
      status:'complete',executionEnabled:true,total:operations.length,results:aggregate,
      message:'Pull تکمیل شد. برای مقایسه وضعیت جدید، هر دو سمت را دوباره اسکن کن.'
    };
  }finally{
    try{adapter.close();}catch{}
  }
}

async function executeProfilePull(profileId,fingerprint){
  if(typeof profileId!=='string'||profileId.length>64)throw new Error('شناسه سایت معتبر نیست.');
  assertProfileNotPushing(profileId);
  activeTransferProfiles.add(profileId);
  try{return await executeProfilePullInternal(profileId,fingerprint);}
  finally{activeTransferProfiles.delete(profileId);}
}

async function establishProfileBaseline(profileId, { internal = false, replaceExisting = false } = {}) {
  if (!internal) {
    assertProfileNotPushing(profileId);
    invalidateTransferApproval(profileId);
  }
  if (typeof profileId !== 'string' || profileId.length > 64) throw new Error('شناسه سایت معتبر نیست.');
  const data = await getProfiles();
  const profile = data.profiles.find(item => item.id === profileId);
  if (!profile) throw new Error('پروفایل سایت پیدا نشد.');
  const safeId = createHash('sha256').update(profileId).digest('hex');
  const readManifest = async suffix => {
    const value = await readJson(path.join(manifestsDirectory, safeId + suffix), null);
    if (!value) throw new Error('برای ثبت baseline ابتدا هر دو اسکن لوکال و ریموت را اجرا کن.');
    return value;
  };
  const [local, remote] = await Promise.all([readManifest('.json'), readManifest('.remote.json')]);
  const baselinePath = path.join(manifestsDirectory, safeId + '.baseline.json');
  const previousBaseline = await readJson(baselinePath, null);
  if (previousBaseline && !replaceExisting) {
    throw new Error('برای این سایت baseline مشترک قبلاً ثبت شده است؛ برای به‌روزرسانی، ابتدا راستی‌آزمایی انتقال را اجرا کن.');
  }
  const scope = profileScopeFingerprint(profile);
  if (local.scopeFingerprint !== scope || remote.scopeFingerprint !== scope) {
    throw new Error('تنظیمات سایت پس از اسکن تغییر کرده است؛ هر دو سمت را دوباره اسکن کن.');
  }
  const baseline = createSharedBaseline(local, remote);
  baseline.scopeFingerprint = scope;
  if (previousBaseline) {
    await writeJsonAtomic(path.join(manifestsDirectory, safeId + '.baseline.previous.json'), previousBaseline);
  }
  await writeJsonAtomic(baselinePath, baseline);
  return {
    createdAt: baseline.createdAt,
    files: baseline.entries.filter(entry => entry.disposition === 'managed').length,
    protected: baseline.entries.filter(entry => entry.disposition === 'protected').length,
    fingerprint: baseline.fingerprint,
    advanced: Boolean(previousBaseline)
  };
}

async function verifyAndAdvanceProfileBaseline(profileId) {
  if (typeof profileId !== 'string' || profileId.length > 64) throw new Error('شناسه سایت معتبر نیست.');
  assertProfileNotPushing(profileId);
  activeTransferProfiles.add(profileId);
  invalidateTransferApproval(profileId);
  try {
    const local = await scanLocalProfile(profileId, true);
    const remote = await scanRemoteProfile(profileId, true);
    const result = await establishProfileBaseline(profileId, { internal: true, replaceExisting: true });
    return {
      ...result,
      verifiedAt: new Date().toISOString(),
      localScannedAt: local.createdAt,
      remoteScannedAt: remote.createdAt,
      localSummary: local.summary,
      remoteSummary: remote.summary
    };
  } finally {
    activeTransferProfiles.delete(profileId);
  }
}


async function restoreProfileBackup(profileId,sessionId){
  assertProfileNotPushing(profileId);
  if(typeof profileId!=='string'||profileId.length>64)throw Error('شناسه سایت معتبر نیست.');
  activeTransferProfiles.add(profileId);
  let adapter=null;
  try{
    const data=await getProfiles(),profile=data.profiles.find(p=>p.id===profileId);
    if(!profile)throw Error('پروفایل سایت پیدا نشد.');
    const loaded=await loadBackupSession({backupRoot:backupDirectory,profileId,sessionId});
    const eligible=loaded.manifest.items.filter(i=>i.action&&i.resultingPath&&['upload','download','delete-local','delete-remote'].includes(i.action));
    if(!eligible.length||eligible.length!==loaded.manifest.items.length)throw Error('این نشست شامل عملیات قدیمی یا rename است و به‌صورت یکپارچه قابل Rollback نیست؛ هیچ فایلی تغییر نکرد.');
    const win=BrowserWindow.getFocusedWindow();
    if(!win)throw Error('پنجره برنامه برای تأیید بازیابی در دسترس نیست.');
    const confirm=await dialog.showMessageBox(win,{type:'warning',title:'بازیابی از Backup',message:'فایل‌ها به وضعیت قبل از عملیات برگردند؟',detail:eligible.slice(0,12).map(i=>i.side+' · '+i.resultingPath).join('\n')+'\n\nاگر مقصد تغییر کرده باشد، بازیابی متوقف می‌شود.',buttons:['بازیابی کنترل‌شده','انصراف'],defaultId:1,cancelId:1,noLink:true});
    if(confirm.response!==0)return{status:'cancelled',restored:0};
    const needsRemote=eligible.some(i=>i.side==='remote');
    if(needsRemote){
      const secrets=await getSecrets(),password=credentials.get(secrets,profileId);
      const connector=profile.transport==='sftp'?sftpConnector:profile.transport==='ftps'?ftpsConnector:null;
      if(!connector)throw Error('اتصال امن برای بازیابی ریموت در دسترس نیست.');
      adapter=await connector.createPushAdapter({profile,password});
    }
    try{return await restoreBackupSession({sessionDirectory:loaded.sessionDirectory,manifest:loaded.manifest,localRoot:profile.localRoot,remoteAdapter:adapter,remoteRoot:profile.remoteRoot});}
    catch(error){if(Array.isArray(error.results))return{status:'partial',restored:error.results.filter(x=>x.status==='restored').length,results:error.results,message:'بازیابی در میانه کار متوقف شد؛ موارد موفق باقی مانده‌اند و وضعیت مقصدها را بررسی کن.'};throw error;}
  }finally{activeTransferProfiles.delete(profileId);try{adapter?.close();}catch{}}
}

async function trackOperation(profileId, operation, task) {
  const startedAt = new Date().toISOString(), started = Date.now();
  try {
    const result = await task();
    await appendOperationHistory({directory:historyDirectory,profileId,operation,status:result?.status==='partial'||result?.status==='failed'?'failed':'success',
      startedAt,durationMs:Date.now()-started,summary:summarizeOperationResult(result),error:result?.status==='partial'?{code:'PARTIAL_OPERATION',message:result.message||'عملیات ناقص متوقف شد.'}:null});
    return result;
  } catch (error) {
    await appendOperationHistory({directory:historyDirectory,profileId,operation,status:'failed',
      startedAt,durationMs:Date.now()-started,error:{code:typeof error.code==='string'?error.code:'OPERATION_FAILED',
      message:error.message||'خطای نامشخص'}}).catch(()=>{});
    throw error;
  }
}
function summarizeOperationResult(result) {
  if(!result||typeof result!=='object')return null;
  const summary={};
  for(const key of ['status','total','successful','failed','retried','files','advanced','verifiedAt'])
    if(['string','number','boolean'].includes(typeof result[key]))summary[key]=result[key];
  return summary;
}

function registerIpc() {
  ipcMain.handle('app:get-version', () => app.getVersion());
  ipcMain.handle('profiles:list', () => listProfiles());
  ipcMain.handle('history:list', (_event, profileId) => readOperationHistory(historyDirectory,profileId,100));
  ipcMain.handle('backup:list', (_event, profileId) => listBackupSessions({backupRoot:backupDirectory,profileId}));
  ipcMain.handle('backup:restore', (_event, profileId, sessionId) => trackOperation(profileId,'بازیابی از Backup',()=>restoreProfileBackup(profileId,sessionId)));
  ipcMain.handle('profiles:save', (_event, input) => saveProfile(input));
  ipcMain.handle('profiles:delete', (_event, id) => deleteProfile(id));
  ipcMain.handle('api-key:save', (_event, profileId, token) => saveApiKey(profileId, token));
  ipcMain.handle('api-key:remove', (_event, profileId) => removeApiKey(profileId));
  ipcMain.handle('data-queue:status', (_event, profileId) => getDataQueueStatus(profileId));
  ipcMain.handle('data-sync:settings', (_event, profileId) => getDataSyncSettings(profileId));
  ipcMain.handle('data-sync:discover', (_event, profileId) => trackOperation(profileId,'بررسی مجموعه‌های داده سایت',()=>discoverSiteData(profileId)));
  ipcMain.handle('data-sync:select', (_event, profileId, selected) => saveSiteDataSelection(profileId,selected));
  ipcMain.handle('data-sync:fetch-page', (_event, profileId, collection) => trackOperation(profileId,'دریافت صفحه داده',()=>fetchSiteDataPage(profileId,collection)));
  ipcMain.handle('data-db:overview', (_event, profileId) => getDataDatabaseOverview(profileId));
  ipcMain.handle('data-db:preview-page', (_event, profileId, collection) => trackOperation(profileId,'پیش‌نمایش تغییرات داده',()=>previewSiteDataPage(profileId,collection)));
  ipcMain.handle('credentials:rotate', () => rotateCredentials());
  ipcMain.handle('scan:local', (_event, profileId) => trackOperation(profileId,'اسکن محلی',()=>scanLocalProfile(profileId)));
  ipcMain.handle('scan:remote', (_event, profileId) => trackOperation(profileId,'اسکن ریموت',()=>scanRemoteProfile(profileId)));
  ipcMain.handle('compare:three-way', (_event, profileId) => trackOperation(profileId,'مقایسه سه‌طرفه',()=>compareProfileManifests(profileId)));
  ipcMain.handle('transfer:dry-run', (_event, profileId) => trackOperation(profileId,'ساخت طرح انتقال',()=>createProfileTransferPlan(profileId)));
  ipcMain.handle('transfer:approve-destructive', (_event, profileId, fingerprint, operationIds) =>
    approveProfileDestructiveOperations(profileId, fingerprint, operationIds));
  ipcMain.handle('backup:create', (_event, profileId, fingerprint) => trackOperation(profileId,'تهیه پشتیبان',()=>createProfileBackup(profileId,fingerprint)));
  ipcMain.handle('transfer:push', (_event, profileId, fingerprint) => trackOperation(profileId,'Push',()=>executeProfilePush(profileId,fingerprint)));
  ipcMain.handle('transfer:pull', (_event, profileId, fingerprint) => trackOperation(profileId,'Pull',()=>executeProfilePull(profileId,fingerprint)));
  ipcMain.handle('compare:establish-baseline', (_event, profileId) => establishProfileBaseline(profileId));
  ipcMain.handle('transfer:verify-and-baseline', (_event, profileId) => trackOperation(profileId,'راستی‌آزمایی و ثبت baseline',()=>verifyAndAdvanceProfileBaseline(profileId)));
  ipcMain.handle('sftp:test', (_event, profileId) => testSftpProfile(profileId));
  ipcMain.handle('ftps:test', (_event, profileId) => testFtpsProfile(profileId));
  ipcMain.handle('sftp:trust-host-key', (_event, profileId, fingerprint) => trustSftpHostKey(profileId, fingerprint));
  ipcMain.handle('dialog:choose-local-folder', async () => {
    const result = await dialog.showOpenDialog({ properties: ['openDirectory'], title: 'انتخاب پوشه اصلی سایت' });
    return result.canceled ? null : result.filePaths[0];
  });
}

function createMainWindow() {
  const window = new BrowserWindow({
    width: 1180, height: 780, minWidth: 900, minHeight: 650,
    show: false, backgroundColor: '#11131a', title: 'Desktop Site Sync',
    autoHideMenuBar: true,
    webPreferences: {
      preload: path.join(__dirname, 'preload.js'),
      contextIsolation: true, nodeIntegration: false, sandbox: true
    }
  });
  window.loadFile(path.join(__dirname, 'renderer', 'index.html'));
  window.once('ready-to-show', () => window.show());
}

app.whenReady().then(async () => {
  dataDirectory = path.join(app.getPath('userData'), 'site-sync-data');
  profilesFile = path.join(dataDirectory, 'profiles.json');
  secretsFile = path.join(dataDirectory, 'secrets.enc.json');
  apiKeysFile = path.join(dataDirectory, 'api-keys.enc.json');
  dataQueueDirectory = path.join(dataDirectory, 'data-queues');
  dataSyncSettingsDirectory = path.join(dataDirectory, 'data-sync-settings');
  manifestsDirectory = path.join(dataDirectory, 'manifests');
  backupDirectory = path.join(dataDirectory, 'backups');
  historyDirectory = path.join(dataDirectory, 'history');
  await fs.mkdir(dataDirectory, { recursive: true, mode: 0o700 });
  await fs.mkdir(manifestsDirectory, { recursive: true, mode: 0o700 });
  await fs.mkdir(backupDirectory, { recursive: true, mode: 0o700 });
  await fs.mkdir(historyDirectory, { recursive: true, mode: 0o700 });
  await fs.mkdir(dataQueueDirectory, { recursive: true, mode: 0o700 });
  await fs.mkdir(dataSyncSettingsDirectory, { recursive: true, mode: 0o700 });
  const databaseBackupDirectory = path.join(dataDirectory, 'database-backups');
  await fs.mkdir(databaseBackupDirectory, { recursive: true, mode: 0o700 });
  dataDatabase = createDataDatabase({filePath:path.join(dataDirectory,'data-state.sqlite'),backupDirectory:databaseBackupDirectory,adapter:{isAvailable:()=>safeStorage.isEncryptionAvailable(),encrypt:value=>safeStorage.encryptString(value).toString('base64'),decrypt:value=>safeStorage.decryptString(Buffer.from(value,'base64'))}});
  await dataDatabase.initialize();
  dataSyncStore = createDataSyncStore({directory:dataQueueDirectory,adapter:{isAvailable:()=>safeStorage.isEncryptionAvailable(),encrypt:value=>safeStorage.encryptString(value).toString('base64'),decrypt:value=>safeStorage.decryptString(Buffer.from(value,'base64'))}});
  const profilesForRecovery = await getProfiles();
  await Promise.all(profilesForRecovery.profiles.map(profile => dataSyncStore.recoverInflight(profile.id).catch(() => null)));
  registerIpc();
  createMainWindow();
  app.on('activate', () => {
    if (BrowserWindow.getAllWindows().length === 0) createMainWindow();
  });
});

app.on('before-quit', () => { if (dataDatabase) dataDatabase.close(); });

app.on('window-all-closed', () => {
  if (process.platform !== 'darwin') app.quit();
});
