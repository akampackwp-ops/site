import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const read = path => readFileSync(path, 'utf8').replace(/\r\n/g, '\n');
const builder = read('akampack/admin/assets/builder.js');
const engine = read('akampack/admin/assets/visual-preview.js');
const page = read('akampack/admin/content-edit.php');
const article = read('akampack/admin/article-edit.php');
const menus = read('akampack/admin/menus.php');
const footer = read('akampack/admin/footer.php');
const pageStyles = read('akampack/admin/assets/builder.css');
const save = read('akampack/admin/assets/content-save.js');
const slug = read('akampack/admin/assets/page-slug.js');
const workspace = read('akampack/admin/assets/editor-workspace.css');
const home = read('theme/home.html');

assert.ok(builder.includes("[data-builder-tool][data-action=code]>span{font-size:22px;transform:translateY(-2px)}") && builder.includes("icon.textContent=glyph;button.append(icon)"), 'only the code glyph is larger and raised inside its unchanged square button');
assert.ok(builder.includes('[data-builder-tool][data-action=remove]>span{transform:translateY(-2px)}') && !builder.includes('[data-builder-tool][data-action=remove]{transform:'), 'only the remove glyph is raised; its square button stays in place');

for (const marker of [
  'const sectionIdPattern=/^[A-Za-z0-9][A-Za-z0-9_-]{0,79}$/',
  'const addSectionIdentityToMarkup=',
  "const savedId=node.getAttribute('data-page-section-id')||'';",
  "if(section.type==='html')return addSectionIdentityToMarkup(section.html,section.section_id);",
  "const newSectionId=()=>{const bytes=new Uint8Array(16);",
  'section_id:sectionId',
  'duplicate.section_id=newSectionId()',
  'data.sections[result.index].section_id=newSectionId()',
  'const sectionRegistry=window.CMSVisualPreview.createSectionRegistry()',
  'const sectionKey=section=>{if(!section||typeof section!==\'object\')return \'\';if(!sectionIdPattern.test(section.section_id||\'\'))section.section_id=newSectionId();return section.section_id;}',
  'sectionRegistry.clear()',
  'sectionRegistry.register(sectionKey(section),section,index)',
  'const updateUnifiedPreview=()=>',
  "const itemIds=new Set();for(const item of result.items){if(itemIds.has(item.id))throw new Error('invalid media picker response: شناسه تکراری در فهرست فایل‌ها');itemIds.add(item.id);}",
  "status.setAttribute('aria-live','polite')",
  "status.remove()",
  'const htmlFromSections=()=>{',
  'window.CMSVisualPreview.renderStructuredSection(section,hasHeading&&!hasPrimaryHeading)',
  'let formSubmitting=false,formDirty=false',
  "const markFormDirty=event=>{if(event.target===source)return;formDirty=true;formRevision++;}",
  "source.form.addEventListener('input',markFormDirty);",
  "if(formDirty||syncTimer||syncFailed||sourceInvalid||source.value!==initialSavedValue)",
  'let unifiedPreviewOpen=true', 'const renderOutline=()=>{\n if(!outline)return;', 'const render=()=>{\n registerUnifiedSections();\n if(unifiedPreviewOpen&&selected>=0&&data.sections[selected])pendingUnifiedFocusKey=sectionKey(data.sections[selected]);\n updateUnifiedPreview();\n refreshUnifiedTools();\n};',
  'CMSVisualPreview.composeSections(sections)',
  'serializeSection(unifiedPreviewFrame,owner.key',
  'sectionRegistry.resolve(activeDoc,target)',
  'const anchor=activeDoc.getSelection?.()?.anchorNode',
  'if(editTarget&&editTarget!==activeDoc.body)owner=sectionRegistry.resolve(activeDoc,editTarget)',
  "doc.body.contentEditable='true'",
  'unifiedPreviewFrame.srcdoc=',
  'setUnifiedPreview(!unifiedPreviewOpen)',
  "bindDocumentEvent(unifiedPreviewFrame,'click'",
  'const imagePickerForDocument=',
  'const mediaUrl=validImage(item.url);if(!mediaUrl)return false;',
  "const url=validImage(item.url);if(!url)return;",
  'const syncUnifiedSection=',
  'const handleUnifiedPreviewClick=',
  "activeDoc.querySelectorAll('[data-builder-tools-root].is-builder-selected')",
  "?.classList.add('is-builder-selected')",
  '[data-builder-tools-root].is-builder-selected>[data-builder-tools]',
  "const installUnifiedSectionTools=doc=>", "filter(node=>!['STYLE','LINK','META','TITLE','SCRIPT'].includes(node.tagName))",
  "const vector=target.closest('svg,i[class],span.material-icons,span.material-symbols-outlined,[class~=\"icon\"],[class^=\"icon-\"],[class*=\" icon-\"],[class~=\"fa\"],[class^=\"fa-\"],[class*=\" fa-\"],[class~=\"bi\"],[class^=\"bi-\"],[class*=\" bi-\"],[class^=\"ri-\"],[class*=\" ri-\"],[class~=\"material-icons\"],[data-icon]')", "iconPicker(vector,activeDoc,save)",
  "const anchor=target.closest('a')", "if(anchor&&target.closest('svg'))", 'linkPicker(anchor,',
  'const registerUnifiedSections=()=>', 'const resolveUnifiedOwner=(activeDoc,target)=>', 'event.composedPath?.()[0]', 'drag.setPointerCapture(event.pointerId)',
  "drag.addEventListener('keydown',event=>",
  'reorder(current.index,destination)',
  "pendingUnifiedFocusKey=sectionKey(data.sections[destination])",
  "if(pendingUnifiedFocusKey){const focusKey=pendingUnifiedFocusKey;pendingUnifiedFocusKey=''",
  'if(unifiedPreviewOpen&&selected>=0&&data.sections[selected])pendingUnifiedFocusKey=sectionKey(data.sections[selected])',
  "nextRoot?.classList.add('is-builder-selected')",
  "nextRoot?.querySelector('[data-action=\"drag\"]')?.focus()",
  'doc.elementsFromPoint(x,y)',
  "doc.addEventListener('pointermove',moveDrag,true)",
  "doc.addEventListener('pointerup',finishDrag,true)",
  "dragGhost=region.cloneNode(true)",
  "region.classList.add('is-builder-drag-source')",
  "data-builder-drop-position",
  "nearestDistance=Infinity",
  "nearest={element:candidate,owner,after}",
  "dropIndex=Math.max(0,Math.min(data.sections.length-1,hit.owner.index+(after?1:0)))",
  "doc.addEventListener('wheel',scrollWhileDragging,{capture:true,passive:false})",
  "pageView.scrollBy({top,left,behavior:'auto'})", "event.deltaMode===1?16:event.deltaMode===2", "doc.addEventListener('wheel',scrollWhileDragging,{capture:true,passive:false})",
  "moveDrag(event);const destination=dropIndex",
  "makeButton('drag','⠿','گرفتن و جابه‌جایی سکشن')",
  "makeButton('background','◐','تنظیم پس‌زمینه سکشن')",
  "makeButton('remove','×','حذف سکشن')",
  "target.closest('[data-builder-ui]')",
  "removeSelectors:['[data-builder-ui]']",
  "removeAttributes:['data-builder-image-target','data-builder-tools-root']",
  'const applyUnifiedPalette=',
  'const openUnifiedBackgroundMedia=',
  'const openUnifiedPosterPicker=',
  'const makeUnifiedSection=',
  'unifiedMoveUpButton?.addEventListener',
  'unifiedMoveDownButton?.addEventListener',
  'unifiedDuplicateButton?.addEventListener',
  "sectionOperation(data.sections,'duplicate',owner.index)",
  "sectionOperation(data.sections,'remove',current.index)",
  "sectionOperation(data.sections,'move',from,to)",
  "unifiedBackgroundMediaButton.textContent=section?.type==='html'?'تصویر/ویدئوی پس‌زمینه':'تصویر/ویدئوی محتوای سکشن'",
  "confirmInBuilder('سکشن انتخاب‌شده حذف شود؟'",
  'unifiedRemoveButton?.addEventListener',
  'const confirmInBuilder=(message,onConfirm)=>',
  'builder-confirm-layer',
  'unifiedAddButtons.forEach',

  "section.type==='html'?unifiedRoots(doc,owner).map(node=>node.matches('video')?node:node.querySelector('video')).find(Boolean):null",
  "unifiedRoots(activeDoc,owner).some(node=>node.matches('video')||node.querySelector('video'))",
  'htmlVideo.poster=url',
  'clearBackgroundMediaForDocument(target)',
  'imagePickerForDocument(video.closest(\'.cms-video-background\')||video,activeDoc,save)',
  'iconPicker(vector,activeDoc,save)',
  'linkPicker(anchor,',
]) assert.ok(builder.includes(marker), 'Missing current builder lifecycle contract: ' + marker);
assert.ok(!builder.includes('window.confirm('), 'builder must use the accessible custom confirmation dialog instead of native browser confirmation');

for (const marker of [
  'const createSectionRegistry=()=>',
  'const resolveEntry=(key,sections)=>',
  'const index=sections.indexOf(entry.section)',
  'resolve:(doc,target,sections)=>',
  'const composeSections=sections=>',
  'const renderStructuredSection=',
  'safeMediaUrl',
  'const sectionContext=(doc,target)=>',
  'const sectionRoot=(doc,key)=>',
  'const bindDocumentEvent=',
  'const observeHeight=',
  'const serializeEditable=',
  'url.origin!==window.location.origin',
  'url.pathname+url.search'
]) assert.ok(engine.includes(marker), 'Missing shared preview engine contract: ' + marker);

assert.ok(engine.includes("parsed.querySelectorAll('script,noscript,iframe,frame,frameset,object,embed,portal,meta,base').forEach(node=>node.remove());") && !engine.includes("object,embed,portal,form,meta,base") && engine.includes("['srcdoc','target','ping','autofocus']") && !engine.includes("['srcdoc','action','formaction','target','ping','autofocus']") && engine.includes("form-action 'none'"), 'visual page builder must preserve form markup and submission attributes while CSP blocks form submission inside the preview');

assert.ok(page.includes("visual-preview.js?v=shared-preview-22"), 'page editor must load the current shared preview engine');
assert.ok(page.includes('data-unified-preview-container') && page.includes('data-unified-preview-frame') && !page.includes('data-unified-preview aria-pressed'), 'page editor must expose only the always-visible full-page preview frame');
assert.ok(!page.includes('builder-preview-controls') && !page.includes('data-builder-canvas'), 'legacy canvas and top preview controls must be removed from page editor markup');
assert.ok(builder.includes("bindDocumentEvent(unifiedPreviewFrame,'paste'") && builder.includes(".content-section__heading,.content-section__eyebrow,.content-section__copy,.content-section__card h3,.content-section__card p") && builder.includes("getData('text/plain')") && builder.includes("range.insertNode(fragment)") && builder.includes("dispatchEvent(new activeDoc.defaultView.Event('input',{bubbles:true}))") && builder.includes(String.raw`plain.replace(/\r\n?/g,'\n').split('\n')`), 'pasting into structured title and text fields must insert plain clipboard text, preserve line breaks and keep the preview data synchronized');
assert.ok(builder.includes("document.addEventListener('cms:content-saved'") && builder.includes('initialSavedValue=source.value') && builder.includes('formDirty=false') && builder.includes('savedRevision!==String(formRevision)') && save.includes('builderRevision') && save.includes('builderRevision, sourceJson: body.get(\'source_json\') }') && builder.includes('source.value!==savedSourceJson'), 'successful AJAX save clears the builder unload warning only when no newer edits were made during the request');
assert.ok(save.includes('status: result.status') && slug.includes("detail.status === 'published'") && slug.includes('content-preview.php?id='), 'new page preview link is created immediately after AJAX save for both draft and published states');
assert.ok(page.includes('data-page-slug-view') && page.includes('data-homepage-view'), 'existing page preview link exposes stable live-update markers');
assert.ok(page.includes('jalali-picker.js?v=date-trigger-date-time-separator-2-20261226') && !article.includes('jalali-picker.js'), 'Jalali publication calendar is loaded on page editor where its control exists');
assert.ok(workspace.includes('body.page-editor .page-workbar-actions .page-date-control') && workspace.includes('.jalali-calendar[hidden]{display:none!important}'), 'publication date trigger and popup have isolated non-nested editor styles');
assert.ok(builder.includes('.product-hero{height:auto!important;min-height:0!important;block-size:auto!important;min-block-size:0!important}'), 'product hero height is reset only inside the unified builder preview document');
assert.ok(home.includes('src="/akampack/media/header.mp4"') && home.includes('href="/akampack/#about"') && home.includes('href="/akampack/#process"'), 'home hero keeps its installation-local video path and section links');
assert.ok(builder.includes("const palette=[['none','بدون زمینه'],['dark','زمینه تیره'],['muted','زمینه ملایم'],['light','زمینه روشن']]"), 'unified preview section tools must retain the no-background and color palette options');
assert.ok(builder.includes('data-builder-code-popover') && builder.includes("codeArea.addEventListener('dblclick'") && builder.includes('originalCodeValue') && !builder.includes('codeCopy') && !builder.includes('codeApply') && !builder.includes('sectionCodeEditor'), 'section code editing must use a plain inline textarea, select all on double click and save on close without action buttons');
assert.ok(pageStyles.includes('[data-builder-code-popover] .builder-code-input') && pageStyles.includes('width:100%') && pageStyles.includes('height:200px') && pageStyles.includes('overflow-y:scroll') && pageStyles.includes('outline:0!important') && pageStyles.includes('overflow:auto') && !pageStyles.includes('builder-code-actions'), 'inline section code editor must be a taller, smaller-font full-width textarea without action buttons');
assert.ok(!builder.includes("button.is-selected::after{content:\"✓\"") && !builder.includes("?' ✓':'"), 'background selection must use only selected styling without duplicate check marks');
assert.ok(builder.includes("toolbar.append(drag,remove,code,background,duplicate,popover,codePopover)") , 'section tools must place delete second and code editing third');
assert.ok(builder.includes("makeButton('drag','⠿','گرفتن و جابه‌جایی سکشن')") && builder.includes("makeButton('remove','×','حذف سکشن')"), 'unified preview must expose in-preview drag and delete tools');
assert.ok(builder.includes("makeButton('duplicate','▣','تکثیر سکشن')") && !builder.includes("makeButton('insert','+','افزودن سکشن از کتابخانه')") && !builder.includes('libraryPicker('), 'unified preview retains duplication but removes the section-library insert control');
assert.ok(!builder.includes("data-builder-page-tools") && !builder.includes("افزودن متن") && !builder.includes("افزودن تصویر و متن"), 'unified preview must not expose direct section-type insertion buttons');
assert.ok(!builder.includes("panel.setAttribute('data-section-library','')") && !page.includes('data-unified-add') && !menus.includes('data-unified-add') && !footer.includes('data-unified-add'), 'page, menu and footer editors no longer render section-library or add-section controls');
assert.ok(builder.includes("opacity:0;visibility:hidden;pointer-events:none") && builder.includes("[data-builder-tools-root]:hover>[data-builder-tools]"), 'floating insertion control stays hidden until a section is hovered');
assert.ok(page.includes('builder.css?v=section-tool-icons-refined-1-20261226'), 'page editor must load the inline code editor stylesheet version');
assert.ok(pageStyles.includes('.builder-unified-preview iframe{'), 'full-page preview surface must have dedicated responsive editor styling');
assert.ok(builder.includes("assetBase+'typography.css'") && builder.includes("assetBase+'content-renderer.css?v=video-3'"), 'unified preview must load the same typography and structured content renderer styles as the private public-page preview');
assert.ok(!builder.includes("el('iframe','builder-html-preview')"), 'legacy per-section iframe renderer must be removed');
assert.ok(builder.includes("root.hasAttribute('data-builder-raw-html')") && builder.includes("builder:preview-tail-change") && builder.includes("selectedId:selectedMediaItems[0]?.id||''") && builder.includes("selectedIds:selectedMediaItems.map(item=>item.id)") && builder.includes("selectedIconName===item.name") && builder.includes("data-icon-name"), 'media and icon pickers must highlight the currently selected library assets');
assert.ok(builder.includes('selectedItems.clear();initialSelectedItems.clear();preselectedIds=') && builder.includes('initialSelectedItems.forEach((item,id)=>selectedItems.set(id,item))'), 'media picker must reset selection snapshots between separate openings while retaining the current gallery selection');
assert.ok(builder.includes('pointerSelecting=false;') && builder.includes("card.addEventListener('pointerdown',event=>{pointerSelecting=true;") && builder.includes("if(multiple&&!pointerSelecting)lastFocusedIndex=result.items.indexOf(item)"), 'media picker must preserve the shift-selection anchor when pointer focus moves before click');
assert.ok(builder.includes("entry.classList.add('is-selected');entry.setAttribute('aria-pressed','true')"), 'shift-range selection must expose selected state to assistive technology as well as visually');
assert.ok(builder.includes('lastFocusedIndex=-1;pointerSelecting=false;') && builder.includes("multiple=options.multiple===true;lastFocusedIndex=-1;pointerSelecting=false;"), 'media picker must reset the shift-selection anchor when paging or reopening');
assert.ok(builder.includes("if(searchTimer)clearTimeout(searchTimer);\n  searchTimer=0;\n  activeSearch=search.value.trim();") && builder.includes('requestSequence++;requestController?.abort();\n   list.replaceChildren();pages.replaceChildren();') && builder.includes('utf8Bytes(activeSearch)>200'), 'over-limit UTF-8 searches must cancel pending and in-flight requests and clear stale results');
assert.ok(builder.includes("const params=new URLSearchParams({page:String(Number.isSafeInteger(page)&&page>0?Math.min(page,100000):1)});if(['image','video'].includes(activeMimeType))params.set('mime_type',activeMimeType);if(activeSearch)params.set('search',activeSearch);") && builder.includes("searchTimer=setTimeout(()=>{searchTimer=0;load(1);},250);"), 'media picker search must URL-encode the query, retain MIME filters, debounce input and restart from page one');
assert.ok(builder.includes('if(sequence!==requestSequence)return;') && builder.includes("if(sequence!==requestSequence||error.name==='AbortError')return;"), 'stale or aborted media picker responses must not overwrite the latest search results');
assert.ok(builder.includes("card.classList.remove('is-selected')") && builder.includes("card.setAttribute('aria-pressed','false')") && builder.includes('if(multiple&&selectedItems.delete(item.id)){deselectedIds.add(item.id);') && builder.includes("confirm.textContent=selectedItems.size?'تأیید '+selectedItems.size+' تصویر':'حذف همه تصاویر'"), 'unavailable media previews must be removed from multi-selection and reflected in the confirmation count');
assert.ok(builder.includes("'حذف همه تصاویر'") && builder.includes('for(let index=sliderImages.length-1;index>=items.length;index--)') && builder.includes('parent.append(template)') && builder.includes("node?.remove()"), 'gallery selection must support removing existing images and variable item counts');
assert.ok(builder.includes("const isVideoElement=element.matches('video')") && builder.includes("mimeType:(isSlider||isInlineImage&&!allowVideo)?'image':''") && builder.includes('imagePickerForDocument(image,activeDoc,save,true)') && builder.includes("else if(isVideoElement)"), 'unified media picker must allow image and video replacement for video elements');
assert.ok(page.includes("builder.js?v=target-blank-preview-2-20261228"), 'page editor must load the current unified-only builder asset');
assert.ok(article.includes("content_type") && !article.includes('visual-preview.js') && !article.includes('builder.js'), 'article editor must remain isolated from the visual page builder');
assert.ok(menus.includes('visual-preview.js') && footer.includes('visual-preview.js'), 'menu and footer editors must use the shared preview document engine');
assert.ok(footer.includes('builder.js?v=target-blank-preview-2-20261228') && footer.includes('data-content-builder data-builder-raw-html') && footer.includes('data-unified-preview-frame'), 'footer editor must use the same live visual builder and unified preview as the menu editor');
assert.ok(footer.includes('data-mode-visual') && footer.includes('data-mode-code') && footer.includes('data-menu-html') && footer.includes('name="footer_html"'), 'footer editor must retain visual/code modes and submit sanitized HTML through its existing field');
assert.ok(footer.includes('footer-save.js?v=footer-builder-parity-1-20261223') && footer.includes('name="csrf"'), 'footer editor must preserve CSRF protection and AJAX save feedback');


console.log('OK: section registry, click ownership, shared preview lifecycle, serialization and editor isolation');
assert.ok(engine.includes("transientBuilderClasses=new Set(['is-builder-selected','is-builder-drag-source'])") && engine.includes("clone.querySelectorAll('[class]')"), 'saved footer and other HTML sections must not retain transient visual-builder selection or drag classes');
