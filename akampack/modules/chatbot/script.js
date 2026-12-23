(() => {
  const initialize = () => {
    const root = document.getElementById('kaveh-chat-root');
    if (!root || root.dataset.chatInitialized === '1') return;
    const endpoint = root.dataset.endpoint || '';
    const launcher = root.querySelector('#kaveh-chat-launcher');
    const panel = root.querySelector('#kaveh-chat');
    const close = root.querySelector('#kaveh-chat-close');
    const body = root.querySelector('#kaveh-chat-body');
    const userForm = root.querySelector('#kaveh-chat-user');
    const form = root.querySelector('#kaveh-chat-form');
    const input = form?.querySelector('[name="question"]');
    if (!endpoint || !launcher || !panel || !close || !body || !userForm || !form || !input) return;
    root.dataset.chatInitialized = '1';
    const storage = 'kaveh_chat_history_v1', userKey = 'kaveh_chat_visitor_v1';
    const getStore = name => { try { return window[name]; } catch (_) { return null; } };
    const localStore = getStore('localStorage'), sessionStore = getStore('sessionStorage');
    const readStore = (store, key) => { try { return store ? store.getItem(key) : null; } catch (_) { return null; } };
    const writeStore = (store, key, value) => { try { if (store) store.setItem(key, value); return !!store; } catch (_) { return false; } };
    const removeStore = (store, key) => { try { if (store) store.removeItem(key); } catch (_) {} };
    let sessionId = readStore(sessionStore, 'kaveh_chat_session') || '', visitor = null, messages = [];
    fetch(endpoint + '?asset=version', {credentials:'same-origin'}).then(r => {
      if (!r.ok) throw new Error('version'); return r.json();
    }).then(data => {
      if (!localStore) return;
      const current = String(data.version || '1'), previous = readStore(localStore, 'kaveh_chat_version');
      if (previous !== current) {
        removeStore(localStore, storage); removeStore(localStore, userKey);
        removeStore(sessionStore, 'kaveh_chat_session'); sessionId = '';
        writeStore(localStore, 'kaveh_chat_version', current); messages = []; visitor = null;
        body.replaceChildren(); userForm.hidden = false; userForm.reset();
      }
    }).catch(() => {});
    try {
      const storedVisitor = JSON.parse(readStore(localStore, userKey) || 'null');
      if (storedVisitor && typeof storedVisitor === 'object' && !Array.isArray(storedVisitor)
        && typeof storedVisitor.name === 'string' && typeof storedVisitor.phone === 'string') {
        const name = storedVisitor.name.trim().slice(0, 100);
        const phone = storedVisitor.phone.trim().slice(0, 30);
        if (name && phone) visitor = {name, phone};
      }
    } catch (_) {}
    try {
      const storedMessages = JSON.parse(readStore(localStore, storage) || '[]');
      if (Array.isArray(storedMessages)) {
        messages = storedMessages
          .filter(message => message && typeof message === 'object' && !Array.isArray(message) && typeof message.text === 'string')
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
    const typeMessage = (text, speed = 16) => new Promise(resolve => {
      const value = String(text || ''), item = document.createElement('div');
      item.className = 'kaveh-chat-message bot'; body.appendChild(item);
      let index = 0;
      const step = () => {
        item.textContent = value.slice(0, index); body.scrollTop = body.scrollHeight; index++;
        if (index <= value.length) window.setTimeout(step, speed);
        else {
          messages.push({type:'bot', text:value}); messages = messages.slice(-80);
          writeStore(localStore, storage, JSON.stringify(messages)); resolve();
        }
      };
      step();
    });
    if (visitor) {
      userForm.hidden = true;
      userForm.elements.name.value = visitor.name || '';
      userForm.elements.phone.value = visitor.phone || '';
    }
    const openChat = () => {
      panel.classList.remove('closed'); panel.setAttribute('aria-hidden', 'false');
      launcher.setAttribute('aria-expanded', 'true'); launcher.hidden = true; window.setTimeout(() => (visitor ? input : userForm.elements.name).focus(), 100);
    };
    const closeChat = () => {
      panel.classList.add('closed'); panel.setAttribute('aria-hidden', 'true');
      launcher.hidden = false; launcher.setAttribute('aria-expanded', 'false'); launcher.focus();
    };
    panel.setAttribute('aria-hidden', 'true');
    launcher.addEventListener('click', event => { event.preventDefault(); openChat(); });
    close.addEventListener('click', event => { event.preventDefault(); closeChat(); });
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape' && !panel.classList.contains('closed')) closeChat();
    });
    userForm.addEventListener('submit', event => {
      event.preventDefault();
      visitor = {name:userForm.elements.name.value.trim(), phone:userForm.elements.phone.value.trim()};
      if (!visitor.name || !visitor.phone) return;
      writeStore(localStore, userKey, JSON.stringify(visitor)); userForm.hidden = true; input.focus();
    });
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const question = input.value.trim(); if (!question) return;
      if (!visitor) {
        userForm.hidden = false; userForm.elements.name.focus();
        render('error', 'ابتدا نام و شماره تماس را وارد کنید.'); return;
      }
      input.value = ''; render('user', question);
      const send = form.querySelector('button'); if (send) send.disabled = true;
      try {
        const response = await fetch(endpoint, {
          method:'POST', credentials:'same-origin',
          headers:{'Content-Type':'application/json'},
          body:JSON.stringify({...visitor, question, session_id:sessionId})
        });
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || 'خطا در دریافت پاسخ');
        sessionId = data.session_id || sessionId;
        if (sessionId) writeStore(sessionStore, 'kaveh_chat_session', sessionId);
        await typeMessage(data.reply || 'پاسخی دریافت نشد.');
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