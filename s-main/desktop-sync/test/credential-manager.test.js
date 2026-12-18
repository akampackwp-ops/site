const test = require('node:test');
const assert = require('node:assert/strict');
const { createCredentialManager, SECRET_VERSION } = require('../src/credential-manager');

function fixture() {
  let available = true;
  const adapter = {
    isAvailable: () => available,
    encrypt: value => Buffer.from(`encrypted:${value}`).toString('base64'),
    decrypt: value => {
      const decoded = Buffer.from(value, 'base64').toString();
      if (!decoded.startsWith('encrypted:')) throw new Error('invalid ciphertext');
      return decoded.slice('encrypted:'.length);
    }
  };
  return { manager: createCredentialManager(adapter), setAvailable: value => { available = value; } };
}

test('stores encrypted values and never returns plaintext through status', () => {
  const { manager } = fixture();
  const initial = { version: SECRET_VERSION, entries: {} };
  const saved = manager.update(initial, 'site-1', { password: 'secret-value' });
  assert.equal(manager.hasCredential(saved, 'site-1'), true);
  assert.equal(JSON.stringify(saved).includes('secret-value'), false);
  assert.equal(manager.hasCredential(saved, 'site-2'), false);
});

test('blank password preserves existing credential; explicit clear removes it', () => {
  const { manager } = fixture();
  const saved = manager.update({ version: 3, entries: {} }, 'site-1', { password: 'secret' });
  const preserved = manager.update(saved, 'site-1', { password: '' });
  assert.deepEqual(preserved, saved);
  const cleared = manager.update(saved, 'site-1', { clear: true });
  assert.equal(manager.hasCredential(cleared, 'site-1'), false);
});

test('fails closed when OS encryption is unavailable', () => {
  const { manager, setAvailable } = fixture();
  setAvailable(false);
  assert.throws(() => manager.update({ version: 3, entries: {} }, 'site', { password: 'secret' }), /در دسترس نیست/);
  assert.throws(() => manager.rotate({ version: 3, entries: { site: { ciphertext: 'x', format: 'electron-safeStorage-v1' } } }), /در دسترس نیست/);
});

test('rotates all credentials after decrypting all entries', () => {
  const { manager } = fixture();
  let data = manager.update({ version: 3, entries: {} }, 'a', { password: 'alpha' });
  data = manager.update(data, 'b', { password: 'beta' });
  const result = manager.rotate(data);
  assert.equal(result.count, 2);
  assert.equal(result.data.version, 3);
  assert.equal(manager.hasCredential(result.data, 'a'), true);
  assert.equal(manager.hasCredential(result.data, 'b'), true);
});

test('rotation is all-or-nothing if any ciphertext cannot be decrypted', () => {
  const { manager } = fixture();
  const broken = {
    version: 3,
    entries: {
      a: { ciphertext: Buffer.from('encrypted:alpha').toString('base64'), format: 'electron-safeStorage-v1' },
      b: { ciphertext: Buffer.from('bad-data').toString('base64'), format: 'electron-safeStorage-v1' }
    }
  };
  assert.throws(() => manager.rotate(broken), /قابل بازگشایی نیست/);
  assert.equal(broken.entries.a.ciphertext, Buffer.from('encrypted:alpha').toString('base64'));
});

test('removing a profile removes only its credential', () => {
  const { manager } = fixture();
  let data = manager.update({ version: 3, entries: {} }, 'a', { password: 'alpha' });
  data = manager.update(data, 'b', { password: 'beta' });
  const next = manager.remove(data, 'a');
  assert.equal(manager.hasCredential(next, 'a'), false);
  assert.equal(manager.hasCredential(next, 'b'), true);
});

test('reads a credential only through the main-process manager', () => {
  const { manager } = fixture();
  const saved = manager.update({ version: 3, entries: {} }, 'site-1', { password: 'private-value' });
  assert.equal(manager.get(saved, 'site-1'), 'private-value');
  assert.equal(manager.get(saved, 'missing'), null);
});
