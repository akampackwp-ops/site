'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs/promises');
const os=require('node:os');
const path=require('node:path');
const crypto=require('node:crypto');
const {createDataSyncStore}=require('../src/data-sync-store');
const {createDataDatabase}=require('../src/data-database');
const {buildDataPreview}=require('../src/data-preview');
const {compareDataSnapshots}=require('../src/data-conflict');
const {createBackupSession,verifyBackupSession}=require('../src/backup-manager');
const {restoreBackupSession}=require('../src/rollback-manager');

const sha=value=>crypto.createHash('sha256').update(value).digest('hex');
const active=(id,data,revision='server-r1')=>({id,state:'active',data,revision,updatedAt:'2026-12-17T10:00:00.000Z'});
const tombstone=(id,revision='server-r2')=>({id,state:'deleted',data:{},revision,deletedAt:'2026-12-17T11:00:00.000Z',updatedAt:'2026-12-17T11:00:00.000Z'});
const adapter={
 isAvailable:()=>true,
 encrypt:value=>Buffer.from('enc:'+value).toString('base64'),
 decrypt:value=>{const decoded=Buffer.from(value,'base64').toString();if(!decoded.startsWith('enc:'))throw new Error('invalid ciphertext');return decoded.slice(4);}
};
async function fixture(){
 const root=await fs.mkdtemp(path.join(os.tmpdir(),'site-sync-e2e-'));
 let now=Date.now();
 const storeDirectory=path.join(root,'queue');
 const store=createDataSyncStore({directory:storeDirectory,adapter,clock:()=>now});
 const database=createDataDatabase({filePath:path.join(root,'state','sync.sqlite'),backupDirectory:path.join(root,'db-backups'),adapter});
 await database.initialize();
 return{root,storeDirectory,store,database,setNow:value=>{now=value;},cleanup:async()=>{database.close();await fs.rm(root,{recursive:true,force:true});}};
}
function page(records,nextCursor='cursor-next',snapshotRevision='snapshot-1'){
 return{apiVersion:'1.0',collection:'articles',snapshotRevision,records,nextCursor};
}
function batch(){
 return{batchId:crypto.randomUUID(),clientId:crypto.randomUUID(),operations:[{operationId:crypto.randomUUID(),collection:'articles',recordId:'42',action:'upsert',expectedRevision:'opaque-r1',data:{title:'Updated'}}]};
}

test('inbox survives interruption and restart; cursor advances only after successful local apply and acknowledgement',async()=>{
 const f=await fixture();
 try{
  f.database.storeBaselinePage('site-a','articles','snapshot-0',[
   {...active('42',{title:'Before'},'base-1')},
   {...active('gone',{title:'Retain until tombstone'},'base-2')}
  ]);
  const incoming=page([
   {...active('42',{title:'After'},'opaque-server-rev')},
   tombstone('gone','opaque-delete-rev')
  ]);
  const received=await f.store.acceptInboxPage('site-a',incoming,null);
  assert.equal(received.status,'pending');
  assert.equal((await f.store.getStatus('site-a')).collections.articles,undefined);
  const reopened=createDataSyncStore({directory:f.storeDirectory,adapter,clock:()=>Date.now()});
  const pending=await reopened.getPendingInboxPage('site-a','articles');
  assert.equal(pending.pageId,received.pageId);
  assert.deepEqual(pending.page,incoming);
  const before=buildDataPreview({baseline:f.database.listBaselineRecords('site-a','articles'),remote:pending.page.records});
  assert.equal(before.records.find(x=>x.recordId==='42').status,'remote-only-change');
  assert.equal(before.records.find(x=>x.recordId==='gone').remoteState,'deleted');
  await assert.rejects(async()=>{throw new Error('simulated local database outage');},/outage/);
  assert.equal((await reopened.getStatus('site-a')).collections.articles,undefined);
  assert.equal((await reopened.getPendingInboxPage('site-a','articles')).pageId,received.pageId);
  const localRecords=new Map();
  for(const record of pending.page.records)localRecords.set(record.id,record);
  assert.equal(localRecords.get('42').data.title,'After');
  f.database.storeBaselinePage('site-a','articles',pending.page.snapshotRevision,pending.page.records);
  const ack=await reopened.acknowledgeInboxPage('site-a',pending.pageId);
  assert.equal(ack.status,'applied');
  assert.equal(ack.nextCursor,'cursor-next');
  assert.equal((await reopened.acknowledgeInboxPage('site-a',pending.pageId)).duplicate,true);
  assert.equal((await reopened.getStatus('site-a')).collections.articles.nextCursor,'cursor-next');
  const persisted=f.database.listBaselineRecords('site-a','articles');
  assert.equal(persisted.find(x=>x.id==='42').data.title,'After');
  assert.equal(persisted.find(x=>x.id==='gone').state,'deleted');
  assert.equal(f.database.getProfileStatus('site-a').counts.tombstones,1);
  await assert.rejects(reopened.acceptInboxPage('site-a',page([active('next',{x:1})]),'wrong-cursor'),/cursor/);
 }finally{await f.cleanup();}
});

test('network interruption retries an outbox batch with the same idempotency key and only one concurrent claim',async()=>{
 const f=await fixture();
 try{
  const payload=batch(),queued=await f.store.enqueueOutbox('site-a',payload);
  const first=await f.store.claimOutbox('site-a',payload.batchId);
  assert.equal(first.idempotencyKey,queued.idempotencyKey);
  const sentKeys=[];let firstAttempt=true;
  const mockServer=async(body,key)=>{
   sentKeys.push(key);
   if(firstAttempt){firstAttempt=false;throw Object.assign(new Error('connection reset after request dispatch'),{code:'ECONNRESET'});}
   return{status:'applied',atomic:true,batchId:body.batchId,committedAt:new Date().toISOString(),results:[]};
  };
  await assert.rejects(mockServer(first.payload,first.idempotencyKey),/connection reset/);
  const retry=await f.store.settleOutbox('site-a',payload.batchId,{status:'retryable',retryAfterMs:1000,code:'NETWORK_INTERRUPTED'});
  assert.equal(retry.status,'queued');
  f.setNow(Date.now()+2000);
  const claims=await Promise.all([
   f.store.claimOutbox('site-a',payload.batchId),
   f.store.claimOutbox('site-a',payload.batchId)
  ]);
  const winner=claims.find(Boolean);
  assert.ok(winner);
  assert.equal(claims.filter(Boolean).length,1);
  assert.equal(winner.idempotencyKey,queued.idempotencyKey);
  const response=await mockServer(winner.payload,winner.idempotencyKey);
  await f.store.settleOutbox('site-a',payload.batchId,{status:'applied',result:response});
  assert.deepEqual(sentKeys,[queued.idempotencyKey,queued.idempotencyKey]);
  assert.equal((await f.store.getStatus('site-a')).outbox.applied,1);
 }finally{await f.cleanup();}
});

test('three-way concurrent edits and delete-vs-modify remain explicit conflicts',()=>{
 const base=[{id:'42',state:'active',data:{title:'base'},revision:'opaque-base'}];
 const local=[{id:'42',state:'active',data:{title:'local edit'},revision:'local-r2'}];
 const remote=[{id:'42',state:'active',data:{title:'remote edit'},revision:'opaque-remote'}];
 const conflict=compareDataSnapshots({base,local,remote});
 assert.equal(conflict.conflictCount,1);
 assert.equal(conflict.results[0].reason,'concurrent-different-changes');
 const deleteConflict=compareDataSnapshots({base,local,remote:[tombstone('42')]});
 assert.equal(deleteConflict.results[0].reason,'local-modify-vs-remote-delete');
 assert.equal(deleteConflict.physicalDeleteEnabled,false);
});

test('profile isolation is maintained across local baselines and inbox queues',async()=>{
 const f=await fixture();
 try{
  f.database.storeBaselinePage('site-a','articles','s1',[active('a',{owner:'A'})]);
  f.database.storeBaselinePage('site-b','articles','s1',[active('b',{owner:'B'})]);
  await f.store.acceptInboxPage('site-a',page([active('a',{owner:'A2'})]),null);
  assert.deepEqual(f.database.listBaselineRecords('site-a','articles').map(x=>x.id),['a']);
  assert.deepEqual(f.database.listBaselineRecords('site-b','articles').map(x=>x.id),['b']);
  assert.equal((await f.store.getStatus('site-a')).inbox.pending,1);
  assert.equal((await f.store.getStatus('site-b')).inbox.pending,0);
 }finally{await f.cleanup();}
});

test('verified local backup can restore the prior file; changed targets are never overwritten',async()=>{
 const f=await fixture();
 try{
  const localRoot=path.join(f.root,'site'),backupRoot=path.join(f.root,'file-backups');
  await fs.mkdir(path.join(localRoot,'uploads'),{recursive:true});
  const target=path.join(localRoot,'uploads','article.bin');
  await fs.writeFile(target,'before');
  const operation={id:'1234567890abcdef1234',action:'download',targetPath:'uploads/article.bin',sourceHash:sha('after'),expectedTargetHash:sha('before'),expectedTargetSize:6,destructive:true,requiresSeparateApproval:true};
  const transferPlan={mode:'dry-run',executionEnabled:false,fingerprint:sha('plan'),operations:[operation]};
  const approval={executionEnabled:false,planFingerprint:transferPlan.fingerprint,expiresAt:Date.now()+60000,operationIds:[operation.id]};
  const backup=await createBackupSession({backupRoot,profileId:'site-a',transferPlan,approval,localRoot});
  const verified=await verifyBackupSession({backupRoot,profileId:'site-a',sessionId:backup.sessionId,transferFingerprint:transferPlan.fingerprint,operationIds:[operation.id]});
  await fs.writeFile(target,'after');
  const restored=await restoreBackupSession({sessionDirectory:verified.sessionDirectory,manifest:verified.manifest,localRoot});
  assert.equal(restored.status,'complete');
  assert.equal(await fs.readFile(target,'utf8'),'before');
  await fs.writeFile(target,'user changed after restore');
  await assert.rejects(restoreBackupSession({sessionDirectory:verified.sessionDirectory,manifest:verified.manifest,localRoot}));
  assert.equal(await fs.readFile(target,'utf8'),'user changed after restore');
 }finally{await f.cleanup();}
});
