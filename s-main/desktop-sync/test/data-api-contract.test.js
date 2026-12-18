const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const contract=JSON.parse(fs.readFileSync(path.join(__dirname,'../contracts/site-sync-v1.openapi.json'),'utf8'));

test('publishes a versioned OpenAPI 3.1 contract without binding to a site hostname',()=>{
  assert.equal(contract.openapi,'3.1.0');
  assert.equal(contract.info.version,'1.0.0');
  assert.match(contract.servers[0].url,/\{siteHost\}/);
  assert.equal(contract.servers[0].variables.siteHost.default,'example.invalid');
  assert.ok(contract.security.some(x=>x.BearerAuth));
});

test('defines discovery, stable cursor reads, preview and atomic apply endpoints',()=>{
  assert.ok(contract.paths['/capabilities'].get);
  assert.ok(contract.paths['/collections'].get);
  assert.ok(contract.paths['/collections/{collection}/records'].get);
  assert.ok(contract.paths['/changes/preview'].post);
  assert.ok(contract.paths['/changes/apply'].post);
  const read=contract.paths['/collections/{collection}/records'].get;
  assert.ok(read.parameters.some(p=>p.name==='cursor'&&p.in==='query'));
  assert.ok(read.parameters.some(p=>p.name==='limit'&&p.schema.maximum===200));
  assert.equal(contract.paths['/changes/preview'].post.responses['200'].description,'Dry-run result; no data is changed');
  assert.equal(contract.components.schemas.ApplyResult.properties.atomic.const,true);
});

test('requires bounded idempotency key and expected revision for every change',()=>{
  const apply=contract.paths['/changes/apply'].post;
  assert.equal(apply.parameters.find(p=>p.name==='Idempotency-Key').required,true);
  assert.equal(apply.parameters.find(p=>p.name==='Idempotency-Key').schema.minLength,16);
  const op=contract.components.schemas.ChangeOperation;
  assert.ok(op.required.includes('expectedRevision'));
  assert.ok(op.allOf.some(x=>x.if?.properties?.action?.const==='upsert'&&x.then.required.includes('data')));
});

test('uses logical collections and server revisions instead of SQL table or row identifiers',()=>{
  const collection=contract.components.schemas.Collection;
  assert.ok(collection.required.includes('recordSchema'));
  assert.ok(collection.required.includes('readableFields'));
  assert.ok(collection.required.includes('writableFields'));
  assert.equal(contract.components.schemas.Record.properties.revision.description,'Opaque server-owned concurrency token.');
  assert.equal(contract.components.schemas.Record.properties.state.enum.includes('deleted'),true);
  assert.equal(JSON.stringify(contract).toLowerCase().includes('sql query'),false);
});

test('defines secure key status, two-phase rotation and self-revocation endpoints',()=>{
  assert.ok(contract.paths['/auth/status'].get);
  assert.ok(contract.paths['/auth/keys/rotate'].post);
  assert.ok(contract.paths['/auth/keys/confirm'].post);
  assert.ok(contract.paths['/auth/revoke'].post);
  const rotation=contract.components.schemas.KeyRotation;
  assert.equal(rotation.properties.accessToken.pattern,'^ssk_[A-Za-z0-9_-]{43}$');
  assert.ok(contract.paths['/auth/keys/rotate'].post.parameters.some(p=>p.name==='Idempotency-Key'&&p.required));
  assert.equal(contract.components.schemas.ConfirmKeyRotation.additionalProperties,false);
});

test('documents durable idempotency replay and inbox cursor ordering',()=>{
  const parameter=contract.paths['/changes/apply'].post.parameters.find(p=>p.name==='Idempotency-Key');
  assert.match(parameter.description,/same key and identical request body/);
  assert.match(parameter.description,/atomically/);
  assert.match(contract.components.schemas.RecordPage.properties.nextCursor.description,/durably persist and apply/);
  assert.match(contract.components.schemas.ApplyResult.properties.atomic.description,/one database transaction/);
});

test('requires a timestamped tombstone and forbids treating it as physical deletion',()=>{
 const record=contract.components.schemas.Record;
 assert.ok(record.allOf.some(rule=>rule.if?.properties?.state?.const==='deleted'&&rule.then.required.includes('deletedAt')));
 assert.match(record.properties.deletedAt.description,/Tombstones preserve identity/i);
 assert.match(contract.paths['/collections/{collection}/records'].get.description,/must not physically delete/i);
});
