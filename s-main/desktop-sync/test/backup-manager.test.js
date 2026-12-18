const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const { PassThrough } = require('node:stream');
const { buildBackupPlan, createBackupSession, verifyBackupSession } = require('../src/backup-manager');

const digest = value => crypto.createHash('sha256').update(value).digest('hex');
const operation = (overrides={}) => ({
  id:'a'.repeat(20), action:'delete-local', direction:'pull',
  targetPath:'uploads/old.bin', fromPath:null,
  destructive:true, requiresSeparateApproval:true,
  expectedTargetHash:digest('old-content'), expectedTargetSize:11, size:11,
  ...overrides
});
const transferPlan = (operations=[operation()]) => ({
  mode:'dry-run', executionEnabled:false, fingerprint:'b'.repeat(64), operations
});
const approval = (ids=[operation().id], overrides={}) => ({
  planFingerprint:'b'.repeat(64), operationIds:ids,
  expiresAt:Date.now()+60000, executionEnabled:false, ...overrides
});
async function temporaryDirectory() {
  return fs.mkdtemp(path.join(os.tmpdir(),'site-sync-backup-'));
}

test('builds a backup-only plan for approved local and remote destructive targets',()=>{
  const local=operation();
  const remote=operation({id:'c'.repeat(20),action:'delete-remote',direction:'push',targetPath:'cache/item.bin'});
  const plan=buildBackupPlan(transferPlan([local,remote]),approval([local.id,remote.id]));
  assert.equal(plan.mode,'backup-only');
  assert.equal(plan.executionEnabled,false);
  assert.deepEqual(plan.items.map(x=>x.side),['local','remote']);
  assert.equal(plan.items[0].originalPath,'uploads/old.bin');
  assert.equal(plan.items[1].originalPath,'cache/item.bin');
});

test('uses the old path as the backup source for rename operations',()=>{
  const rename=operation({action:'rename-remote',direction:'push',fromPath:'old/name.bin',toPath:'new/name.bin',targetPath:'new/name.bin'});
  const plan=buildBackupPlan(transferPlan([rename]),approval([rename.id]));
  assert.equal(plan.items[0].side,'remote');
  assert.equal(plan.items[0].originalPath,'old/name.bin');
});

test('rejects stale, expired, malformed and mismatched approvals',()=>{
  const plan=transferPlan();
  assert.throws(()=>buildBackupPlan(plan,approval([],{})),/تأیید معتبر/);
  assert.throws(()=>buildBackupPlan(plan,approval([operation().id],{expiresAt:Date.now()-1})),/تأیید معتبر/);
  assert.throws(()=>buildBackupPlan(plan,approval([operation().id],{planFingerprint:'c'.repeat(64)})),/تأیید معتبر/);
  assert.throws(()=>buildBackupPlan({...plan,executionEnabled:true},approval()),/تأیید معتبر/);
});

test('rejects unapproved, non-destructive, unsafe-path and unverifiable targets',()=>{
  assert.throws(()=>buildBackupPlan(transferPlan(),approval(['d'.repeat(20)])),/وجود ندارد/);
  const safe=operation({destructive:false});
  assert.throws(()=>buildBackupPlan(transferPlan([safe]),approval([safe.id])),/وجود ندارد یا مخرب نیست/);
  const unsafe=operation({targetPath:'../../outside'});
  assert.throws(()=>buildBackupPlan(transferPlan([unsafe]),approval([unsafe.id])),/مسیر یا hash/);
  const noHash=operation({expectedTargetHash:null});
  assert.throws(()=>buildBackupPlan(transferPlan([noHash]),approval([noHash.id])),/مسیر یا hash/);
});

test('creates a verified local backup without changing the original file',async()=>{
  const root=await temporaryDirectory();
  const localRoot=path.join(root,'site');
  const backupRoot=path.join(root,'backups');
  await fs.mkdir(path.join(localRoot,'uploads'),{recursive:true});
  await fs.writeFile(path.join(localRoot,'uploads','old.bin'),'old-content');
  const op=operation();
  const result=await createBackupSession({
    backupRoot,profileId:'site-one',transferPlan:transferPlan([op]),approval:approval([op.id]),
    localRoot,readRemoteFile:async()=>{throw new Error('must not be called');}
  });
  assert.equal(result.status,'complete');
  assert.equal(result.itemCount,1);
  const manifest=JSON.parse(await fs.readFile(path.join(backupRoot,result.manifestPath),'utf8'));
  assert.equal(manifest.status,'complete');
  assert.equal(manifest.items[0].sha256,digest('old-content'));
  const stored=path.join(path.dirname(path.join(backupRoot,result.manifestPath)),...manifest.items[0].storedPath.split('/'));
  assert.equal(await fs.readFile(stored,'utf8'),'old-content');
  assert.equal(await fs.readFile(path.join(localRoot,'uploads','old.bin'),'utf8'),'old-content');
});

test('creates a verified remote backup through the supplied secure reader',async()=>{
  const root=await temporaryDirectory();
  const remoteContent='remote-before-change';
  const op=operation({
    id:'e'.repeat(20),action:'delete-remote',direction:'push',
    targetPath:'assets/remote.bin',expectedTargetHash:digest(remoteContent),
    expectedTargetSize:remoteContent.length,size:remoteContent.length
  });
  let requestedPath='';
  const result=await createBackupSession({
    backupRoot:path.join(root,'backups'),profileId:'site-two',transferPlan:transferPlan([op]),
    approval:approval([op.id]),localRoot:path.join(root,'local'),
    readRemoteFile:async(remotePath,sink)=>{
      requestedPath=remotePath;
      sink.end(remoteContent);
    }
  });
  assert.equal(result.status,'complete');
  assert.equal(requestedPath,'assets/remote.bin');
  const manifest=JSON.parse(await fs.readFile(path.join(root,'backups',result.manifestPath),'utf8'));
  assert.equal(manifest.items[0].side,'remote');
  const stored=path.join(path.dirname(path.join(root,'backups',result.manifestPath)),...manifest.items[0].storedPath.split('/'));
  assert.equal(await fs.readFile(stored,'utf8'),remoteContent);
});

test('marks a failed backup session and never modifies the original target',async()=>{
  const root=await temporaryDirectory();
  const localRoot=path.join(root,'site');
  await fs.mkdir(path.join(localRoot,'uploads'),{recursive:true});
  await fs.writeFile(path.join(localRoot,'uploads','old.bin'),'unexpected');
  const op=operation();
  await assert.rejects(createBackupSession({
    backupRoot:path.join(root,'backups'),profileId:'site-three',
    transferPlan:transferPlan([op]),approval:approval([op.id]),localRoot,
    readRemoteFile:async()=>{}
  }),/نسخه‌های پشتیبان کامل نشد/);
  assert.equal(await fs.readFile(path.join(localRoot,'uploads','old.bin'),'utf8'),'unexpected');
  const profileKey=crypto.createHash('sha256').update('site-three').digest('hex');
  const sessions=await fs.readdir(path.join(root,'backups',profileKey));
  assert.equal(sessions.length,1);
  const manifest=JSON.parse(await fs.readFile(path.join(root,'backups',profileKey,sessions[0],'manifest.json'),'utf8'));
  assert.equal(manifest.status,'failed');
});


test('verifies a complete backup session and rejects tampered backup bytes',async()=>{
  const root=await temporaryDirectory(),localRoot=path.join(root,'site'),backupRoot=path.join(root,'backups');
  await fs.mkdir(path.join(localRoot,'uploads'),{recursive:true});
  await fs.writeFile(path.join(localRoot,'uploads','old.bin'),'old-content');
  const op=operation();
  const result=await createBackupSession({backupRoot,profileId:'verify-site',transferPlan:transferPlan([op]),
    approval:approval([op.id]),localRoot,readRemoteFile:async()=>{}});
  const verified=await verifyBackupSession({backupRoot,profileId:'verify-site',sessionId:result.sessionId,
    transferFingerprint:result.transferFingerprint,operationIds:[op.id]});
  assert.equal(verified.manifest.status,'complete');
  const stored=path.join(verified.sessionDirectory,...verified.manifest.items[0].storedPath.split('/'));
  await fs.writeFile(stored,'tampered');
  await assert.rejects(verifyBackupSession({backupRoot,profileId:'verify-site',sessionId:result.sessionId,
    transferFingerprint:result.transferFingerprint,operationIds:[op.id]}),/راستی‌آزمایی فایل ذخیره‌شده Backup ناموفق بود/);
});
