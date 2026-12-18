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
  "canvas.append(makeInsertButton(data.sections.length))",
  "builder-library-dialog",
  "preview.srcdoc=",
  "root.dataset.sectionLibraryUrl",
  "root.dataset.themeBase",
  "frame.setAttribute('sandbox','allow-same-origin')",
  "builder-html-preview",
  "contentEditable='true'",
  "mediaPicker(item=>",
  "linkPicker(anchor,value=>",
  "افزودن پیوند به متن انتخاب‌شده",
  "range.extractContents()",
  "const safeLink=value=>",
  "const linkPicker=(()=>{",
  "const anchor=target.closest('a')",
  "doc.body.addEventListener('input',saveVisualEdit)",
  "doc.body.contentEditable='true'",
  "const setMode=mode=>",
  "data-mode-visual",
  "data-mode-code",
  "new DOMParser().parseFromString(raw,'text/html')",
  "type:'html',html:(index===0?importedStyles:'')+node.outerHTML",

];

for (const marker of required) {
  assert.ok(source.includes(marker), 'Missing builder interaction: ' + marker);
}

assert.ok(styles.includes('.builder-context-menu{position:fixed;z-index:10000;display:grid;min-width:170px;max-width:calc(100vw - 16px);max-height:calc(100vh - 16px);overflow:auto;'), 'Context menu must remain usable within narrow and short viewports');
assert.ok(createForm.includes('data-media-picker-url=') && createForm.includes("'/admin/media-picker.php'"), 'new content builder must configure the media picker endpoint');
assert.ok(editForm.includes('data-media-picker-url=') && editForm.includes("'/admin/media-picker.php'"), 'existing content builder must configure the media picker endpoint');
assert.ok(createForm.includes('data-section-library-url') && editForm.includes('data-section-library-url'), 'new and existing content builders must expose the reusable section library');
assert.ok(source.includes('builder-insert') && source.includes('libraryPicker(index)'), 'visual builder must expose the section library insertion control');
assert.ok(!source.includes('canvas.append(makeInsertButton(index))') && source.includes('canvas.append(makeInsertButton(data.sections.length))'), 'visual builder must show a single plus only after the final section');
assert.ok(source.includes("querySelectorAll('link[rel=\"stylesheet\"][href],style')") && source.includes('collectHeadStyles(parsed)'), 'full-page HTML stylesheets and embedded CSS must be carried into visual previews');
assert.ok(createForm.includes('data-html-source') && editForm.includes('data-html-source'), 'both forms must expose the full-page HTML editor');
assert.ok(!createForm.includes('name="excerpt"') && !editForm.includes('name="excerpt"'), 'excerpt field is removed from the content editor');
assert.ok(createForm.includes('name="seo_keyword"') && editForm.includes('name="seo_keyword"'), 'both forms expose SEO keyword metadata');


assert.ok(source.includes("const existingHeroMedia=target.querySelector(':scope > .hero-media')") && source.includes("video.src=url") && source.includes("image.src=url"), 'background media picker must replace existing hero video or image with either media type');
assert.ok(source.includes("syncBackgroundSelection") && source.includes("button.setAttribute('aria-pressed',String(active))") && source.includes("activeVariant===value"), 'background picker must expose the currently selected background preset or media option');
assert.ok(source.includes("target.querySelectorAll(':scope > video.cms-video-background__media,:scope > .hero-media')"), 'switching to a color preset must remove the previously selected hero media');
assert.ok(styles.includes('.builder-background-option{display:block;width:100%') && styles.includes('background-color:#edf2f5!important') && styles.includes('.builder-background-option.is-active{background-color:#294f63!important'), 'all four background controls must have opaque backgrounds and a distinct active state');

console.log('OK: visual section library, insertion points, HTML mode and metadata fields');
