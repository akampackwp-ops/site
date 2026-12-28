import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const read = path => readFileSync(new URL(path, import.meta.url), 'utf8');
const files = {
  global: read('../assets/script.js'),
  page: read('../assets/page.js'),
  public: read('../assets/public.js'),
  publicCss: read('../assets/public.css'),
  chatbot: read('../modules/chatbot/script.js'),
  index: read('../index.php'),
  home: read('../../theme/home.html'),
  frontend: read('../modules/chatbot/frontend.php'),
  endpoint: read('../modules/chatbot/public.php'),
  chatbotCss: read('../modules/chatbot/style.css'),
  pageCss: read('../assets/page.css'),
  moduleAccess: read('../modules/chatbot/.htaccess'),
  modulesRootAccess: read('../modules/.htaccess'),
  renderer: read('../app/content_renderer.php')
};


const hasBalancedCssBlocks = source => {
  let depth = 0, quote = '', comment = false, escaped = false;
  for (let i = 0; i < source.length; i++) {
    const char = source[i], next = source[i + 1];
    if (comment) {
      if (char === '*' && next === '/') { comment = false; i++; }
      continue;
    }
    if (quote) {
      if (escaped) escaped = false;
      else if (char === '\\') escaped = true;
      else if (char === quote) quote = '';
      continue;
    }
    if (char === '/' && next === '*') { comment = true; i++; continue; }
    if (char === '"' || char === "'") { quote = char; continue; }
    if (char === '{') depth++;
    else if (char === '}' && --depth < 0) return false;
  }
  return depth === 0 && !quote && !comment;
};

for (const [name, source] of Object.entries({
  global: files.global,
  page: files.page,
  public: files.public,
  chatbot: files.chatbot
})) {
  assert.doesNotThrow(() => new vm.Script(source), name + ' JavaScript syntax');
}

assert.match(files.global, /^\s*\(\(\) => \{/);
assert.match(files.page, /^\s*\(\(\) => \{/);
assert.match(files.public, /^\s*\(\(\) => \{/);
assert.match(files.public, /document\.querySelectorAll\('form\.contact-form'\)/);
assert.match(files.public, /form\.action = publicAssetUrl/);
assert.match(files.public, /form\.noValidate = true/);
assert.match(files.public, /setCustomValidity\(localizedMessage\(field\)\)/);
assert.match(files.public, /if \\(language === 'en' && document\\.body\\)/, 'English pages must normalize Persian and Arabic-Indic digits to Latin in text nodes');
assert.match(files.public, /MutationObserver/, 'digit normalization must also cover text inserted after initial page load');
assert.match(files.public, /digitMap/, 'English digit normalization maps both Persian and Arabic-Indic glyphs');
assert.match(files.public, /data-no-digit-normalize/, 'digit normalization can be explicitly excluded from technical text');
assert.match(files.public, /MutationObserver/, 'digit normalization must also cover text inserted after initial page load');
assert.match(files.page.trimEnd(), /\}\)\(\);\s*document\.documentElement\.dataset\.pageInteractionsReady = '1';\s*\}\)\(\);$/);
assert.ok(files.index.indexOf('/assets/script.js') < files.index.indexOf('/assets/page.js'));
assert.ok(files.index.indexOf('/assets/page.js') < files.index.indexOf('/assets/public.js'));
assert.match(files.index, /portrait-slider-fix-1-20261228/);
assert.match(files.index, /profile-video-popup-slider-sync-2-20261228/);
assert.match(files.index, /contact-form-handler-locale-digits-3-20261228/);

assert.match(files.page, /template\.innerHTML =/);
assert.match(files.page, /certificate-lightbox/);
assert.match(files.page, /!lightbox\.querySelector\('\.lightbox-body img'\)/);
assert.match(files.page, /!videoLightbox\.querySelector\('video'\)/);
assert.match(files.page, /!eventVideoPopup\.querySelector\('\.video-list video'\)/);
assert.match(files.global, /try \{ targetName = decodeURIComponent\(targetName\); \} catch/);
assert.match(files.page, /\.cert-grid figure > button/);
assert.match(files.page, /event\.preventDefault\(\);\s+openLightbox\(index\)/);
assert.match(files.page, /\.trophy-grid figure > button/);
assert.match(files.page, /\.video-play/);
assert.match(files.page, /\.events-list article \[data-video-src\], \.events-list \[data-video-index\]\[data-video-src\]/);
assert.match(files.page, /currentVideos\.length !== eventVideoSourceTriggers\.length/);
assert.match(files.page, /source\.src = trigger\.dataset\.videoSrc/);
assert.match(files.page, /eventVideoSourceTriggers/);
assert.match(files.renderer, /\$name === 'data-video-src'/);
assert.match(files.renderer, /cms_content_render_image_url_is_valid\(\$value\)/);
assert.match(files.home, /data-video-src="\/eraee\/img\/final\.mp4"/);
assert.match(files.home, /data-video-src="\/eraee\/img\/shahrivar-1403\.mp4"/);
assert.match(files.home, /script\.js\?v=portrait-slider-fix-1/);
assert.match(files.home, /page\.js\?v=page-isolated-18/);
assert.match(files.page, /videoTriggers\[0\]\.dataset\.videoSrc/);
assert.match(files.page, /\[data-open\]/);
assert.match(files.page, /modalTarget\.startsWith\('\.'\)/);
assert.match(files.page, /pageBindDialogKeys/);
assert.match(files.page, /runPageFeature\('reveal'/);
assert.match(files.page, /runPageFeature\('certificate-lightbox'/);
assert.match(files.page, /runPageFeature\('about-video'/);
assert.match(files.page, /runPageFeature\('exhibition-video'/);
assert.match(files.page, /element-library failed/);
assert.match(files.page, /dataset\.pageInteractionsReady = '1'/);
assert.match(files.page, /\.video-lightbox, \.lightbox:not\(\.video-popup\)/);
assert.match(files.page, /dialog\.setAttribute\('aria-hidden', 'false'\)/);
assert.match(files.page, /dialog\.setAttribute\('aria-hidden', 'true'\)/);
assert.match(files.page, /const focusable = \[\.\.\.dialog\.querySelectorAll/);

assert.match(files.chatbot, /launcher\.addEventListener\('click'/);
assert.match(files.chatbot, /close\.addEventListener\('click'/);
assert.match(files.chatbot, /DOMContentLoaded/);
assert.match(files.chatbot, /window\.setTimeout\(\(\) =>/);
assert.match(files.chatbot, /focusTarget\?\.focus/);
assert.match(files.chatbot, /storedMessages\s*\.filter\(message => message && typeof message === 'object'/);
assert.match(files.chatbot, /const input = form\?\.querySelector\('\[name="question"\]'\)/);
assert.match(files.chatbot, /!endpoint \|\| !launcher \|\| !panel \|\| !close \|\| !body \|\| !form \|\| !input/);
assert.match(files.frontend, /\$widgetVersion = 'blue-chat-19-video-pause1';/);
assert.match(files.frontend, /\$styleUrl = htmlspecialchars\(\$endpointPath \. '\?asset=css&v=' \. rawurlencode\(\$widgetVersion\)/);
assert.match(files.frontend, /\$headPosition = stripos\(\$html, '<\/head>'\)/);
assert.match(files.frontend, /\$html = substr\(\$html, 0, \$headPosition\) \. \$styleLink/);
assert.match(files.frontend, /'<link rel="stylesheet" href="' \. \$styleUrl \. '">'/);
assert.doesNotMatch(files.frontend, /file_get_contents\(__DIR__ \. '\/style\.css'\)/);
assert.match(files.frontend, /\$iconUrl = htmlspecialchars\(\$endpointPath \. '\?asset=icon-video&v=chat-video-1'/);
assert.match(files.frontend, /blue-chat-19-video-pause1/);
assert.match(files.frontend, /aria-controls="kaveh-chat" aria-expanded="false"/);
assert.match(files.frontend, /role="dialog" aria-modal="false"/);
assert.match(files.frontend, /name="question" maxlength="3000"[^>]*aria-label="پیام خود را بنویسید"/);
assert.match(files.chatbot, /launcher\.setAttribute\('aria-expanded', 'true'\)/);
assert.match(files.chatbot, /launcher\.setAttribute\('aria-expanded', 'false'\)/);
assert.ok(files.endpoint.indexOf("Public, fixed-name assets") < files.endpoint.indexOf("app/bootstrap.php"));
assert.match(files.endpoint, /Content-Length/);
assert.match(files.endpoint, /is_readable\(\$assetPath\)/);
assert.match(files.endpoint, /'icon' => \[__DIR__ \. '\/img\/icon\.webp', 'image\/webp', 86400\]/);
assert.match(files.endpoint, /file_get_contents\(\$assetPath\)/);
assert.match(files.endpoint, /echo \$assetContents/);
assert.match(files.chatbotCss, /#kaveh-chat-launcher\[hidden\],#kaveh-chat-user\[hidden\]\{display:none!important\}/);
assert.match(files.global, /dataset\.portraitSliderInitialized === '1'/);
assert.doesNotMatch(files.global, /dataset\.portraitSliderReady === '1'/);
assert.match(files.global, /:scope > \.portrait:not\(\[aria-hidden="true"\]\)/);
assert.match(files.global, /track\.replaceChildren\(\.\.\.originals\)/);
assert.ok(files.pageCss.includes('.hero.hero-portraits[data-section-id="section-09"]'));
assert.match(files.pageCss, /padding:clamp\(\d+px,calc\(10vh \+ \d+px\),\d+px\) 0 \d+px;/, 'portrait hero keeps responsive desktop spacing on both vertical sides');
assert.ok(files.pageCss.includes('--portrait-gap:16px;'), 'portrait slides must use a 16px gap');
assert.equal(hasBalancedCssBlocks(files.pageCss), true);
assert.equal(hasBalancedCssBlocks(files.publicCss), true);
assert.equal(hasBalancedCssBlocks(files.chatbotCss), true);
assert.match(files.chatbotCss, /@media\(max-width:600px\)/);
assert.match(files.pageCss, /\.certificate-lightbox,\.video-popup\{padding:60px 16px\}/);
assert.match(files.index, /hem2-actions/);
assert.match(files.index, /hem2-language-option/);
assert.match(files.public, /hem2-language-option/);
assert.match(files.public, /details\\.hem2-language\\[open\\]/);
assert.match(files.public, /menu\\.contains\\(event\\.target\\)/);
assert.match(files.public, /menu\\.open = false/);
assert.ok(files.publicCss.includes('.public-nav>.public-language-switcher')
  && files.publicCss.includes('.public-header>.public-language-switcher'),
  'language switcher has styled primary-navigation and no-menu header layouts');
assert.ok(files.moduleAccess.includes('<Files "public.php">') && files.moduleAccess.includes('Require all granted'));
assert.match(files.modulesRootAccess, /Require all denied/);
assert.match(files.moduleAccess, /FilesMatch/);
assert.ok(files.moduleAccess.includes('public\\.php'));
assert.match(files.moduleAccess, /Require all denied/);

console.log('Public interaction regression checks passed.');
