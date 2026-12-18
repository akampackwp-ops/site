const test = require('node:test');
const assert = require('node:assert/strict');
const { createSharedBaseline, compareThreeWay } = require('../src/three-way-compare');

const hash = n => String(n).padStart(64,'0');
const manifest = entries => ({schemaVersion:1,createdAt:new Date().toISOString(),entries});
const file = (name, value, disposition='managed') => ({
  path:name,type:'file',disposition,size:4,mtimeMs:10,
  sha256:disposition==='managed'?hash(value):null
});

test('creates a shared baseline only from identical local and remote manifests',()=>{
  const base=createSharedBaseline(manifest([file('a',1)]),manifest([file('a',1)]));
  assert.equal(base.entries.length,1);
  assert.match(base.fingerprint,/^[a-f0-9]{64}$/);
  assert.throws(()=>createSharedBaseline(manifest([file('a',1)]),manifest([file('a',2)])),/یکسان/);
  assert.throws(()=>createSharedBaseline(manifest([file('a',1)]),manifest([])),/کاملاً یکسان/);
  const protectedBase=createSharedBaseline(manifest([file('.env',0,'protected')]),manifest([file('.env',9,'protected')]));
  assert.equal(protectedBase.entries[0].disposition,'protected');
});

test('detects local-only, remote-only, same changes and conflicts',()=>{
  const base=manifest([file('stable',1),file('local',1),file('remote',1),file('both',1),file('conflict',1)]);
  const local=manifest([file('stable',1),file('local',2),file('remote',1),file('both',2),file('conflict',2)]);
  const remote=manifest([file('stable',1),file('local',1),file('remote',2),file('both',2),file('conflict',3)]);
  const result=compareThreeWay(base,local,remote);
  assert.deepEqual({unchanged:result.counts.unchanged,localOnly:result.counts.localOnly,remoteOnly:result.counts.remoteOnly,sameChange:result.counts.sameChange,conflict:result.counts.conflict,protected:result.counts.protected},{unchanged:1,localOnly:1,remoteOnly:1,sameChange:1,conflict:1,protected:0});
  assert.equal(result.changes.find(x=>x.path==='conflict').status,'conflict');
});

test('treats a deletion on both sides as the same change and protects protected paths',()=>{
  const base=manifest([file('gone',1),file('.env',0,'protected')]);
  const local=manifest([file('.env',0,'protected')]);
  const remote=manifest([file('.env',0,'protected')]);
  const result=compareThreeWay(base,local,remote);
  assert.equal(result.changes.find(x=>x.path==='gone').status,'sameChange');
  assert.equal(result.changes.find(x=>x.path==='.env').status,'protected');
});

test('rejects duplicate paths and malformed hashes',()=>{
  assert.throws(()=>compareThreeWay(manifest([file('a',1)]),manifest([file('a',1),file('a',2)]),manifest([])),/تکراری/);
  const bad=file('bad',1); bad.sha256='not-a-hash';
  assert.throws(()=>compareThreeWay(manifest([]),manifest([bad]),manifest([])),/هش/);
});


test('classifies local and remote additions and divergent simultaneous additions',()=>{
  const base=manifest([]);
  const result=compareThreeWay(base,
    manifest([file('local-new',1),file('same-new',2),file('different-new',3)]),
    manifest([file('remote-new',4),file('same-new',2),file('different-new',5)]));
  const byPath=Object.fromEntries(result.changes.map(x=>[x.path,x.changeType]));
  assert.equal(byPath['local-new'],'addLocal');
  assert.equal(byPath['remote-new'],'addRemote');
  assert.equal(byPath['same-new'],'addBothSame');
  assert.equal(byPath['different-new'],'addBothDifferent');
});

test('classifies one-sided modifications and all deletion cases',()=>{
  const base=manifest([file('edit-local',1),file('edit-remote',1),file('delete-local',1),file('delete-remote',1),file('delete-both',1),file('delete-vs-edit',1)]);
  const local=manifest([file('edit-local',2),file('edit-remote',1),file('delete-remote',1)]);
  const remote=manifest([file('edit-local',1),file('edit-remote',3),file('delete-local',1),file('delete-vs-edit',2)]);
  const byPath=Object.fromEntries(compareThreeWay(base,local,remote).changes.map(x=>[x.path,x.changeType]));
  assert.equal(byPath['edit-local'],'modifyLocal');
  assert.equal(byPath['edit-remote'],'modifyRemote');
  assert.equal(byPath['delete-local'],'deleteLocal');
  assert.equal(byPath['delete-remote'],'deleteRemote');
  assert.equal(byPath['delete-both'],'deleteBoth');
  assert.equal(byPath['delete-vs-edit'],'deleteLocalModifyRemote');
});

test('detects unambiguous local, remote and matching renames',()=>{
  const base=manifest([file('old-local',11),file('old-remote',12),file('old-both',13)]);
  const local=manifest([file('new-local',11),file('old-remote',12),file('new-both',13)]);
  const remote=manifest([file('old-local',11),file('new-remote',12),file('new-both',13)]);
  const changes=compareThreeWay(base,local,remote).changes;
  const byOld=Object.fromEntries(changes.filter(x=>x.changeType==='rename').map(x=>[x.oldPath,x]));
  assert.equal(byOld['old-local'].status,'renameLocal');
  assert.equal(byOld['old-local'].newPathLocal,'new-local');
  assert.equal(byOld['old-remote'].status,'renameRemote');
  assert.equal(byOld['old-both'].status,'renameBothSame');
});

test('flags divergent rename destinations as conflict and missing baseline explicitly',()=>{
  const base=manifest([file('old',21)]);
  const result=compareThreeWay(base,manifest([file('left-name',21)]),manifest([file('right-name',21)]));
  assert.equal(result.changes.find(x=>x.oldPath==='old').status,'renameConflict');
  assert.equal(compareThreeWay(null,manifest([]),manifest([])).status,'baseline-missing');
});

test('does not infer changes from missing hashes',()=>{
  const unhashable={path:'mystery',type:'file',disposition:'managed',size:3,mtimeMs:1,sha256:null};
  const result=compareThreeWay(manifest([]),manifest([unhashable]),manifest([]));
  assert.equal(result.changes[0].status,'uncomparable');
});


test('does not guess rename when duplicate source hashes make the match ambiguous',()=>{
  const base=manifest([file('old-a',31),file('old-b',31)]);
  const local=manifest([file('new-name',31),file('old-b',31)]);
  const remote=manifest([file('old-a',31),file('old-b',31)]);
  const result=compareThreeWay(base,local,remote);
  assert.equal(result.changes.some(x=>x.changeType==='rename'),false);
});
