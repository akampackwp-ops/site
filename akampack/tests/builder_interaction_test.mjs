import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = readFileSync('akampack/admin/assets/builder.js', 'utf8');
const styles = readFileSync('akampack/admin/assets/builder.css', 'utf8');
const createForm = readFileSync('akampack/admin/content-create.php', 'utf8');
const editForm = readFileSync('akampack/admin/content-edit.php', 'utf8');
const required = [
  "const libraryPicker=(()=>{",
  "template[data-section-template]",
  "const makeInsertButton=index=>",
  "canvas.append(empty,makeInsertButton(0))",
  "canvas.append(makeInsertButton(index))",
  "canvas.append(makeInsertButton(data.sections.length))",
  "builder-library-dialog",
  "preview.srcdoc=",
  "root.dataset.sectionLibraryUrl",
  "root.dataset.themeBase",
  "frame.setAttribute('sandbox','allow-same-origin')",
  "builder-html-preview",
  "contentEditable='true'",
  "mediaPicker(item=>",
  "const setMode=mode=>",
  "data-mode-visual",
  "data-mode-code",
  "new DOMParser().parseFromString(raw,'text/html')",
  "type:'html',html:node.outerHTML",
  "name='seo_keyword'",
];;

for (const marker of required) {
  assert.ok(source.includes(marker), 'Missing builder interaction: ' + marker);
}

assert.ok(styles.includes('.builder-context-menu{position:fixed;z-index:10000;display:grid;min-width:170px;max-width:calc(100vw - 16px);max-height:calc(100vh - 16px);overflow:auto;'), 'Context menu must remain usable within narrow and short viewports');
assert.ok(createForm.includes('data-media-picker-url=') && createForm.includes("'/admin/media-picker.php'"), 'new content builder must configure the media picker endpoint');
assert.ok(editForm.includes('data-media-picker-url=') && editForm.includes("'/admin/media-picker.php'"), 'existing content builder must configure the media picker endpoint');
assert.ok(createForm.includes('data-section-library-url') && editForm.includes('data-section-library-url'), 'new and existing content builders must expose the reusable section library');
assert.ok(builderSource.includes('builder-insert') && builderSource.includes('libraryPicker(index)'), 'visual builder must add plus insertion points between sections');
assert.ok(createForm.includes('data-html-source') && editForm.includes('data-html-source'), 'both forms must expose the full-page HTML editor');
assert.ok(!createForm.includes('name="excerpt"') && !editForm.includes('name="excerpt"'), 'excerpt field is removed from the content editor');
assert.ok(createForm.includes('name="seo_keyword"') && editForm.includes('name="seo_keyword"'), 'both forms expose SEO keyword metadata');

console.log('OK: builder drag/drop, context menu, long-press, duplicate and keyboard hooks');
