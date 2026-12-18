'use strict';
const test=require('node:test');const assert=require('node:assert/strict');
const {compareDataSnapshots,validateTombstone,inspectTombstones}=require('../src/data-conflict');
const active=(id,data,revision='r1')=>({id,state:'active',data,revision});
const deleted=(id,revision='r2',deletedAt='2026-01-01T00:00:00.000Z')=>({id,state:'deleted',data:{},revision,deletedAt});
test('classifies unchanged and one-sided changes without comparing opaque revision strings',()=>{
 const result=compareDataSnapshots({base:[active('same',{title:'A'})],local:[active('same',{title:'A'},'local-rev')],remote:[active('same',{title:'A'},'remote-rev')]});
 assert.equal(result.results[0].status,'unchanged');
 const local=compareDataSnapshots({base:[active('x',{v:1})],local:[active('x',{v:2})],remote:[active('x',{v:1})]});
 assert.equal(local.results[0].status,'local-only-change');
 const remote=compareDataSnapshots({base:[active('x',{v:1})],local:[active('x',{v:1})],remote:[active('x',{v:2})]});
 assert.equal(remote.results[0].status,'remote-only-change');
});
test('recognizes identical concurrent changes and conflicting concurrent edits',()=>{
 const same=compareDataSnapshots({base:[active('x',{v:1})],local:[active('x',{v:2},'local')],remote:[active('x',{v:2},'remote')]});
 assert.equal(same.results[0].status,'same-change');
 const conflict=compareDataSnapshots({base:[active('x',{v:1})],local:[active('x',{v:2})],remote:[active('x',{v:3})]});
 assert.equal(conflict.results[0].status,'conflict');assert.equal(conflict.conflictCount,1);
});
test('detects delete-versus-modify conflicts only from explicit tombstones',()=>{
 const localDelete=compareDataSnapshots({base:[active('x',{v:1})],local:[deleted('x')],remote:[active('x',{v:2})]});
 assert.equal(localDelete.results[0].reason,'local-delete-vs-remote-modify');
 const remoteDelete=compareDataSnapshots({base:[active('x',{v:1})],local:[active('x',{v:2})],remote:[deleted('x')]});
 assert.equal(remoteDelete.results[0].reason,'local-modify-vs-remote-delete');
 const missing=compareDataSnapshots({base:[active('x',{v:1})],local:[],remote:[active('x',{v:1})]});
 assert.equal(missing.results[0].status,'incomplete');
});
test('handles concurrent identical deletes and unbased records conservatively',()=>{
 const same=compareDataSnapshots({base:[active('x',{v:1})],local:[deleted('x')],remote:[deleted('x','r3')]});
 assert.equal(same.results[0].status,'same-change');
 const unbased=compareDataSnapshots({base:[],local:[active('x',{v:1})],remote:[active('x',{v:2})]});
 assert.equal(unbased.results[0].reason,'concurrent-create-different');
 const orphanTomb=compareDataSnapshots({base:[],local:[deleted('gone')],remote:[]});assert.equal(orphanTomb.results[0].status,'conflict');assert.equal(orphanTomb.results[0].reason,'unbased-local-tombstone');
});
test('does not interpret missing rows as deletions and returns a read-only report',()=>{
 const report=compareDataSnapshots({base:[active('x',{v:1})],local:[],remote:[]});
 assert.equal(report.results[0].status,'incomplete');assert.equal(report.physicalDeleteEnabled,false);assert.equal(report.readOnly,true);
});
test('validates explicit tombstones and never authorizes physical deletion',()=>{
 const tomb=deleted('x');assert.equal(validateTombstone(tomb).state,'deleted');
 assert.deepEqual(inspectTombstones([active('a',{v:1}),tomb]),{count:1,recordIds:['x'],physicalDeleteEnabled:false,retention:'retain-until-explicit-local-apply'});
 assert.throws(()=>validateTombstone({...tomb,data:{secret:'x'}}),/data خالی/);
 assert.throws(()=>validateTombstone({...tomb,deletedAt:'bad'}),/deletedAt/);
 assert.throws(()=>validateTombstone({...tomb,revision:''}),/revision/);
});
test('rejects duplicate IDs, malformed snapshots and unsafe JSON values',()=>{
 assert.throws(()=>compareDataSnapshots({base:[],local:[active('x',{}),active('x',{})],remote:[]}),/تکراری/);
 assert.throws(()=>compareDataSnapshots({base:{},local:[],remote:[]}),/snapshot/);
 assert.throws(()=>compareDataSnapshots({base:[],local:[active('x',{v:undefined})],remote:[]}),/fingerprint/);
});
