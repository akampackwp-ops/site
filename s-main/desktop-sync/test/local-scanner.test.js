const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const { scanLocalRoot } = require('../src/local-scanner');

async function fixture(t) {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'site-sync-scan-'));
  t.after(() => fs.rm(root, { recursive: true, force: true }));
  return root;
}

test('creates relative-path manifest and SHA-256 hashes', async t => {
  const root = await fixture(t);
  await fs.mkdir(path.join(root, 'assets'), { recursive: true });
  await fs.writeFile(path.join(root, 'index.php'), 'hello');
  await fs.writeFile(path.join(root, 'assets', 'app.js'), 'world');
  const manifest = await scanLocalRoot(root);
  assert.deepEqual(manifest.entries.map(item => item.path), ['assets/app.js', 'index.php']);
  assert.equal(manifest.entries.find(item => item.path === 'index.php').sha256,
    crypto.createHash('sha256').update('hello').digest('hex'));
  assert.equal(manifest.summary.files, 2);
  assert.equal(manifest.summary.managed, 2);
});

test('excludes default directories before descending into them', async t => {
  const root = await fixture(t);
  await fs.mkdir(path.join(root, 'node_modules', 'pkg'), { recursive: true });
  await fs.writeFile(path.join(root, 'node_modules', 'pkg', 'index.js'), 'ignored');
  await fs.writeFile(path.join(root, 'index.php'), 'kept');
  const manifest = await scanLocalRoot(root);
  assert.deepEqual(manifest.entries.map(item => item.path), ['index.php']);
  assert.equal(manifest.summary.excluded, 1);
});

test('includes protected files as metadata without hashing their contents', async t => {
  const root = await fixture(t);
  await fs.writeFile(path.join(root, '.env'), 'VERY_SECRET_VALUE');
  await fs.writeFile(path.join(root, 'index.php'), 'public');
  const manifest = await scanLocalRoot(root);
  const secret = manifest.entries.find(item => item.path === '.env');
  assert.equal(secret.disposition, 'protected');
  assert.equal(secret.sha256, null);
  assert.equal(manifest.summary.protected, 1);
  assert.equal(manifest.entries.find(item => item.path === 'index.php').sha256 !== null, true);
});

test('applies per-profile custom exclude and protected patterns', async t => {
  const root = await fixture(t);
  await fs.mkdir(path.join(root, 'private'), { recursive: true });
  await fs.mkdir(path.join(root, 'generated'), { recursive: true });
  await fs.writeFile(path.join(root, 'private', 'data.json'), 'private');
  await fs.writeFile(path.join(root, 'generated', 'bundle.js'), 'generated');
  const manifest = await scanLocalRoot(root, {
    excludePatterns: ['generated/**'],
    protectedPatterns: ['private/**']
  });
  assert.deepEqual(manifest.entries.map(item => item.path), ['private/data.json']);
  assert.equal(manifest.entries[0].disposition, 'protected');
  assert.equal(manifest.summary.excluded, 1);
});

test('skips symbolic links and never follows linked directories', async t => {
  const root = await fixture(t);
  const outside = await fs.mkdtemp(path.join(os.tmpdir(), 'site-sync-outside-'));
  t.after(() => fs.rm(outside, { recursive: true, force: true }));
  await fs.writeFile(path.join(outside, 'secret.txt'), 'outside');
  try {
    await fs.symlink(outside, path.join(root, 'linked-dir'), 'junction');
    await fs.symlink(path.join(outside, 'secret.txt'), path.join(root, 'linked-file'));
  } catch {
    return t.skip('ساخت symlink در این محیط مجاز نیست.');
  }
  const manifest = await scanLocalRoot(root);
  assert.equal(manifest.entries.length, 0);
  assert.equal(manifest.summary.symlinksSkipped, 2);
});

test('rejects invalid roots and unsafe file-count limits', async t => {
  const root = await fixture(t);
  await assert.rejects(() => scanLocalRoot('relative/path'));
  await assert.rejects(() => scanLocalRoot(root, {}, { maxFiles: 0 }));
  await fs.writeFile(path.join(root, 'a.txt'), 'a');
  await fs.writeFile(path.join(root, 'b.txt'), 'b');
  await assert.rejects(() => scanLocalRoot(root, {}, { maxFiles: 1 }), /سقف امن اسکن/);
});



test('excludes abandoned temporary files left by interrupted Push operations', async t => {
  const root = await fixture(t);
  await fs.writeFile(path.join(root, 'index.php.sync-tmp-abandoned'), 'partial');
  await fs.writeFile(path.join(root, '.index.php.sync-pull-abandoned.tmp'), 'partial');
  await fs.writeFile(path.join(root, 'index.php'), 'stable');
  const manifest = await scanLocalRoot(root);
  assert.deepEqual(manifest.entries.map(item => item.path), ['index.php']);
  assert.equal(manifest.summary.excluded, 2);
});
