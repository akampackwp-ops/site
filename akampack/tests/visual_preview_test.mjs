import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { Script, runInNewContext } from 'node:vm';

const read = path => readFileSync(path, 'utf8');
const engine = read('akampack/admin/assets/visual-preview.js');
const menu = read('akampack/admin/assets/menus.js');
const footer = read('akampack/admin/assets/builder.js');
const builder = read('akampack/admin/assets/builder.js');
const menuPage = read('akampack/admin/menus.php');
const footerPage = read('akampack/admin/footer.php');
const contentEdit = read('akampack/admin/content-edit.php');
const articleEdit = read('akampack/admin/article-edit.php');
const menuRepository = read('akampack/app/menu_repository.php');
const renderer = read('akampack/app/content_renderer.php');
const pageScript = read('akampack/assets/page.js');
const publicScript = read('akampack/assets/public.js');
const publicIndex = read('akampack/index.php');

assert.doesNotThrow(() => new Script(pageScript), 'public page script must parse as JavaScript');
assert.doesNotThrow(() => new Script(publicScript), 'public interaction script must parse as JavaScript');
for (const [name, source] of Object.entries({ engine, menu, footer, builder })) {
  assert.doesNotThrow(() => new Script(source), name + ' must parse as JavaScript');
}

assert.ok(pageScript.includes(".video-play, .profile-team-video[data-video-src], .profile-land-note button[data-video-src]") && pageScript.includes("source.src = sourceUrl") && pageScript.includes('video.load();'), 'profile video buttons must open the shared video popup and load each button own source');
assert.ok(publicScript.includes("document.querySelectorAll('form.contact-form')") && publicScript.includes("'/contact-submit.php'") && publicScript.includes('form.action = publicAssetUrl'), 'contact forms must submit to the installation-local PHP endpoint regardless of a stale mailto action');
assert.ok(publicScript.includes('form.noValidate = true') && publicScript.includes('setCustomValidity(localizedMessage(field))'), 'contact form validation messages must be localized instead of using browser-default English');
assert.ok(publicIndex.includes('$documentLanguage') && publicIndex.includes('lang="<?= $escape($documentLanguage) ?>"'), 'public document language must follow the active multilingual URL prefix');
assert.ok(publicIndex.includes('page.js?v=profile-video-popup-slider-sync-2-20261228'), 'public page interactions must use the refreshed slider synchronization asset');

for (const directive of [
  "default-src 'none'",
  "img-src 'self' https: data:",
  "media-src 'self' https:",
  "script-src 'none'",
  "object-src 'none'",
  "frame-src 'none'",
  "connect-src 'none'",
  "form-action 'none'",
  "base-uri 'self'",
]) {
  assert.ok(engine.includes(directive), 'shared preview CSP must retain ' + directive);
}

assert.ok(engine.includes('const bindEditable=') && engine.includes("frame.addEventListener('load',handleLoad)"), 'shared engine must bind edit handlers after every preview document load');
assert.ok(engine.includes('inputHandler=()=>onInput(region.innerHTML,region)') && engine.includes('detach();'), 'shared editable binding must detach stale document listeners before rebinding');
assert.ok(engine.includes('const bindDocumentEvent=') && engine.includes('frame.addEventListener(\'load\',attach)') && engine.includes('doc.addEventListener(type,listener,options)'), 'shared engine must delegate document events across preview loads');
assert.ok(engine.includes('activeDocument.removeEventListener(type,activeListener,options)'), 'shared delegated events must remove the previous document listener');
assert.ok(engine.includes('const readEditable=') && engine.includes('return region?region.innerHTML:null'), 'shared engine must expose safe current-document readback');
assert.ok(engine.includes('const serializeEditable=') && engine.includes('clone.querySelectorAll(selector)'), 'shared engine must serialize editable HTML from a clean clone');
assert.ok(engine.includes('const sectionContext=') && engine.includes("target.closest?.('[data-section-key]')") && engine.includes('const sectionRoot='), 'shared engine must resolve a stable section context from any preview target');
assert.ok(engine.includes("parsed.querySelectorAll('[data-section-key]').forEach(node=>node.removeAttribute('data-section-key'))"), 'composer must clear user-supplied section ownership attributes before assigning trusted keys');
assert.ok(engine.includes('const createSectionRegistry=') && engine.includes('register:(key,section,index)') && engine.includes('resolve:(doc,target,sections)=>') && engine.includes('size:()=>entries.size'), 'shared engine must provide a keyed model registry for unified preview event routing');
assert.ok(engine.includes('const sectionOperation=') && engine.includes('operation===\'duplicate\'') && engine.includes('operation===\'insert\''), 'shared engine must expose bounded, reusable section operations');
assert.ok(engine.includes('entries.set(key,{key,section,index})') && engine.includes('const serializeSection='), 'shared registry and serializer must expose and preserve stable section keys for inline editing');
assert.ok(builder.includes('const sectionRegistry=window.CMSVisualPreview.createSectionRegistry()') && builder.includes('sectionRegistry.clear()') && builder.includes('sectionRegistry.register(sectionKey(section),section,index)'), 'builder must keep its live section models registered by stable preview key');
assert.ok(engine.includes('const composeSections=') && engine.includes("node.setAttribute('data-section-key',item.key)") && engine.includes("output.join('')"), 'shared engine must compose consecutive HTML fragments with stable section ownership');
assert.ok(engine.includes("clone.removeAttribute('data-page-section-id')") && engine.includes("clone.querySelectorAll('[data-page-section-id]')"), 'preview serialization strips editor-only page section identifiers from all section descendants');
assert.ok(engine.includes('const renderStructuredSection=') && engine.includes("content-section--'+type") && engine.includes('safeMediaUrl') && engine.includes('section.items.slice(0,6)'), 'shared composer must render structured hero, text, image-text and bounded card sections using the public content markup contract');
const previewWindow = { location: { href: 'https://example.test/admin/edit.php', origin: 'https://example.test' } };
runInNewContext(engine, { window: previewWindow, URL });
const renderStructuredSection = previewWindow.CMSVisualPreview.renderStructuredSection;

const sectionOperation = previewWindow.CMSVisualPreview.sectionOperation;
const operationList = [{ heading: 'first', nested: { value: 1 } }, { heading: 'second' }];
const moveResult = sectionOperation(operationList, 'move', 0, 1);
assert.equal(moveResult.changed, true);
assert.equal(moveResult.index, 1);
assert.deepEqual(operationList.map(item => item.heading), ['second', 'first'], 'move must preserve the order requested by the caller');
const duplicateResult = sectionOperation(operationList, 'duplicate', 0);
assert.equal(duplicateResult.changed, true);
assert.equal(duplicateResult.index, 1);
assert.equal(operationList.length, 3, 'duplicate must insert exactly one section');
operationList[1].nested = { value: 9 };
assert.equal(operationList[2].nested.value, 1, 'duplicate must not share nested model references');
const emptyInsertResult = sectionOperation([], 'insert', 0, { type: 'text', heading: 'first' });
assert.equal(emptyInsertResult.changed, true);
assert.equal(emptyInsertResult.index, 0);
const emptyInsert = [{ type: 'text', heading: 'first' }];
assert.equal(sectionOperation(emptyInsert, 'insert', 1, { type: 'cards', items: [] }).index, 1, 'insert must support append');
const removeResult = sectionOperation(emptyInsert, 'remove', 1);
assert.equal(removeResult.changed, true);
assert.equal(removeResult.index, 0);
const removeLastResult = sectionOperation(emptyInsert, 'remove', 0);
assert.equal(removeLastResult.changed, true, 'removing the final section must succeed');
assert.equal(removeLastResult.index, -1, 'removing the final section must return the empty selection');
assert.equal(sectionOperation([{ type: 'text' }], 'duplicate', 0, undefined, 1).changed, false, 'duplicate must respect the section limit');
assert.equal(sectionOperation([], 'insert', 0, { type: 'text' }, 1).changed, true, 'insert at the exact limit must be allowed');
assert.equal(sectionOperation([{ type: 'text' }], 'insert', 1, { type: 'cards' }, 1).changed, false, 'insert must reject a full list');
assert.equal(sectionOperation([{ type: 'text' }], 'move', 0, 1).changed, false, 'move must reject an out-of-range destination');
assert.equal(sectionOperation([{ type: 'text' }], 'unknown', 0).changed, false, 'unknown operations must be rejected');

const structuredHero = renderStructuredSection({
  type: 'hero', palette: 'dark', eyebrow: '<script>alert(1)</script>',
  heading: 'A&B <test>', body: 'one\ntwo', image_url: '/media/a.webp', image_alt: '"alt"',
}, true);
const structuredCards = renderStructuredSection({
  type: 'cards', columns: 3, heading: 'Features',
  items: [{ title: 'one', body: 'a' }, { title: 'two', body: 'b' }],
});
assert.ok(structuredHero.includes('&lt;script&gt;') && structuredHero.includes('A&amp;B &lt;test&gt;') && !structuredHero.includes('<script>'), 'structured preview must escape user-controlled text');
assert.ok(structuredHero.includes('alt="&quot;alt&quot;"') && structuredHero.includes('one<br>two') && structuredHero.includes('src="/media/a.webp"'), 'structured preview must escape attributes, preserve line breaks and render local media');
assert.ok(structuredHero.includes('<h1') && structuredCards.includes('content-section--columns-3') && structuredCards.includes('<article'), 'structured preview must preserve primary heading and card layout');
assert.ok(!renderStructuredSection({ type: 'hero', image_url: 'javascript:alert(1)' }).includes('javascript:'), 'structured preview must reject unsafe media URLs');

assert.ok(engine.includes('escapeText(section.heading)') && engine.includes("replace(/\\r\\n|\\r|\\n/g,'<br>')") && engine.includes("renderStructuredSection(item.section,item.primaryHeading===true)"), 'structured preview markup must escape user text, preserve line breaks and enter the same ordered section composer');
assert.ok(engine.includes("url.origin!==window.location.origin||url.username||url.password||url.hash") && engine.includes("url.pathname+url.search"), 'composed preview must reject external, credentialed, or fragment stylesheet URLs while preserving trusted cache queries');
assert.ok(builder.includes("url.origin!==window.location.origin||url.username||url.password||url.hash") && builder.includes("url.pathname+url.search"), 'individual HTML section previews must preserve trusted cache queries on same-origin stylesheets');
assert.ok(engine.includes("parsed.querySelectorAll('script,noscript,iframe,frame,frameset,object,embed,portal,meta,base')") && engine.includes("name.startsWith('on')") && engine.includes("/^javascript:/i.test(value)"), 'shared section composer must sanitize executable elements and unsafe attributes');
assert.ok(builder.includes("parsed.querySelectorAll('a[target]')") && builder.includes("['_blank','_self','_parent','_top']") && builder.includes("node.setAttribute('rel','noopener noreferrer')") && !builder.includes("'target','ping'"), 'page builder preview must preserve the four safe link targets and protect new-tab links');
assert.ok(engine.includes("parsed.querySelectorAll('style')") && engine.includes(String.raw`source.replace(/\/\*[\s\S]*?\*\//g,'')`) && engine.includes('String.fromCharCode(92)'), 'unified preview must strip harmless CSS comments and reject obfuscated resource loading');
assert.ok(builder.includes('const sectionIdPattern=') && builder.includes('section_id:sectionId') && builder.includes('sectionKey(section)') && builder.includes('sectionRegistry.register(sectionKey(section),section,index)') && engine.includes("node.setAttribute('data-section-key',item.key)"), 'builder and shared composer must use persisted stable section identities as preview keys');
assert.ok(builder.includes('window.CMSVisualPreview.serializeSection(unifiedPreviewFrame,owner.key') && builder.includes("removeAttributes:['data-builder-image-target','data-builder-tools-root']") && builder.includes("removeSelectors:['[data-builder-ui]']"), 'page builder must use the shared clean HTML serializer for the active unified section');
assert.ok(engine.includes("frame.removeEventListener('load',handleLoad)") && engine.includes('detach();'), 'shared editable event binding must be disposable');
assert.ok(engine.includes('const observeHeight=') && engine.includes('dispose:()=>'), 'shared engine must expose a disposable preview height observer');
assert.ok(builder.includes('CMSVisualPreview.observeHeight(unifiedPreviewFrame,doc)'), 'page builder must use the shared height observer');
assert.ok(!builder.includes('new ResizeObserver(resize)') && !builder.includes('new MutationObserver(resize)'), 'page builder must not maintain duplicate local resize observers');
assert.ok(!builder.includes('resizeObserver') && !builder.includes('mutationObserver') && !builder.includes('resizeFrame'), 'page builder must not retain removed local observer state');
assert.ok(builder.includes("CMSVisualPreview.bindDocumentEvent(unifiedPreviewFrame,'input'") && builder.includes('stopUnifiedInput?.();'), 'page builder must use and dispose the shared editable preview lifecycle');
assert.ok(builder.includes("CMSVisualPreview.bindDocumentEvent(unifiedPreviewFrame,'click',activeDoc=>event=>") && builder.includes('stopUnifiedClicks?.();'), 'page builder interactions must use and dispose the shared document event lifecycle');
assert.ok(builder.includes('const resolveUnifiedOwner=(activeDoc,target)=>') && builder.includes('const owner=resolveUnifiedOwner(activeDoc,target);if(!owner)return;'), 'preview click handling must resolve and verify the owning section through the shared registry');
assert.ok(!builder.includes("doc.addEventListener('click',event=>"), 'page builder must not register a private document click handler');
assert.ok(builder.includes('const imagePickerForDocument=') && builder.includes("imagePickerForDocument(video.closest('.cms-video-background')||video,activeDoc,save)") && builder.includes('imagePickerForDocument(image,activeDoc,save,true)'), 'image replacement must use the active preview document');
assert.ok(!builder.includes('doc.body.addEventListener(\'input\',saveVisualEdit)'), 'page builder must not keep a duplicate local input listener');

assert.ok(builder.includes('CMSVisualPreview.document(') && builder.includes('CMSVisualPreview.composeSections('), 'shared section builder must render menu, footer and page sections through one preview engine');
assert.ok(menuPage.includes('data-content-builder') && menuPage.includes('data-builder-raw-html') && menu.includes('CMSVisualPreview.renderStructuredSection('), 'menu HTML must be editable through the shared section builder and serialize only authored markup');
assert.ok(footerPage.includes('data-content-builder') && footerPage.includes('data-preview-tail') && footer.includes('CMSVisualPreview.renderStructuredSection('), 'footer HTML must use the shared section builder and keep the selected menu preview outside saved footer markup');

assert.ok(menuPage.includes('visual-preview.js?v=shared-preview-22') && menuPage.includes('builder.js?v=target-blank-preview-2-20261228'), 'menu page must load the current shared preview assets');
assert.ok(footerPage.includes('visual-preview.js?v=shared-preview-22') && footerPage.includes('builder.js?v=target-blank-preview-2-20261228'), 'footer page must load the current shared preview assets');
assert.ok(contentEdit.includes('visual-preview.js?v=shared-preview-22'), 'page editor must load the current shared preview engine');
assert.ok(contentEdit.includes('builder.js?v=target-blank-preview-2-20261228'), 'page editor must load the builder with shared edit lifecycle');
assert.ok(builder.includes('Math.round(window.innerHeight||720)') && builder.includes('--builder-viewport-height:') && builder.includes('@media(min-width:761px){.hero.hero-portraits[data-section-id=\"section-09\"]'), 'portrait hero preview must use a stable desktop viewport height without forcing mobile preview height');
assert.ok(!articleEdit.includes('visual-preview.js') && !articleEdit.includes('builder.js'), 'article editor must remain independent from the page builder');
assert.ok(menuRepository.includes('cms_content_render_sanitize_html($html, true)'), 'custom menu HTML must pass through the server-side sanitizer while retaining the trusted builder wrapper');
assert.ok(footerPage.includes('cms_content_render_sanitize_html($posted, true)'), 'footer HTML must pass through the server-side sanitizer');

console.log('OK: shared visual preview lifecycle, submit synchronization, CSP and server sanitization');
