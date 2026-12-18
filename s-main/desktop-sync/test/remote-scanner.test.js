const test = require('node:test');
const assert = require('node:assert/strict');
const { Readable } = require('node:stream');
const { scanRemoteRoot } = require('../src/remote-scanner');

function adapter(tree) {
  return {
    async list(dir) { return tree[dir] || []; },
    async readStream(file, sink) {
      const data = tree.__files[file];
      if (!data) throw new Error('missing');
      await new Promise((resolve,reject) => {
        Readable.from([data]).on('error',reject).pipe(sink).on('finish',resolve).on('error',reject);
      });
    }
  };
}
test('creates a sorted remote manifest and hashes managed content as a stream', async () => {
  const tree = {
    '/site': [
      {name:'z.txt',type:'file',size:3,mtimeMs:1000},
      {name:'assets',type:'directory'},
      {name:'link',type:'symlink'}
    ],
    '/site/assets': [{name:'a.txt',type:'file',size:3,mtimeMs:2000}],
    __files: {'/site/z.txt':Buffer.from('xyz'),'/site/assets/a.txt':Buffer.from('abc')}
  };
  const m = await scanRemoteRoot(adapter(tree),'/site');
  assert.deepEqual(m.entries.map(x=>x.path),['assets/a.txt','z.txt']);
  assert.equal(m.summary.managed,2);
  assert.equal(m.summary.symlinksSkipped,1);
  assert.equal(m.entries[1].sha256,'3608bca1e44ea6c4d268eb6db02260269892c0b42b86bbf1e77a6fa16c3c9282');
});
test('does not read protected content and excludes excluded folders', async () => {
  const tree = {
    '/site': [{name:'.env',type:'file',size:5},{name:'cache',type:'directory'}],
    '/site/cache': [{name:'x',type:'file',size:1}],
    __files: {'/site/.env':Buffer.from('secret')}
  };
  const m = await scanRemoteRoot(adapter(tree),'/site');
  assert.equal(m.entries[0].disposition,'protected');
  assert.equal(m.entries[0].sha256,null);
  assert.equal(m.summary.excluded,1);
});
test('fails on invalid remote root and incomplete reads', async () => {
  await assert.rejects(scanRemoteRoot(adapter({}),'/site/../escape'));
  await assert.rejects(scanRemoteRoot(adapter({'/site':[{name:'x',type:'file',size:4}],__files:{}}),'/site'));
});
