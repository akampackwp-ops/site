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
  ['#section-2', true, 'same-document fragment URL'],
  ['#bad fragment', false, 'malformed fragment URL'],
  ['mailto:editor@example.com', true, 'email URL'],
  ['mailto:not-an-address', false, 'malformed email URL'],
  ['/\\\\outside.example', false, 'backslash path'],
  ['/path with spaces', false, 'whitespace in URL'],
];

for (const [value, expected, label] of cases) {
  assert.equal(validate(value), expected, label);
}

assert.ok(source.includes("name==='style'") && source.includes("name==='srcset'") && source.includes("name==='href'&&!isAllowedLinkUrl(value)"), 'pasted HTML must drop inline styles, srcset and invalid links');
assert.ok(source.includes('const sanitizeVisualHtml=html=>')
  && source.includes("parsed.querySelectorAll('script,style,link,iframe,object,embed,form,input,textarea,select,option,meta,base,template,noscript,audio')")
  && source.includes("name.startsWith('on')")
  && source.includes("if(!allowedAttributes.has(name)") && source.includes("name.startsWith('on')")
  && source.includes('const html=sanitizeVisualHtml(code.value)') && source.includes('editor.innerHTML=html;'),
  'switching from HTML source to visual mode must sanitize active markup and event attributes before preview');
assert.ok(source.includes("if(['src','poster'].includes(name))")
  && source.includes("(url.origin===location.origin||url.protocol==='https:')&&!url.username&&!url.password"),
  'visual preview must allow same-origin HTTP resources and HTTPS resources while rejecting credentials');
assert.ok(source.includes('const allowedTags=new Set([')
  && source.includes('const allowedAttributes=new Set([')
  && source.includes('if(!allowedTags.has(node.tagName.toLowerCase()))')
  && source.includes("!['data-page-section-id','data-cms-builder'].includes(name)")
  && source.includes("parsed.querySelectorAll('script,style,link,iframe,object,embed,form,input,textarea,select,option,meta,base,template,noscript,audio')"),
  'visual preview must unwrap unknown elements and enforce a tag and attribute allowlist');
assert.ok(source.includes("parsed.querySelectorAll('script,style,link,iframe,object,embed,form,input,textarea,select,option,meta,base,template,noscript,audio')") && source.includes("const allowedTags=new Set(") && !source.includes("'audio'"), 'pasted HTML must not import active, remote media or document-control elements');
assert.ok(source.includes("const allowedTags=new Set(['p','div','span'") && source.includes("node.replaceWith(...node.childNodes)"), 'pasted HTML must unwrap unsupported elements and retain only semantic formatting tags');
console.log(`Article editor link and paste validation passed: ${cases.length} URL cases plus paste policy checks`);
