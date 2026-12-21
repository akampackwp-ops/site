import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../admin/assets/article-editor.js', import.meta.url), 'utf8');
const match = source.match(/const isAllowedLinkUrl=value=>\{[\s\S]*?\n\};/);
assert.ok(match, 'article editor must define its link URL validator');
const validate = vm.runInNewContext(`${match[0]}; isAllowedLinkUrl`, {
  URL,
  location: { origin: 'https://cms.example' },
});

const cases = [
  ['/articles/example/', true, 'same-origin absolute path'],
  ['/articles/example/?page=2#details', true, 'same-origin path with query and fragment'],
  ['//outside.example/path', false, 'protocol-relative external URL'],
  ['https://outside.example/path', true, 'HTTPS URL'],
  ['https://user:secret@outside.example/path', false, 'credential-bearing HTTPS URL'],
  ['https://', false, 'HTTPS URL without a host'],
  ['javascript:alert(1)', false, 'script URL'],
  ['mailto:editor@example.com', true, 'email URL'],
  ['mailto:not-an-address', false, 'malformed email URL'],
  ['/\\\\outside.example', false, 'backslash path'],
  ['/path with spaces', false, 'whitespace in URL'],
];

for (const [value, expected, label] of cases) {
  assert.equal(validate(value), expected, label);
}

console.log(`Article editor link validation passed: ${cases.length} cases`);
