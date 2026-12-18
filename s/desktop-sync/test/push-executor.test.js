const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const { executePushBatch, hashLocalFile, MAX_BATCH, MAX_RETRIES } = require('../src/push-executor');

const digest = value => crypto.createHash('sha256').update(value).digest('hex');
const id = 'a'.repeat(20);
const makeOperation = (overrides={}) => ({
  id, direction:'push', action:'upload', sourcePath:'assets/new.txt',
  targetPath:'assets/new.txt', sourceHash:digest('new-content'),
  expectedTargetHash:null, size:11, destructive:false,
  requiresSeparateApproval:false, ...overrides
});
function memoryAdapter(initial={}) {
  const files=new Map(Object.entries(initial));
  return {
    files,
    async exists(p){return files.has(p);},
    async hash(p){if(!files.has(p))throw Object.assign(new Error('missing'),{code:2});const value=files.get(p);return {sha256:digest(value),size:Buffer.byteLength(value)};},
    async upload(local,p){files.set(p,await fs.readFile(local,'utf8'));},
    async remove(p){files.delete(p);},
    async rename(from,to){if(!files.has(from)||files.has(to))throw new Error('rename precondition');files.set(to,files.get(from));files.delete(from);}
  };
}
async function fixture(){
  const root=await fs.mkdtemp(path.join(os.tmpdir(),'push-executor-'));
  await fs.mkdir(path.join(root,'assets'),{recursive:true});
  await fs.writeFile(path.join(root,'assets','new.txt'),'new-content');
  return root;
}

test('uploads a new file and verifies remote SHA-256 and size',async()=>{
  const localRoot=await fixture(),adapter=memoryAdapter();
  const result=await executePushBatch({operations:[makeOperation()],localRoot,remoteRoot:'/site',adapter});
  assert.equal(result.status,'complete');
  assert.equal(adapter.files.get('/site/assets/new.txt'),'new-content');
  assert.equal(result.results[0].status,'complete');
});

test('refuses overwrite without explicit approval and a backup receipt',async()=>{
  const localRoot=await fixture(),adapter=memoryAdapter({'/site/assets/new.txt':'old-content'});
  const op=makeOperation({expectedTargetHash:digest('old-content'),expectedTargetSize:11,destructive:true,requiresSeparateApproval:true});
  await assert.rejects(executePushBatch({operations:[op],localRoot,remoteRoot:'/site',adapter}),/تأیید و Backup/);
  assert.equal(adapter.files.get('/site/assets/new.txt'),'old-content');
});

test('overwrites only after the current destination hash matches and backup is bound to the operation',async()=>{
  const localRoot=await fixture(),adapter=memoryAdapter({'/site/assets/new.txt':'old-content'});
  const op=makeOperation({expectedTargetHash:digest('old-content'),expectedTargetSize:11,destructive:true,requiresSeparateApproval:true});
  const result=await executePushBatch({operations:[op],localRoot,remoteRoot:'/site',adapter,
    approvedOperationIds:[id],backupSession:{items:[{operationId:id}]}});
  assert.equal(result.status,'complete');
  assert.equal(adapter.files.get('/site/assets/new.txt'),'new-content');
});

test('stops overwrite if the destination changed after backup',async()=>{
  const localRoot=await fixture(),adapter=memoryAdapter({'/site/assets/new.txt':'newer-content'});
  const op=makeOperation({expectedTargetHash:digest('old-content'),destructive:true,requiresSeparateApproval:true});
  await assert.rejects(executePushBatch({operations:[op],localRoot,remoteRoot:'/site',adapter,
    approvedOperationIds:[id],backupSession:{items:[{operationId:id}]} }),/پس از Backup تغییر کرده/);
  assert.equal(adapter.files.get('/site/assets/new.txt'),'newer-content');
});

test('deletes a remote file only after matching hash and backup',async()=>{
  const localRoot=await fixture(),adapter=memoryAdapter({'/site/old.txt':'old-content'});
  const op=makeOperation({action:'delete-remote',sourcePath:'old.txt',targetPath:'old.txt',
    sourceHash:digest('old-content'),expectedTargetHash:digest('old-content'),
    destructive:true,requiresSeparateApproval:true});
  const result=await executePushBatch({operations:[op],localRoot,remoteRoot:'/site',adapter,
    approvedOperationIds:[id],backupSession:{items:[{operationId:id}]}});
  assert.equal(result.status,'complete');
  assert.equal(adapter.files.has('/site/old.txt'),false);
});

test('renames a remote file only when source hash matches and destination is free',async()=>{
  const localRoot=await fixture(),adapter=memoryAdapter({'/site/old.txt':'new-content'});
  const op=makeOperation({action:'rename-remote',sourcePath:'assets/new.txt',targetPath:'new.txt',
    fromPath:'old.txt',toPath:'new.txt',expectedTargetHash:digest('new-content'),
    destructive:true,requiresSeparateApproval:true});
  const result=await executePushBatch({operations:[op],localRoot,remoteRoot:'/site',adapter,
    approvedOperationIds:[id],backupSession:{items:[{operationId:id}]}});
  assert.equal(result.status,'complete');
  assert.equal(adapter.files.has('/site/old.txt'),false);
  assert.equal(adapter.files.get('/site/new.txt'),'new-content');
});

test('rejects changed local source and unsafe paths before writing',async()=>{
  const localRoot=await fixture(),adapter=memoryAdapter();
  await assert.rejects(executePushBatch({operations:[makeOperation({sourceHash:digest('different')})],localRoot,remoteRoot:'/site',adapter}),/یکسان نیست/);
  await assert.rejects(executePushBatch({operations:[makeOperation({targetPath:'../outside'})],localRoot,remoteRoot:'/site',adapter}),/مسیر یا نوع نامعتبر/);
  assert.equal(adapter.files.size,0);
});

test('retries one transient failure and stops after the retry limit',async()=>{
  const localRoot=await fixture(),adapter=memoryAdapter();
  let attempts=0;
  const flaky={...adapter,async upload(...args){attempts++;if(attempts===1)throw Object.assign(new Error('reset'),{code:'ECONNRESET'});return adapter.upload(...args);}};
  const result=await executePushBatch({operations:[makeOperation()],localRoot,remoteRoot:'/site',adapter:flaky});
  assert.equal(attempts,2);assert.equal(result.status,'complete');
  assert.equal(MAX_RETRIES,1);assert.equal(MAX_BATCH,25);
});

test('stops the batch after the first failed operation',async()=>{
  const localRoot=await fixture(),adapter=memoryAdapter();
  const first=makeOperation({id:'a'.repeat(20),sourceHash:digest('new-content')});
  const second=makeOperation({id:'b'.repeat(20),sourcePath:'assets/missing.txt',targetPath:'assets/missing.txt'});
  await assert.rejects(executePushBatch({operations:[first,second],localRoot,remoteRoot:'/site',adapter}),error=>{
    assert.equal(error.results.length,2);
    assert.equal(error.failedOperationId,second.id);
    return true;
  });
  assert.equal(adapter.files.get('/site/assets/new.txt'),'new-content');
  assert.equal(adapter.files.has('/site/assets/missing.txt'),false);
});

test('rejects a batch larger than the fixed operation limit',async()=>{
  const localRoot=await fixture(),adapter=memoryAdapter();
  const operations=Array.from({length:MAX_BATCH+1},(_,i)=>makeOperation({id:i.toString(16).padStart(20,'0')}));
  await assert.rejects(executePushBatch({operations,localRoot,remoteRoot:'/site',adapter}),/حداکثر ۲۵/);
});

test('hashLocalFile refuses symbolic links',async()=>{
  const root=await fixture();
  const link=path.join(root,'assets','link.txt');
  await fs.symlink(path.join(root,'assets','new.txt'),link);
  await assert.rejects(hashLocalFile(root,'assets/link.txt'),/symlink/);
});


test('treats a previously completed overwrite as already applied',async()=>{
  const localRoot=await fixture(),adapter=memoryAdapter({'/site/assets/new.txt':'new-content'});
  const op=makeOperation({expectedTargetHash:digest('old-content'),expectedTargetSize:11,destructive:true,requiresSeparateApproval:true});
  const result=await executePushBatch({operations:[op],localRoot,remoteRoot:'/site',adapter,
    approvedOperationIds:[id],backupSession:{items:[{operationId:id}]}});
  assert.equal(result.results[0].status,'already-applied');
  assert.equal(adapter.files.get('/site/assets/new.txt'),'new-content');
});

test('rejects a local rename source that no longer matches the planned hash',async()=>{
  const localRoot=await fixture(),adapter=memoryAdapter({'/site/old.txt':'new-content'});
  const op=makeOperation({action:'rename-remote',sourcePath:'assets/new.txt',targetPath:'new.txt',
    fromPath:'old.txt',toPath:'new.txt',sourceHash:digest('different'),
    expectedTargetHash:digest('new-content'),destructive:true,requiresSeparateApproval:true});
  await assert.rejects(executePushBatch({operations:[op],localRoot,remoteRoot:'/site',adapter,
    approvedOperationIds:[id],backupSession:{items:[{operationId:id}]}}),/فایل محلی با منبع ثبت‌شده/);
  assert.equal(adapter.files.has('/site/old.txt'),true);
});
