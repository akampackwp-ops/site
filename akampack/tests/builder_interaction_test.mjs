import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = readFileSync('akampack/admin/assets/builder.js', 'utf8');
const styles = readFileSync('akampack/admin/assets/builder.css', 'utf8');
const contentStyles = readFileSync('akampack/admin/assets/content.css', 'utf8');
const adminSource = readFileSync('akampack/app/content_admin.php', 'utf8');
const createForm = readFileSync('akampack/admin/content-create.php', 'utf8');
const editForm = readFileSync('akampack/admin/content-edit.php', 'utf8');
assert.ok(editForm.includes("$allowedQueryKeys = ['id', 'content_type'];") && !editForm.includes("=== 'POST' ? [] : ['id', 'content_type']"), 'edit form must accept its validated id/content_type query string on POST because the form submits to its current URL');
const required = [
  "const libraryPicker=(()=>{",
  "template[data-section-template]",
  "const makeInsertButton=index=>",
  "canvas.append(makeInsertButton(data.sections.length))",
  "builder-library-dialog",
  "frame.srcdoc=",
  "root.dataset.sectionLibraryUrl",
  "root.dataset.themeBase",
  "frame.setAttribute('sandbox','allow-same-origin')",
  "builder-html-preview",
  "contentEditable='true'",
  "mediaPicker(item=>",
  "linkPicker(anchor,(value,textValue)=>",
  "ویرایش متن و پیوند",
  "const walker=doc.createTreeWalker(anchor,NodeFilter.SHOW_TEXT)",
  "const safeLink=value=>",
  "const linkPicker=(()=>{",
  "const anchor=target.closest('a')",
  "doc.body.addEventListener('input',saveVisualEdit)",
  "doc.body.contentEditable='true'",
  "const setMode=mode=>",
  "data-mode-visual",
  "data-mode-code",
  "new DOMParser().parseFromString(raw,'text/html')",
  "type:'html',html:(index===0&&styles?styles+'\\n':'')+node.outerHTML",

];

for (const marker of required) {
  assert.ok(source.includes(marker), 'Missing builder interaction: ' + marker);
}

assert.ok(source.includes("const previewPolicy=\"<meta http-equiv=\\\"Content-Security-Policy\\\" content=\\\"default-src 'none';") && source.includes("script-src 'none'; object-src 'none'; frame-src 'none'; connect-src 'none'; form-action 'none';"), 'HTML preview must deny scripts, nested frames, network connections, forms and plugin content with a restrictive CSP');
assert.ok(source.includes("parsed.querySelectorAll('script,noscript,iframe,frame,frameset,object,embed,portal,form,meta,base').forEach(node=>node.remove())") && source.includes("['srcdoc','action','formaction','target','ping','autofocus'].includes(name)"), 'preview markup must strip active document elements and navigation/form attributes before placing HTML in the sandbox');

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


assert.ok(source.includes("querySelector('section.hero')||doc?.querySelector('section')"), 'background picker must target the hero section when it exists instead of an unrelated first section');
assert.ok(source.includes('backgroundTargetSelect') && source.includes('backgroundCandidates') && source.includes('selectedBackgroundTarget'), 'background media controls must allow choosing the exact section target instead of always changing the first hero');
assert.ok(source.includes('selectedBackgroundTarget?.ownerDocument===doc&&selectedBackgroundTarget.isConnected') && source.includes("backgroundTargetSelect.onchange=()=>{selectedBackgroundTarget=backgroundCandidates[Number(backgroundTargetSelect.value)]||null"), 'background target selection must apply only to a live node in the active preview document and update on explicit selection');
assert.ok(source.includes("backgroundTargetSelect.disabled=backgroundCandidates.length<2") && source.includes("node.querySelector('h1,h2,h3')?.textContent?.trim()"), 'background target choices must be labeled from section content and disabled when there is no meaningful choice');
assert.ok(source.includes("if(previous.tagName==='VIDEO')poster=previous.poster||'';") && !source.includes("if(previous.tagName==='IMG')poster=previous.currentSrc||previous.src"), 'replacing a background image with video must not silently reuse the image as a video poster');
assert.ok(source.includes("media.className='cms-section-background__media'") && source.includes("doc.createElement(isVideo?'video':'img')"), 'background media picker must consistently replace the background with either a dedicated image or video element');
assert.ok(source.includes("media.src=url;target.prepend(media)") && source.includes("media.load()") && source.includes("media.play()"), 'background media must be attached, loaded and played after selection');
assert.ok(source.includes("const videoUrl=validImage(item.url);if(!videoUrl)return false;") && source.includes("clearBackgroundMedia(target);\n       const video=doc.createElement('video')"), 'converting an existing image background to video must validate the URL and remove old media nodes before inserting the video');
assert.ok(source.includes("frame.setAttribute('allow','autoplay; fullscreen')"), 'HTML preview iframe must grant autoplay permission to background videos');
assert.ok(source.includes('const backgroundOptions=[],backgroundMenu=el(\'div\',\'builder-background-menu\')') && source.includes('backgroundControl.append(backgroundToggle,backgroundMenu)'), 'background controls must initialize once in a stable order before adding their four choices');
assert.ok(source.includes("backgroundToggle.focus({preventScroll:true})") && source.includes("backgroundControl.open=false"), 'closing the background menu must move focus to its visible toggle before hiding menu items');
assert.ok(source.includes("const pageX=window.scrollX,pageY=window.scrollY") && source.includes("requestAnimationFrame(()=>{restore();requestAnimationFrame(restore);})"), 'closing the background menu must restore the exact editor scroll position across layout frames');
assert.ok(source.includes("applyBackgroundPreset(variant);closeBackgroundControl()") && source.includes("closeBackgroundControl();mediaPicker("), 'both palette selection and media selection must close the menu without jumping the editor page');
assert.ok(!source.includes("doc.defaultView.getComputedStyle(target).backgroundImage!=='none'"), 'theme default backgrounds must not falsely mark the media choice as selected');
assert.ok(source.includes("cms-section-media-background>.cms-section-background__media") && source.includes("z-index:-2!important"), 'background media layering must keep hero overlay and text above the media');
assert.ok(source.includes("syncBackgroundSelection") && source.includes("button.setAttribute('aria-pressed',String(active))") && source.includes("activeVariant===value"), 'background picker must expose the currently selected background preset or media option');
assert.ok(source.includes("target.querySelectorAll(':scope > .cms-section-background__media,:scope > video.cms-video-background__media,:scope > .hero-media')"), 'switching to a color preset must remove previously selected background media');
assert.ok(styles.includes('.builder-section-tools,.builder-section:hover>.builder-section-tools') && styles.includes('opacity:1!important;pointer-events:auto!important'), 'all five corner tools must remain visible at full opacity');
assert.ok(styles.includes('.builder-section-tools .builder-tool-button:disabled') && styles.includes('background-color:#edf1f3!important'), 'disabled corner tools remain opaque and visibly disabled');
assert.ok(styles.includes('.builder-html-edit summary,.builder-background-toggle{opacity:1!important;background-color:#fff!important'), 'code and background controls must also use opaque surfaces');
assert.ok(styles.includes('.builder-background-option{display:block;width:100%') && styles.includes('background-color:#edf2f5!important') && styles.includes('.builder-background-option.is-active{background-color:#294f63!important'), 'all background choices must have opaque backgrounds and a distinct active state');

console.log('OK: visual section library, insertion points, HTML mode and metadata fields');

assert.ok(source.includes("cursor:text!important") && source.includes("[data-builder-image-target]{cursor:pointer!important}"), 'HTML visual preview must show a text caret over editable copy and a hand over replaceable images/backgrounds');
assert.ok(source.includes("element.setAttribute('data-builder-image-target','')") && source.includes("removeAttribute('data-builder-image-target')"), 'background-image hover targets must be marked for the pointer without persisting editor-only attributes');
assert.ok(source.includes("heading.style.cursor='text'") && source.includes("copy.style.cursor='text'") && source.includes("choose.style.cursor='pointer'"), 'structured sections must show text and image cursor affordances');
assert.ok(styles.includes('.builder-image-choose,.builder-image-choose img,.builder-image-placeholder{cursor:pointer!important}') && styles.includes('.builder-heading[contenteditable="true"],.builder-copy[contenteditable="true"]{cursor:text!important}'), 'builder controls must show a hand for images and a text caret for editable text');

assert.ok(source.includes("frame.loading='lazy'") && source.includes("frame.style.height='220px'"), 'HTML section previews must load lazily while reserving stable layout space');
assert.ok(source.includes('htmlPreviewCleanups.forEach(cleanup=>cleanup())') && source.includes('resizeObserver?.disconnect()') && source.includes('mutationObserver?.disconnect()') && source.includes("video.removeAttribute('src')"), 'rerendering or removing HTML sections must disconnect observers and release preview video resources');
assert.ok(source.includes("canvas.querySelectorAll('video').forEach(video=>{video.pause();video.removeAttribute('src');") && source.includes("video.querySelectorAll('source').forEach(source=>source.remove());video.load();})"), 'rerendering structured sections must pause videos and release their media sources before replacing the DOM');
assert.ok(source.includes("querySelectorAll('[style*=\"background\" i],[class*=\"hero\" i],[class*=\"background\" i],[class*=\"image\" i],[class*=\"banner\" i]')"), 'visual editor must avoid computing styles for every DOM element when detecting background images');
assert.ok(source.includes("image.loading='lazy';image.decoding='async'"), 'structured section images must use lazy loading and asynchronous decoding');

assert.ok(source.includes('const scheduleSync=()=>') && source.includes('const flushSync=()=>') && source.includes('setTimeout(()=>{syncTimer=0;try{sync();}'), 'frequent text edits must batch JSON serialization and flush pending changes before form submission');
assert.ok(source.includes('section.heading=heading.textContent||\'\';scheduleSync()') && source.includes('section.body=copy.textContent||\'\';scheduleSync()') && source.includes('section.html=updated;scheduleSync()'), 'visual text edits must update the data model immediately but defer expensive JSON serialization');
assert.ok(source.includes('setTimeout(refreshCodePreview,320)') && source.includes("code.addEventListener('blur',refreshCodePreview)"), 'HTML code preview must not rebuild its iframe on every keystroke and must refresh on blur');
assert.ok(source.includes('if(resizeFrame)cancelAnimationFrame(resizeFrame);resizeFrame=requestAnimationFrame(') && source.includes('frame.style.height=height+\'px\';') && source.includes('mutationObserver.observe(doc.body,{subtree:true,childList:true,attributes:true,characterData:true})'), 'HTML preview resize work must be coalesced into one animation frame to avoid observer feedback loops and repeated height jumps');

assert.ok(createForm.includes('data-icon-picker-url') && editForm.includes('data-icon-picker-url'), 'create and edit forms must both configure the icon picker endpoint');
assert.ok(createForm.includes('data-cms-base') && editForm.includes('data-cms-base'), 'create and edit forms must both expose the CMS base path for local subdirectory and hosted installations');
const publicIndex = readFileSync('akampack/index.php', 'utf8');
const assetsSource = readFileSync('akampack/app/assets.php', 'utf8');
assert.ok(createForm.includes('data-theme-base="<?= cms_escape(cms_theme_base_url()) ?>"') && editForm.includes('data-theme-base="<?= cms_escape(cms_theme_base_url()) ?>"') && publicIndex.includes('$themeBase = cms_theme_base_url();') && assetsSource.includes('function cms_theme_base_url(): string') && !createForm.includes('</label>\\n<p class="builder-status"'), 'public pages and both builder forms must resolve the sibling theme path consistently');

assert.ok(createForm.includes('<details class="builder-structure"><summary>ساختار صفحه</summary>') && editForm.includes('<details class="builder-structure"><summary>ساختار صفحه</summary>'), 'both content forms must expose the same compact collapsible vertical section navigator');
assert.ok(source.includes("const summary=structure?.querySelector('summary')") && source.includes("summary.textContent='ساختار صفحه · '+data.sections.length") && source.includes("outline.append(el('li','builder-outline-empty'"), 'section navigator must show a live section count and an empty state');
assert.ok(source.includes("if(structure)structure.hidden=code") && styles.includes('.builder-structure[open] .builder-outline{display:grid!important'), 'section navigator must stay out of code mode and display as a vertical list when opened');
assert.ok(styles.includes('.builder-mode-switch button[aria-pressed="true"]') && styles.includes('.builder-section-tools{gap:5px;padding:5px;border:1px solid'), 'builder mode and section controls must use a consistent polished control system');

assert.ok(createForm.includes('builder.css?v=builder-media-final-20261220') && editForm.includes('builder.css?v=builder-media-final-20261220') && createForm.includes('builder.js?v=builder-media-final-20261220') && editForm.includes('builder.js?v=builder-media-final-20261220'), 'both forms must load the final builder JavaScript and CSS assets without stale browser cache');

assert.ok(editForm.includes('body class="<?= $item[\'content_type\'] === \'page\' ? \'page-editor\'') && contentStyles.includes(':is(.page-editor,.article-editor) main{width:100%;max-width:none;margin:0;padding:0}'), 'page editing must use a full-width, borderless surface rather than the standard admin content frame');
assert.ok(createForm.includes('data-featured-image') && createForm.includes('data-featured-image-choose') && createForm.includes('data-featured-image-remove'), 'new content form must expose featured image selection and removal controls');
assert.ok(editForm.includes('data-featured-image') && editForm.includes('data-featured-image-choose') && editForm.includes('data-featured-image-remove'), 'existing content form must expose featured image selection and removal controls');
assert.ok(source.includes("options.mimeType") && source.includes("params.set('mime_type',activeMimeType)") && source.includes("item.media_url"), 'media picker must enforce image/video filters and retain a canonical internal URL for featured images');
assert.ok(source.includes('chooseVideoForSection') && source.includes('chooseVideoPosterForSection') && source.includes('removeVideoPosterForSection') && source.includes('removeVideoForSection'), 'standard sections must support selecting/replacing/removing video and selecting/replacing/removing its poster independently');
assert.ok(source.includes("video.src=validImage(section.video_url)||'';video.poster=validImage(section.video_poster)||'';video.controls=true;video.preload='metadata';video.playsInline=true;") && source.includes("video.addEventListener('error'"), 'section video preview must use the selected poster, native controls, inline playback, metadata preload and an actionable decode error');
assert.ok(source.includes("if(!item?.mime_type?.startsWith('video/'))") && source.includes("if(!item?.mime_type?.startsWith('image/'))") && source.includes("data.sections[i].video_poster=poster"), 'video and poster callbacks must independently reject mismatched MIME types and preserve the selected poster');
assert.ok(source.includes("el('button','builder-media-action',section.video_url?'تعویض ویدئو':'انتخاب ویدئو')") && source.includes("el('button','builder-media-action',section.video_poster?'تعویض کاور':'انتخاب کاور')") && source.includes("el('button','builder-media-action is-danger','حذف ویدئو')") && source.includes("el('button','builder-media-action is-danger','حذف کاور')"), 'standard media controls must expose accessible select, replace and remove actions for both video and poster');
assert.ok(adminSource.includes('function cms_content_admin_validate_section_media(PDO $pdo, array $document): void') && adminSource.includes("'video_url' => ['video/mp4', 'video/webm']") && adminSource.includes("'video_poster' => ['image/jpeg', 'image/png', 'image/webp']") && adminSource.includes('SELECT mime_type FROM media_items WHERE stored_name = :stored_name LIMIT 1'), 'server must verify local section media against registered media records and strict video/poster MIME allowlists');
assert.ok(createForm.includes('cms_content_admin_validate_section_media($pdo, $document)') && editForm.includes('cms_content_admin_validate_section_media($pdo, $document)'), 'both create and edit requests must run server-side video and poster MIME validation before saving');
assert.ok(readFileSync('akampack/app/content_renderer.php', 'utf8').includes('controls playsinline preload="metadata"') && readFileSync('akampack/app/content_renderer.php', 'utf8').includes("$html .= ' poster=\"' . cms_content_render_escape($poster) . '\"';"), 'public video rendering must preserve controls, inline playback, metadata preload and escaped poster URL');

assert.ok(source.includes("data.sections[i].image_url=image;data.sections[i].image_alt=typeof item.alt_text==='string'?item.alt_text.slice(0,500):'';") && source.includes("data.sections[i].video_url='';data.sections[i].video_poster='';"), 'replacing a section video with an image must clear the old video and poster metadata');
assert.ok(source.includes('const htmlPreviewCleanups=new Set();') && source.includes('htmlPreviewCleanups.forEach(cleanup=>cleanup());htmlPreviewCleanups.clear();') && source.includes("canvas.querySelectorAll('video').forEach(video=>{video.pause();video.removeAttribute('src');video.querySelectorAll('source').forEach(source=>source.remove());video.load();});"), 'rerendering or removing a section must pause its video previews and release their media sources');
assert.ok(source.includes("previewDoc.querySelectorAll('video').forEach(video=>{video.pause();video.removeAttribute('src');video.querySelectorAll('source').forEach(source=>source.remove());video.load();});") && source.includes('resizeObserver?.disconnect();mutationObserver?.disconnect();'), 'disposing HTML preview sections must stop nested videos and disconnect observers');
assert.ok(source.includes('if(codePreviewTimer){clearTimeout(codePreviewTimer);codePreviewTimer=0;}'), 'disposing an HTML preview must cancel its pending debounced iframe refresh timer');
assert.ok(source.includes('backgroundTargetSelect') && source.includes('backgroundCandidates') && source.includes('selectedBackgroundTarget'), 'HTML background picker must expose exact section targeting in the preview');
assert.ok(source.includes("allowedElements=new Set(['svg','g','path','circle','rect','line','polyline','polygon','ellipse','defs','lineargradient','radialgradient','stop','clippath','mask','symbol','use','title','desc'])") && source.includes('allowedAttributes=new Set(') && source.includes('svgNodes.length>500') && source.includes('depth>20'), 'inline SVG replacement must enforce element/attribute allowlists and bounded complexity');
assert.ok(!source.includes('draggedSectionIndex') && source.includes("'stroke-dasharray','stroke-dashoffset'"), 'unused drag state must be removed and common SVG stroke attributes retained by the allowlist');
assert.ok(source.includes('const replacement=activeDocument.importNode(source,true);') && source.includes("for(const attr of ['class','width','height','role','aria-label','aria-hidden','focusable'])") && !source.includes("for(const attr of ['class','style','width','height','role','aria-label','aria-hidden','focusable'])") && source.includes("if(!replacement.hasAttribute('width'))replacement.setAttribute('width','24')") && source.includes('activeTarget.replaceWith(replacement)'), 'replacing an inline icon must retain sanitized SVG semantics and safe presentation/accessibility attributes without copying untrusted inline style');
assert.ok(source.includes("!/^#[A-Za-z_][\\w:.-]*$/.test(value)") && source.includes("!localReference"), 'inline SVG replacement must reject external references while permitting only local fragment links');
assert.ok(styles.includes('.builder-background-target{') && styles.includes('.builder-media-actions{') && styles.includes('.builder-media-action:focus-visible'), 'video, poster and background target controls must have visible keyboard-accessible styling');
assert.ok(source.includes('backgroundTargetSelect') && source.includes('backgroundCandidates') && source.includes('selectedBackgroundTarget'), 'HTML background picker must expose exact section targeting in the preview');
assert.ok(styles.includes('.builder-background-target{') && styles.includes('.builder-media-actions{') && styles.includes('.builder-media-action:focus-visible'), 'video, poster and background target controls must have visible keyboard-accessible styling');
assert.ok(source.includes("{mimeType:'video',allowMultiple:false}") && source.includes("{mimeType:'image',allowMultiple:false}"), 'video and poster pickers must enforce the corresponding MIME filters');
assert.ok(source.includes("if(sourceInvalid)throw new Error('ساختار JSON نامعتبر است؛ ابتدا خطا را اصلاح کنید.')") && source.includes('source.value!==lastSyncedValue'), 'submit must reject invalid builder state and preserve unsynchronized manual JSON edits');
assert.ok(source.includes("source.addEventListener('change',()=>{try{") && source.includes('data=normalize(JSON.parse(source.value));sourceInvalid=false;') && source.includes("catch(error){sourceInvalid=true;status.textContent=error instanceof Error?error.message"), 'manual JSON edits must update the shared model when valid and preserve the invalid raw source while blocking visual save');
assert.ok(source.includes('data.sections=parsePageSections(htmlEditor.value);') && source.includes('catch(error){\n  canvas.hidden=true;outline.hidden=true;htmlEditor.closest') && source.includes("codeMode?.setAttribute('aria-pressed','true')"), 'invalid HTML-to-visual conversion must retain the raw HTML editor and keep code mode active instead of replacing it with empty content');
assert.ok(source.includes("window.addEventListener('beforeunload'") && source.includes("syncTimer||sourceInvalid||source.value!==initialSavedValue"), 'leaving the editor with unsaved or invalid changes must trigger the browser confirmation');
assert.ok(source.includes('if(formSubmitting){event.preventDefault();return;}') && source.includes("if(event.submitter?.formTarget!=='_blank')formSubmitting=true;"), 'duplicate save submissions must be blocked without marking a new-tab preview as a save');
assert.ok(source.includes("const flushSync=()=>{if(syncTimer){clearTimeout(syncTimer);syncTimer=0;}sync();};") && source.includes("if(syncTimer||sourceInvalid||source.value!==initialSavedValue)"), 'submitting or leaving the editor must flush/cancel pending debounce work and warn while unsaved data remains');
assert.ok(source.includes("source.value=serialized;lastSyncedValue=serialized;syncFailed=false;") && source.includes("catch(error){syncFailed=true;status.classList.add('is-error');"), 'a failed delayed serialization must remain retryable and only a successful serialization may clear its failure flag');
assert.ok(source.includes("if(source.value!==lastSyncedValue){try{data=normalize(JSON.parse(source.value));sourceInvalid=false;}catch(error){sourceInvalid=true;throw error;}}") && source.includes("flushSync();") && source.includes("data=normalize(JSON.parse(source.value));sourceInvalid=false;status.classList.remove('is-error');sync();"), 'save must parse manual JSON, flush the shared model, validate the final serialized source and refuse malformed data before submission');
assert.ok(editForm.includes("$sourceText = $_POST['source_json'];") && editForm.includes("value=\"<?= cms_escape($expectedHash) ?>\"") && editForm.includes("cms_content_repository_update($pdo, (int) $actor['id'], $id, $postedHash") && editForm.includes("catch (JsonException|InvalidArgumentException $exception)"), 'edit validation errors must preserve submitted JSON and the expected version hash while repository updates remain optimistic-lock protected');
assert.ok(createForm.includes("$sourceText = $_POST['source_json'] ?? $sourceText;") && editForm.includes("$sourceText = $_POST['source_json'];") && createForm.includes("<?= cms_escape($sourceText) ?>") && editForm.includes("<?= cms_escape($sourceText) ?>"), 'create and edit forms must re-render the submitted JSON after server-side validation or persistence errors instead of replacing it with defaults');
assert.ok(editForm.includes("$expectedHash = $postedHash;") && editForm.includes("صفحه را دوباره بارگذاری کنید."), 'edit form must retain the submitted concurrency token on validation errors and explicitly instruct a reload when a newer version may exist');
assert.ok(editForm.includes("error_log('CMS content validation rejected update: ' . get_class($exception) . ': ' . $exception->getMessage());"), 'edit validation failures must record the precise exception class and safe validation reason in the PHP error log instead of hiding the cause');

assert.ok(source.includes('let sourceInvalid=false,syncFailed=false;') && source.includes('lastSyncedValue=serialized;syncFailed=false;') && source.includes('syncFailed=true;'), 'a recovered successful sync must clear only the size/sync failure state');
assert.ok(source.includes('catch(error){sourceInvalid=true;throw error;}') && !source.includes('event.preventDefault();sourceInvalid=true;status.classList.add'), 'a failed size sync must not permanently mark valid JSON as malformed and block later retries');
const mediaPicker = readFileSync('akampack/admin/media-picker.php', 'utf8');
assert.ok(mediaPicker.includes("['page', 'mime_type', 'search']") && mediaPicker.includes("$filters = ['search' => $searchInput, 'mime_type' =>"), 'media picker endpoint must validate and apply server-side filename/alt search alongside MIME filters');
assert.ok(source.includes("params.set('search',activeSearch)") && source.includes("utf8Bytes(activeSearch)>200") && source.includes("searchTimer=setTimeout(()=>{searchTimer=0;load(1);},250)"), 'media picker search must debounce requests, enforce UTF-8 byte limits and restart from page one');
assert.ok(source.includes("card.classList.add('is-unavailable')") && source.includes("if(card.classList.contains('is-unavailable'))return"), 'media picker must prevent selecting records whose underlying file cannot be loaded');
assert.ok(source.includes("builder-media-missing") && source.includes("فایل ویدئو در دسترس نیست") && source.includes("فایل تصویر در دسترس نیست"), 'structured media previews must explain missing image/video files and leave replacement controls available');
assert.ok(source.includes("video.addEventListener('error',()=>{if(!imageWrap.querySelector('.builder-media-missing'))imageWrap.prepend(el('p','builder-media-missing','فایل ویدئو در دسترس نیست؛ آن را تعویض کن.'));});") && source.includes("mediaActions.append(posterButton,imageButton,removeVideo);"), 'a failed video preview must show a missing-file message while keeping poster, replace, image-conversion and remove actions available');
assert.ok(source.includes('featured_image:featuredImage') && source.includes('data.featured_image={id:item.id,url:item.media_url,alt_text:') && source.includes('data.featured_image=null'), 'featured image metadata must be validated, serialized with the page source and removable');
assert.ok(source.includes("تصویر شاخص در دسترس نیست؛ آن را تعویض کنید.") && source.includes("فایل تصویر در دسترس نیست؛ برای جایگزینی کلیک کن.") && source.includes("فایل ویدئو در دسترس نیست؛ آن را تعویض کن."), 'missing featured and section media must show actionable fallback messages instead of silently blank previews');
const captionDeclaration = source.indexOf("const caption=Object.prototype.hasOwnProperty.call(s,'image_caption')");
const mediaContract = source.indexOf("if(!['hero','image_text'].includes(s.type)&&(image||video||poster||caption))");
assert.ok(captionDeclaration !== -1 && mediaContract !== -1 && captionDeclaration < mediaContract, 'section normalization must initialize the optional caption before validating media fields to avoid a temporal-dead-zone runtime error');
assert.ok(editForm.includes("$item['content_type'] === 'article' ? cms_content_admin_tehran_datetime_input") && editForm.includes("if ($item['content_type'] === 'article')"), 'page editor must not render or require article publication date controls');

assert.ok(createForm.includes('builder.css?v=builder-media-final-20261220') && editForm.includes('builder.css?v=builder-media-final-20261220') && createForm.includes('builder.js?v=builder-media-final-20261220') && editForm.includes('builder.js?v=builder-media-final-20261220'), 'both builder forms must load the latest builder JavaScript and CSS assets without stale browser cache');
assert.ok(editForm.includes('content.css?v=page-editor-featured-1'), 'page editor must retain its layout stylesheet cache version');
assert.ok(adminSource.includes("array_diff(array_keys($featured), ['id', 'url', 'alt_text'])") && adminSource.includes("$featured['url'] !== $expectedUrl"), 'server-side source validation must bind featured image URLs to their internal media identifier');

const contentRenderer = readFileSync('akampack/app/content_renderer.php', 'utf8');
assert.ok(source.includes("root.querySelector('[data-import-home]')") && source.includes("manifest.sections.length!==10") && source.includes("new Set(entries.map(entry=>entry?.id)).size!==10") && source.includes("utf8Bytes(homeHtml)>maxSourceBytes") && source.includes("template_assets:'akampack-home'"), 'builder must import exactly the bounded, unique manifest-backed ten Home sections');
assert.ok(source.includes("allowedStyles=new Set(['typography.css','site.css','rtl.css'])") && source.includes("cmsBase+'/assets/'+filename") && source.includes("selectedSections[selectedSections.length-1].append(lightbox[0].cloneNode(true))"), 'Home import must rewrite only approved stylesheets and preserve the certificate lightbox');
assert.ok(createForm.includes('data-import-home') && createForm.includes('data-cms-version='), 'new page form must expose the Home import action and CMS asset version');
assert.ok(adminSource.includes("!in_array($document['template_assets'], [null, 'akampack-home'], true)"), 'server must reject unapproved template asset profiles');
assert.ok(contentRenderer.includes("$templateAssets === 'akampack-home'") && contentRenderer.includes("cms_asset_url('/assets/site.js')"), 'renderer must load only the fixed first-party Home interaction script');
assert.ok(contentRenderer.includes("A video poster requires a video URL.") && contentRenderer.includes("Section media is only supported by hero and image-text sections."), 'renderer must reject orphan video posters and media fields on unsupported section types');
assert.ok(contentRenderer.includes("A section cannot contain both image and video media.") && adminSource.includes("A section cannot contain both image and video media."), 'admin decoder and renderer must reject image/video combinations where the renderer would silently ignore one media field');
assert.ok(adminSource.includes("$hasPoster && !$hasVideo") && adminSource.includes("Section media is only supported by hero and image-text sections."), 'admin decoder must enforce the same media contract before saving drafts');
assert.ok(publicIndex.includes("media-src 'self' https:;"), 'public CSP must permit same-origin and HTTPS media playback');
const previewSource = readFileSync('akampack/admin/content-preview.php', 'utf8');
const authSource = readFileSync('akampack/app/auth.php', 'utf8');
assert.ok(previewSource.includes("media-src 'self' https:;") && authSource.includes("media-src 'self' https:;"), 'admin and content preview CSP policies must allow validated video sources');
assert.ok(previewSource.includes("header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0')") && previewSource.includes("header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet')") && previewSource.includes("cms_require_permission('content.manage')") && previewSource.includes("header('Vary: Cookie')"), 'private content previews must be permission-gated, uncacheable, vary by session and excluded from crawler indexing');
