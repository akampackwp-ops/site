'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const {buildDataPreview}=require('../src/data-preview');
const active=(id,data,revision='r1')=>({id,state:'active',data,revision});
const deleted=(id,revision='r2')=>({id,state:'deleted',data:{},revision,deletedAt:'2026-12-17T10:00:00.000Z'});
test('previews remote modifications against a matching baseline without writes',()=>{
 const result=buildDataPreview({baseline:[active('a',{title:'old'})],remote:[active('a',{title:'new'},'opaque') ]});
 assert.equal(result.readOnly,true);assert.equal(result.applyEnabled,false);assert.equal(result.records[0].status,'remote-only-change');assert.equal(result.records[0].remoteRevision,'opaque');
});
test('classifies new remote records without inventing local state',()=>{
 const result=buildDataPreview({baseline:[],remote:[active('new',{x:1})]});
 assert.equal(result.records[0].status,'remote-only-create');assert.equal(result.baselineRecordsMatched,0);
});
test('keeps explicit remote tombstones logical and non-destructive',()=>{
 const result=buildDataPreview({baseline:[active('a',{x:1})],remote:[deleted('a')]});
 assert.equal(result.records[0].status,'remote-only-change');assert.equal(result.records[0].remoteState,'deleted');assert.equal(result.physicalDeleteEnabled,false);
});
test('does not interpret records absent from a paginated remote page as deletions',()=>{
 const result=buildDataPreview({baseline:[active('a',{x:1}),active('b',{x:2})],remote:[active('a',{x:1})]});
 assert.equal(result.records.length,1);assert.equal(result.records[0].status,'unchanged');assert.equal(result.counts.incomplete||0,0);
});
test('rejects duplicate remote IDs and oversized pages',()=>{
 assert.throws(()=>buildDataPreview({baseline:[],remote:[active('a',{}),active('a',{})]}),/تکراری/);
 assert.throws(()=>buildDataPreview({baseline:[],remote:new Array(201).fill(null)}),/معتبر/);
});
