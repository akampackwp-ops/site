const test = require('node:test');
const assert = require('node:assert/strict');
const { buildTransferPlan, validPath } = require('../src/transfer-plan');

const hash = n => String(n).padStart(64,'0');
const entry = (n,size=10) => ({disposition:'managed',sha256:hash(n),size});
const item = (path,status,changeType,baseline,local,remote,extra={}) =>
  ({path,status,changeType,baseline,local,remote,...extra});
const result = changes => ({status:'compared',comparedAt:'2026-01-01T00:00:00.000Z',baselineFingerprint:'a'.repeat(64),changes});

test('validates relative paths and rejects traversal or absolute paths',()=>{
  assert.equal(validPath('assets/image.webp'),true);
  assert.equal(validPath('../secret'),false);
  assert.equal(validPath('/etc/passwd'),false);
  assert.equal(validPath('C:/Windows/system.ini'),false);
  assert.equal(validPath('folder\\file.txt'),false);
  assert.equal(validPath(''),false);
});

test('plans one-sided additions and modifications in the correct direction',()=>{
  const plan=buildTransferPlan(result([
    item('push-new','localOnly','addLocal',null,entry(1),null),
    item('push-edit','localOnly','modifyLocal',entry(2),entry(3),entry(2)),
    item('pull-new','remoteOnly','addRemote',null,null,entry(4)),
    item('pull-edit','remoteOnly','modifyRemote',entry(5),entry(5),entry(6))
  ]));
  assert.equal(plan.mode,'dry-run');
  assert.equal(plan.executionEnabled,false);
  assert.equal(plan.summary.push,2);
  assert.equal(plan.summary.pull,2);
  assert.deepEqual(plan.operations.map(x=>x.action),['download','download','upload','upload']);
  assert.ok(plan.operations.every(x=>x.sourceHash && x.expectedTargetHash!==undefined));
  const overwritten=plan.operations.find(x=>x.action==='upload');
  assert.equal(overwritten.expectedTargetSize,10);
});

test('deletions are explicitly marked destructive and require separate approval',()=>{
  const plan=buildTransferPlan(result([
    item('gone-remote','localOnly','deleteLocal',entry(1),null,entry(1)),
    item('gone-local','remoteOnly','deleteRemote',entry(2),entry(2),null)
  ]));
  assert.equal(plan.summary.destructive,2);
  assert.ok(plan.operations.every(x=>x.requiresSeparateApproval));
  assert.deepEqual(plan.operations.map(x=>x.action),['delete-local','delete-remote']);
});

test('plans unambiguous renames but skips rename when destination already exists',()=>{
  const plan=buildTransferPlan(result([
    item('old-a','renameLocal','rename',entry(1),entry(1),entry(1),{oldPath:'old-a',newPathLocal:'new-a'}),
    item('old-b','renameRemote','rename',entry(2),entry(2),entry(2),{oldPath:'old-b',newPathRemote:'new-b'}),
    item('old-c','renameLocal','rename',entry(3),entry(3),entry(3),{oldPath:'old-c',newPathLocal:'taken'}),
    item('taken','remoteOnly','addRemote',null,null,entry(9))
  ]));
  assert.equal(plan.operations.length,3);
  assert.equal(plan.operations.filter(x=>x.action.startsWith('rename-')).length,2);
  assert.ok(plan.operations.filter(x=>x.action.startsWith('rename-')).every(x=>x.destructive));
  assert.equal(plan.skipped.some(x=>x.path==='old-c'),true);
});

test('conflicts, protected, uncomparable and identical changes never become operations',()=>{
  const plan=buildTransferPlan(result([
    item('conflict','conflict','modifyBothDifferent',entry(1),entry(2),entry(3)),
    item('.env','protected','uncomparable',entry(1),entry(1),entry(1)),
    item('unknown','uncomparable','uncomparable',null,{disposition:'managed',sha256:null},null),
    item('same','sameChange','modifyBothSame',entry(1),entry(2),entry(2)),
    item('stable','unchanged','unchanged',entry(1),entry(1),entry(1))
  ]));
  assert.equal(plan.operations.length,0);
  assert.equal(plan.summary.skipped,5);
});

test('refuses overwrite or deletion when the existing target has no verifiable hash',()=>{
  const plan=buildTransferPlan(result([
    item('unknown-target','localOnly','modifyLocal',entry(1),entry(2),{disposition:'managed',sha256:null,size:10}),
    item('unknown-delete-target','localOnly','deleteLocal',entry(3),null,{disposition:'managed',sha256:null,size:10})
  ]));
  assert.equal(plan.operations.length,0);
  assert.equal(plan.skipped.length,2);
  assert.ok(plan.skipped.every(x=>/مقصد hash معتبر ندارد/.test(x.reason)));
});

test('refuses missing baseline comparison and missing source hashes',()=>{
  assert.throws(()=>buildTransferPlan({status:'baseline-missing',changes:[]}),/مقایسه معتبر/);
  const plan=buildTransferPlan(result([item('no-hash','localOnly','addLocal',null,{disposition:'managed',sha256:null},null)]));
  assert.equal(plan.operations.length,0);
  assert.match(plan.skipped[0].reason,/hash معتبر/);
});
