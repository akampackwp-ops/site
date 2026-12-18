const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const { executePullBatch, hashLocalFile, MAX_BATCH, MAX_RETRIES } = require('../src/pull-executor');

const digest = value => crypto.createHash('sha256').update(value).digest('hex');
const operationId = 'a'.repeat(20);
function makeOperation(overrides = {}) {
  return {
    id:operationId,direction:'pull',action:'download',
    sourcePath:'assets/file.txt',targetPath:'assets/file.txt',
    sourceHash:digest('remote-new'),expectedTargetHash:null,
    size:10,expectedTargetSize:null,destructive:false,requiresSeparateApproval:false,
    ...overrides
  };
}
function memoryAdapter(initial = {}) {
  const files = new Map(Object.entries(initial));
  return {
    files,
    async exists(remotePath){return files.has(remotePath);},
    async hash(remotePath){
      if(!files.has(remotePath))throw Object.assign(new Error('missing'),{code:2});
      const value=files.get(remotePath);
      return {sha256:digest(value),size:Buffer.byteLength(value)};
    },
    async download(remotePath,sink){
      if(!files.has(remotePath))throw Object.assign(new Error('missing'),{code:2});
      await new Promise((resolve,reject)=>{sink.once('error',reject);sink.end(files.get(remotePath),resolve);});
    },
    close(){}
  };
}
async function fixture(){
  const root=await fs.mkdtemp(path.join(os.tmpdir(),'pull-executor-'));
  await fs.mkdir(path.join(root,'assets'),{recursive:true});
  return root;
}
const localBackup = id => ({items:[{operationId:id,side:'local'}]});

test('downloads a new remote file through a temporary file and verifies hash and size',async()=>{
  const root=await fixture(),adapter=memoryAdapter({'/site/assets/file.txt':'remote-new'});
  const result=await executePullBatch({operations:[makeOperation()],localRoot:root,remoteRoot:'/site',adapter});
  assert.equal(result.status,'complete');
  assert.equal(await fs.readFile(path.join(root,'assets/file.txt'),'utf8'),'remote-new');
  assert.equal(result.results[0].status,'complete');
});

test('overwrites a local file only with approval and a matching local backup receipt',async()=>{
  const root=await fixture();
  await fs.writeFile(path.join(root,'assets/file.txt'),'local-old');
  const adapter=memoryAdapter({'/site/assets/file.txt':'remote-new'});
  const op=makeOperation({expectedTargetHash:digest('local-old'),expectedTargetSize:9,destructive:true,requiresSeparateApproval:true});
  await assert.rejects(executePullBatch({operations:[op],localRoot:root,remoteRoot:'/site',adapter}),/Backup محلی/);
  assert.equal(await fs.readFile(path.join(root,'assets/file.txt'),'utf8'),'local-old');
  const result=await executePullBatch({operations:[op],localRoot:root,remoteRoot:'/site',adapter,
    approvedOperationIds:[operationId],backupSession:localBackup(operationId)});
  assert.equal(result.status,'complete');
  assert.equal(await fs.readFile(path.join(root,'assets/file.txt'),'utf8'),'remote-new');
});

test('refuses overwrite when local destination changed after dry-run',async()=>{
  const root=await fixture();
  await fs.writeFile(path.join(root,'assets/file.txt'),'changed-locally');
  const adapter=memoryAdapter({'/site/assets/file.txt':'remote-new'});
  const op=makeOperation({expectedTargetHash:digest('local-old'),destructive:true,requiresSeparateApproval:true});
  await assert.rejects(executePullBatch({operations:[op],localRoot:root,remoteRoot:'/site',adapter,
    approvedOperationIds:[operationId],backupSession:localBackup(operationId)}),/از زمان Dry-run تغییر کرده/);
  assert.equal(await fs.readFile(path.join(root,'assets/file.txt'),'utf8'),'changed-locally');
});

test('refuses a remote source that changed after dry-run',async()=>{
  const root=await fixture(),adapter=memoryAdapter({'/site/assets/file.txt':'different'});
  await assert.rejects(executePullBatch({operations:[makeOperation()],localRoot:root,remoteRoot:'/site',adapter}),/منبع ریموت پس از Dry-run تغییر کرده/);
  await assert.rejects(fs.access(path.join(root,'assets/file.txt')));
});

test('deletes a local file only after the remote deletion is confirmed and backup is present',async()=>{
  const root=await fixture();
  await fs.writeFile(path.join(root,'assets/file.txt'),'local-old');
  const adapter=memoryAdapter();
  const op=makeOperation({action:'delete-local',sourcePath:'assets/file.txt',targetPath:'assets/file.txt',
    sourceHash:digest('local-old'),expectedTargetHash:digest('local-old'),size:9,
    destructive:true,requiresSeparateApproval:true});
  const result=await executePullBatch({operations:[op],localRoot:root,remoteRoot:'/site',adapter,
    approvedOperationIds:[operationId],backupSession:localBackup(operationId)});
  assert.equal(result.status,'complete');
  await assert.rejects(fs.access(path.join(root,'assets/file.txt')));
});

test('refuses local deletion if the remote source is still present',async()=>{
  const root=await fixture();
  await fs.writeFile(path.join(root,'assets/file.txt'),'local-old');
  const adapter=memoryAdapter({'/site/assets/file.txt':'local-old'});
  const op=makeOperation({action:'delete-local',sourcePath:'assets/file.txt',targetPath:'assets/file.txt',
    sourceHash:digest('local-old'),expectedTargetHash:digest('local-old'),
    destructive:true,requiresSeparateApproval:true});
  await assert.rejects(executePullBatch({operations:[op],localRoot:root,remoteRoot:'/site',adapter,
    approvedOperationIds:[operationId],backupSession:localBackup(operationId)}),/هنوز وجود دارد/);
  assert.equal(await fs.readFile(path.join(root,'assets/file.txt'),'utf8'),'local-old');
});

test('renames a local file only when remote and local hashes match',async()=>{
  const root=await fixture();
  await fs.writeFile(path.join(root,'assets/old.txt'),'remote-new');
  const adapter=memoryAdapter({'/site/assets/new.txt':'remote-new'});
  const op=makeOperation({action:'rename-local',sourcePath:'assets/new.txt',targetPath:'assets/new.txt',
    fromPath:'assets/old.txt',toPath:'assets/new.txt',sourceHash:digest('remote-new'),
    expectedTargetHash:digest('remote-new'),size:10,destructive:true,requiresSeparateApproval:true});
  const result=await executePullBatch({operations:[op],localRoot:root,remoteRoot:'/site',adapter,
    approvedOperationIds:[operationId],backupSession:localBackup(operationId)});
  assert.equal(result.status,'complete');
  assert.equal(await fs.readFile(path.join(root,'assets/new.txt'),'utf8'),'remote-new');
  await assert.rejects(fs.access(path.join(root,'assets/old.txt')));
});

test('retries one transient download failure and stops at the retry limit',async()=>{
  const root=await fixture(),adapter=memoryAdapter({'/site/assets/file.txt':'remote-new'});
  let attempts=0;
  const flaky={...adapter,async download(...args){attempts++;if(attempts===1)throw Object.assign(new Error('reset'),{code:'ECONNRESET'});return adapter.download(...args);}};
  const result=await executePullBatch({operations:[makeOperation()],localRoot:root,remoteRoot:'/site',adapter:flaky});
  assert.equal(attempts,2);
  assert.equal(result.status,'complete');
  assert.equal(MAX_RETRIES,1);
});

test('stops the batch after the first failed operation and preserves prior success',async()=>{
  const root=await fixture(),adapter=memoryAdapter({'/site/assets/file.txt':'remote-new'});
  const first=makeOperation({id:'a'.repeat(20)});
  const second=makeOperation({id:'b'.repeat(20),sourcePath:'assets/missing.txt',targetPath:'assets/missing.txt',sourceHash:digest('missing')});
  await assert.rejects(executePullBatch({operations:[first,second],localRoot:root,remoteRoot:'/site',adapter}),error=>{
    assert.equal(error.results.length,2);
    assert.equal(error.failedOperationId,second.id);
    return true;
  });
  assert.equal(await fs.readFile(path.join(root,'assets/file.txt'),'utf8'),'remote-new');
  await assert.rejects(fs.access(path.join(root,'assets/missing.txt')));
});

test('rejects symlink destinations and unsafe relative paths',async()=>{
  const root=await fixture();
  const outside=path.join(root,'outside.txt');
  await fs.writeFile(outside,'outside');
  await fs.symlink(outside,path.join(root,'assets/link.txt'));
  const adapter=memoryAdapter({'/site/assets/link.txt':'remote-new'});
  await assert.rejects(executePullBatch({operations:[makeOperation({sourcePath:'assets/link.txt',targetPath:'assets/link.txt'})],
    localRoot:root,remoteRoot:'/site',adapter}),/symlink/);
  await assert.rejects(executePullBatch({operations:[makeOperation({targetPath:'../outside.txt'})],
    localRoot:root,remoteRoot:'/site',adapter}),/مسیر یا نوع نامعتبر/);
  assert.equal(await fs.readFile(outside,'utf8'),'outside');
});

test('rejects remote root traversal and oversized batches',async()=>{
  const root=await fixture(),adapter=memoryAdapter({'/site/assets/file.txt':'remote-new'});
  await assert.rejects(executePullBatch({operations:[makeOperation()],localRoot:root,remoteRoot:'/site/../outside',adapter}),/ریشه مبدأ ریموت/);
  const ops=Array.from({length:MAX_BATCH+1},(_,i)=>makeOperation({id:i.toString(16).padStart(20,'0')}));
  await assert.rejects(executePullBatch({operations:ops,localRoot:root,remoteRoot:'/site',adapter}),/حداکثر ۲۵/);
});


test('preserves a concurrently changed local destination and removes staged download',async()=>{
  const root=await fixture();
  await fs.writeFile(path.join(root,'assets/file.txt'),'local-old');
  const base=memoryAdapter({'/site/assets/file.txt':'remote-new'});
  const adapter={...base,async download(remote,sink){
    await base.download(remote,sink);
    await fs.writeFile(path.join(root,'assets/file.txt'),'changed-during-download');
  }};
  const op=makeOperation({expectedTargetHash:digest('local-old'),expectedTargetSize:9,
    destructive:true,requiresSeparateApproval:true});
  await assert.rejects(executePullBatch({operations:[op],localRoot:root,remoteRoot:'/site',adapter,
    approvedOperationIds:[operationId],backupSession:localBackup(operationId)}),/هنگام دریافت تغییر کرد/);
  assert.equal(await fs.readFile(path.join(root,'assets/file.txt'),'utf8'),'changed-during-download');
  const names=await fs.readdir(path.join(root,'assets'));
  assert.deepEqual(names,['file.txt']);
});


test('rejects a remote file that changes while its stream is being downloaded',async()=>{
  const root=await fixture();
  const base=memoryAdapter({'/site/assets/file.txt':'remote-new'});
  const adapter={...base,async download(remote,sink){
    await new Promise((resolve,reject)=>{sink.once('error',reject);sink.end('tampered-data',resolve);});
  }};
  await assert.rejects(executePullBatch({operations:[makeOperation()],localRoot:root,remoteRoot:'/site',adapter}),/SHA-256 یا اندازه فایل دریافت‌شده/);
  const names=await fs.readdir(path.join(root,'assets'));
  assert.deepEqual(names,[]);
});
