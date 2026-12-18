const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const {
  normalizeProfile, normalizeLocalKey, normalizeRemoteKey, assertNoDuplicate
} = require('../src/profile-validation');

const valid = overrides => ({
  name: 'Site A',
  localRoot: path.resolve('fixtures/site-a'),
  publicUrl: 'https://example.test',
  transport: 'sftp',
  remoteHost: 'host.example.test',
  port: 22,
  remoteRoot: '/var/www/site-a',
  username: 'deploy',
  ...overrides
});

test('accepts a valid profile and normalizes host', () => {
  assert.equal(normalizeProfile(valid({ remoteHost: 'HOST.EXAMPLE.TEST' })).remoteHost, 'host.example.test');
});

test('rejects relative local paths and invalid transports', () => {
  assert.throws(() => normalizeProfile(valid({ localRoot: 'relative/path' })));
  assert.throws(() => normalizeProfile(valid({ transport: 'unknown' })));
});

test('rejects unsafe or malformed public URLs', () => {
  assert.throws(() => normalizeProfile(valid({ publicUrl: 'javascript:alert(1)' })));
  assert.throws(() => normalizeProfile(valid({ publicUrl: 'https://user:pass@example.test' })));
});

test('rejects malformed remote host, remote root and port', () => {
  assert.throws(() => normalizeProfile(valid({ remoteHost: 'host/path' })));
  assert.throws(() => normalizeProfile(valid({ remoteRoot: 'relative/path' })));
  assert.throws(() => normalizeProfile(valid({ port: 70000 })));
});

test('normalizes Windows local paths case-insensitively', () => {
  assert.equal(normalizeLocalKey('C:\\Sites\\Demo', 'win32'), normalizeLocalKey('c:\\sites\\demo', 'win32'));
});

test('detects duplicate local and remote targets but ignores edited profile', () => {
  const first = { id: 'one', name: 'One', ...normalizeProfile(valid()) };
  assert.throws(() => assertNoDuplicate([first], normalizeProfile(valid({ name: 'Two' })), 'two'), /پوشه لوکال/);
  const otherLocal = normalizeProfile(valid({ localRoot: path.resolve('fixtures/site-b') }));
  assert.throws(() => assertNoDuplicate([first], otherLocal, 'two'), /مقصد ریموت/);
  assert.doesNotThrow(() => assertNoDuplicate([first], normalizeProfile(valid({ name: 'Renamed' })), 'one'));
});

test('does not consider incomplete remote targets duplicates', () => {
  const first = { id: 'one', name: 'One', ...normalizeProfile(valid({ remoteHost: '', remoteRoot: '' })) };
  const second = normalizeProfile(valid({ localRoot: path.resolve('fixtures/site-b'), remoteHost: '', remoteRoot: '' }));
  assert.doesNotThrow(() => assertNoDuplicate([first], second, 'two'));
});
