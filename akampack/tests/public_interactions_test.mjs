import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const read = path => readFileSync(new URL(path, import.meta.url), 'utf8');
const files = {
  global: read('../assets/script.js'),
  page: read('../assets/page.js'),
  public: read('../assets/public.js'),
  chatbot: read('../modules/chatbot/script.js'),
  index: read('../index.php'),
  home: read('../../theme/home.html'),
  frontend: read('../modules/chatbot/frontend.php'),
  endpoint: read('../modules/chatbot/public.php'),
  chatbotCss: read('../modules/chatbot/style.css'),
  moduleAccess: read('../modules/chatbot/.htaccess'),
  renderer: read('../app/content_renderer.php')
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
assert.match(files.page.trimEnd(), /\}\)\(\);\s*\}\)\(\);$/);
assert.ok(files.index.indexOf('/assets/script.js') < files.index.indexOf('/assets/page.js'));
assert.ok(files.index.indexOf('/assets/page.js') < files.index.indexOf('/assets/public.js'));
assert.match(files.index, /global-isolated-4/);
assert.match(files.index, /page-isolated-10/);
assert.match(files.index, /public-isolated-2/);

assert.match(files.page, /Build the certificate viewer when page content contains images but no modal shell/);
assert.match(files.page, /\.cert-grid figure > button/);
assert.match(files.page, /\.trophy-grid figure > button/);
assert.match(files.page, /\.video-play/);
assert.match(files.page, /\.events-list article \\[data-video-src\\]/);
assert.match(files.page, /eventVideoSourceTriggers/);
assert.match(files.renderer, /\$name === 'data-video-src'/);
assert.match(files.renderer, /cms_content_render_image_url_is_valid\(\$value\)/);
assert.match(files.home, /data-video-src="\.\.\/eraee\/img\/final\.mp4"/);
assert.match(files.home, /data-video-src="\.\.\/eraee\/img\/shahrivar-1403\.mp4"/);
assert.match(files.home, /script\.js\?v=global-isolated-4/);
assert.match(files.home, /page\.js\?v=page-isolated-10/);
assert.match(files.page, /videoTriggers\[0\]\.dataset\.videoSrc/);
assert.match(files.page, /\[data-open\]/);
assert.match(files.page, /modalTarget\.startsWith\('\.'\)/);
assert.match(files.page, /pageBindDialogKeys/);
assert.match(files.page, /dialog\.setAttribute\('aria-hidden', 'false'\)/);
assert.match(files.page, /dialog\.setAttribute\('aria-hidden', 'true'\)/);
assert.match(files.page, /const focusable = \[\.\.\.dialog\.querySelectorAll/);

assert.match(files.chatbot, /launcher\.addEventListener\('click'/);
assert.match(files.chatbot, /close\.addEventListener\('click'/);
assert.match(files.chatbot, /DOMContentLoaded/);
assert.match(files.frontend, /\$endpoint \. '\?asset=icon&v=chat-icon-2'/);
assert.match(files.frontend, /blue-chat-7/);
assert.match(files.frontend, /aria-controls="kaveh-chat" aria-expanded="false"/);
assert.match(files.chatbot, /launcher\.setAttribute\('aria-expanded', 'true'\)/);
assert.match(files.chatbot, /launcher\.setAttribute\('aria-expanded', 'false'\)/);
assert.match(files.endpoint, /readfile\(__DIR__ \. '\/img\/icon\.webp'\)/);
assert.match(files.chatbotCss, /#kaveh-chat-root #kaveh-chat-launcher\[hidden\]\{display:none!important\}/);
assert.match(files.moduleAccess, /FilesMatch/);
assert.match(files.moduleAccess, /public\\\.php/);
assert.match(files.moduleAccess, /Require all denied/);

console.log('Public interaction regression checks passed.');
