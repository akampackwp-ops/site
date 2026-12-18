const test = require('node:test');
const assert = require('node:assert/strict');
const { selectDestructiveOperations } = require('../src/transfer-approval');

const fingerprint='a'.repeat(64);
const destructive={id:'1'.repeat(20),action:'delete-local',destructive:true,requiresSeparateApproval:true};
const safe={id:'2'.repeat(20),action:'upload',destructive:false,requiresSeparateApproval:false};
const plan={mode:'dry-run',executionEnabled:false,fingerprint,operations:[destructive,safe]};

test('accepts only selected destructive operations from the exact current plan',()=>{
  assert.deepEqual(selectDestructiveOperations(plan,fingerprint,[destructive.id]),[destructive]);
});

test('rejects stale or altered plan fingerprints',()=>{
  assert.throws(()=>selectDestructiveOperations(plan,'b'.repeat(64),[destructive.id]),/تغییر کرده/);
  assert.throws(()=>selectDestructiveOperations({...plan,executionEnabled:true},fingerprint,[destructive.id]),/تغییر کرده/);
});

test('rejects empty, duplicate, malformed and oversized selections',()=>{
  assert.throws(()=>selectDestructiveOperations(plan,fingerprint,[]),/فهرست/);
  assert.throws(()=>selectDestructiveOperations(plan,fingerprint,[destructive.id,destructive.id]),/فهرست/);
  assert.throws(()=>selectDestructiveOperations(plan,fingerprint,['bad-id']),/فهرست/);
  assert.throws(()=>selectDestructiveOperations(plan,fingerprint,Array(501).fill(destructive.id)),/فهرست/);
});

test('rejects missing and non-destructive operation IDs',()=>{
  assert.throws(()=>selectDestructiveOperations(plan,fingerprint,['3'.repeat(20)]),/فقط عملیات مخرب/);
  assert.throws(()=>selectDestructiveOperations(plan,fingerprint,[safe.id]),/فقط عملیات مخرب/);
});

test('rejects operation records without separate-approval requirement',()=>{
  const invalid={...plan,operations:[{...destructive,requiresSeparateApproval:false}]};
  assert.throws(()=>selectDestructiveOperations(invalid,fingerprint,[destructive.id]),/فقط عملیات مخرب/);
});
