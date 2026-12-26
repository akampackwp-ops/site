(() => {
  const initialize = () => {
    const root = document.getElementById('kaveh-chat-root');
    if (!root || root.dataset.chatInitialized === '1') return;
    const endpoint = root.dataset.endpoint || '';
    const launcher = root.querySelector('#kaveh-chat-launcher');
    const panel = root.querySelector('#kaveh-chat');
    const close = root.querySelector('#kaveh-chat-close');
    const body = root.querySelector('#kaveh-chat-body');
    const form = root.querySelector('#kaveh-chat-form');
    const input = form?.querySelector('[name="question"]');
    if (!endpoint || !launcher || !panel || !close || !body || !form || !input) return;
    root.dataset.chatInitialized = '1';

    // Keep the launcher video on its first frame for three seconds before every play.
    const launcherVideo = launcher.querySelector('video');
    if (launcherVideo) {
      launcherVideo.removeAttribute('autoplay');
      launcherVideo.removeAttribute('loop');
      launcherVideo.muted = true;
      launcherVideo.playsInline = true;
      let launcherVideoTimer = 0;
      const pauseThenPlayLauncherVideo = () => {
        window.clearTimeout(launcherVideoTimer);
        launcherVideo.pause();
        try { launcherVideo.currentTime = 0; } catch (_) {}
        launcherVideoTimer = window.setTimeout(() => {
          const playback = launcherVideo.play();
          if (playback && typeof playback.catch === 'function') playback.catch(() => {});
        }, 3000);
      };
      launcherVideo.addEventListener('ended', pauseThenPlayLauncherVideo);
      if (launcherVideo.readyState >= 1) pauseThenPlayLauncherVideo();
      else launcherVideo.addEventListener('loadedmetadata', pauseThenPlayLauncherVideo, {once:true});
    }
    const storage = 'kaveh_chat_history_v1';
    const getStore = name => { try { return window[name]; } catch (_) { return null; } };
    const localStore = getStore('localStorage'), sessionStore = getStore('sessionStorage');
    const readStore = (store, key) => { try { return store ? store.getItem(key) : null; } catch (_) { return null; } };
    const writeStore = (store, key, value) => { try { if (store) store.setItem(key, value); return !!store; } catch (_) { return false; } };
    const removeStore = (store, key) => { try { if (store) store.removeItem(key); } catch (_) {} };
    const previous = readStore(localStore, 'kaveh_chat_version');
    const current = root.dataset.version || 'blue-chat-15';
    let sessionId = '';
    if (previous !== current) {
      removeStore(localStore, storage);
      removeStore(sessionStore, 'kaveh_chat_session');
      writeStore(localStore, 'kaveh_chat_version', current);
      sessionId = '';
    } else {
      sessionId = readStore(sessionStore, 'kaveh_chat_session') || '';
    }
    let messages = [];
    try {
      const storedMessages = JSON.parse(readStore(localStore, storage) || '[]');
      if (Array.isArray(storedMessages)) {
        messages = storedMessages
          .filter(message => message && typeof message === 'object' && !Array.isArray(message) && typeof message.text === 'string' && !message.text.includes('ابتدا نام و شماره تماس را وارد کنید'))
          .slice(-80)
          .map(message => ({type: message.type === 'user' ? 'user' : 'bot', text: message.text.slice(0, 6000)}));
      }
    } catch (_) {}
    const render = (type, text, save = true) => {
      const item = document.createElement('div'); item.className = 'kaveh-chat-message ' + type;
      item.textContent = String(text || ''); body.appendChild(item); body.scrollTop = body.scrollHeight;
      if (save) {
        messages.push({type, text:String(text || '')}); messages = messages.slice(-80);
        writeStore(localStore, storage, JSON.stringify(messages));
      }
    };
    messages.forEach(m => render(m.type === 'user' ? 'user' : 'bot', m.text, false));
    const openChat = () => {
      panel.classList.remove('closed'); panel.setAttribute('aria-hidden', 'false');
      launcher.setAttribute('aria-expanded', 'true');
      launcher.hidden = true;
      window.setTimeout(() => {
        const focusTarget = input;
        try { focusTarget?.focus({preventScroll:true}); } catch (_) { focusTarget?.focus(); }
      }, 50);
    };
    const closeChat = () => {
      panel.classList.add('closed'); panel.setAttribute('aria-hidden', 'true');
      launcher.hidden = false; launcher.setAttribute('aria-expanded', 'false'); launcher.focus();
    };
    panel.setAttribute('aria-hidden', 'true');
    document.addEventListener('click', event => {
      const trigger = event.target.closest('[data-chatbot-open]');
      if (!trigger) return;
      event.preventDefault();
      openChat();
    }, true);
    launcher.addEventListener('click', event => { event.preventDefault(); openChat(); });
    close.addEventListener('click', event => { event.preventDefault(); closeChat(); });
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape' && !panel.classList.contains('closed')) closeChat();
    });
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const question = input.value.trim(); if (!question) return;
      input.value = ''; render('user', question);
      const send = form.querySelector('button'); if (send) send.disabled = true;
      try {
        const response = await fetch(endpoint, {
          method:'POST', credentials:'same-origin',
          headers:{'Content-Type':'application/json'},
          body:JSON.stringify({question, session_id:sessionId})
        });
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || 'خطا در دریافت پاسخ');
        sessionId = data.session_id || sessionId;
        if (sessionId) writeStore(sessionStore, 'kaveh_chat_session', sessionId);
        render('bot', data.reply || 'پاسخی دریافت نشد.');
      } catch (error) {
        render('error', error.message || 'خطا در ارتباط با سرور');
      } finally {
        if (send) send.disabled = false; input.focus();
      }
    });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize, {once:true});
  else initialize();
})();