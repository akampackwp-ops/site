'use strict';
const test=require('node:test');const assert=require('node:assert/strict');
const {publicCollections,normalizeSelection}=require('../src/data-sync-selection');
const collections=[{name:'articles',label:'مقاله‌ها',syncDirection:'bidirectional',readableFields:['title'],writableFields:['title'],maxRecordBytes:1000,maxBatchOperations:20,supportsDelete:true,recordSchema:{type:'object'}},{name:'audit',syncDirection:'push-only',readableFields:[],writableFields:['event'],maxRecordBytes:1000,maxBatchOperations:10,supportsDelete:false,recordSchema:{type:'object'}}];
test('exposes safe collection metadata without raw record schema',()=>{const list=publicCollections(collections);assert.equal(list[0].pullEnabled,true);assert.equal('recordSchema'in list[0],false);});
test('accepts only unique selected collections currently allowlisted for pull',()=>{assert.deepEqual(normalizeSelection(collections,['articles']),['articles']);assert.throws(()=>normalizeSelection(collections,['audit']),/دریافت داده/);assert.throws(()=>normalizeSelection(collections,['unknown']),/allowlist/);assert.throws(()=>normalizeSelection(collections,['articles','articles']),/تکراری/);});
