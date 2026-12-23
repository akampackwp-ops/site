(() => {
  const root = document.getElementById('kaveh-chat-root');
  if (!root) return;
  if (root.dataset.chatInitialized === '1') return;
  root.dataset.chatInitialized = '1';
  const endpoint = root.dataset.endpoint, launcher = document.getElementById('kaveh-chat-launcher');
  const panel = document.getElementById('kaveh-chat'), close = document.getElementById('kaveh-chat-close');
  const body = document.getElementById('kaveh-chat-body'), userForm = document.getElementById('kaveh-chat-user');
  const form = document.getElementById('kaveh-chat-form'), input = form.elements.question;
  const storage = 'kaveh_chat_history_v1', userKey = 'kaveh_chat_visitor_v1';
  const getStore = name => { try { return window[name]; } catch (_) { return null; } };
  const localStore = getStore('localStorage'), sessionStore = getStore('sessionStorage');
  const readStore = (store, key) => { try { return store ? store.getItem(key) : null; } catch (_) { return null; } };
  const writeStore = (store, key, value) => { try { if (store) store.setItem(key, value); return !!store; } catch (_) { return false; } };
  const removeStore = (store, key) => { try { if (store) store.removeItem(key); } catch (_) {} };
  let sessionId = readStore(sessionStore, 'kaveh_chat_session') || '', visitor = null, messages = [];
  fetch(endpoint + '?asset=version').then(r => r.json()).then(data => {
    if (!localStore) return;
    const current = String(data.version || '1'), previous = readStore(localStore, 'kaveh_chat_version');
    if (previous !== current) { removeStore(localStore, storage); removeStore(localStore, userKey); removeStore(sessionStore, 'kaveh_chat_session'); sessionId = ''; writeStore(localStore, 'kaveh_chat_version', current); messages = []; visitor = null; body.replaceChildren(); userForm.hidden = false; userForm.reset(); }
  }).catch(() => {});
  try { visitor = JSON.parse(readStore(localStore, userKey) || 'null'); } catch (_) {}
  try { messages = JSON.parse(readStore(localStore, storage) || '[]'); } catch (_) {}
  if (!Array.isArray(messages)) messages = [];
  const render = (type, text, save = true) => {
    const item = document.createElement('div'); item.className = 'kaveh-chat-message ' + type;
    item.textContent = String(text || ''); body.appendChild(item); body.scrollTop = body.scrollHeight;
    if (save) { messages.push({type, text:String(text || '')}); messages = messages.slice(-80); writeStore(localStore, storage, JSON.stringify(messages)); }
  };
  messages.forEach(m => render(m.type === 'user' ? 'user' : 'bot', m.text, false));
  const typeMessage = (text, speed = 20) => new Promise(resolve => {
    const value = String(text || '');
    const item = document.createElement('div');
    item.className = 'kaveh-chat-message bot';
    body.appendChild(item);
    let index = 0;
    const step = () => {
      item.textContent = value.slice(0, index);
      body.scrollTop = body.scrollHeight;
      index++;
      if (index <= value.length) window.setTimeout(step, speed);
      else {
        messages.push({type:'bot', text:value});
        messages = messages.slice(-80);
        writeStore(localStore, storage, JSON.stringify(messages));
        resolve();
      }
    };
    step();
  });
  if (visitor) { userForm.hidden = true; userForm.elements.name.value = visitor.name || ''; userForm.elements.phone.value = visitor.phone || ''; }
  const openChat = () => {
    panel.classList.remove('closed');
    launcher.hidden = true;
    panel.setAttribute('aria-hidden', 'false');
    window.setTimeout(() => input && input.focus(), 80);
  };
  const closeChat = () => {
    panel.classList.add('closed');
    launcher.hidden = false;
    panel.setAttribute('aria-hidden', 'true');
    launcher.focus();
  };
  panel.setAttribute('aria-hidden', 'true');
  launcher.addEventListener('click', openChat);
  close.addEventListener('click', closeChat);
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && !panel.classList.contains('closed')) closeChat();
  });
  userForm.addEventListener('submit', e => { e.preventDefault(); visitor = {name:userForm.elements.name.value.trim(), phone:userForm.elements.phone.value.trim()}; if (!visitor.name || !visitor.phone) return; writeStore(localStore, userKey, JSON.stringify(visitor)); userForm.hidden = true; input.focus(); });
  form.addEventListener('submit', async e => {
    e.preventDefault(); const question = input.value.trim(); if (!question) return;
    if (!visitor) { userForm.hidden = false; userForm.elements.name.focus(); render('error', 'ابتدا نام و شماره تماس را وارد کنید.'); return; }
    input.value = ''; render('user', question); const send = form.querySelector('button'); send.disabled = true;
    try {
      const response = await fetch(endpoint, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({...visitor, question, session_id:sessionId})});
      const data = await response.json(); if (!response.ok) throw new Error(data.error || 'خطا در دریافت پاسخ');
      sessionId = data.session_id || sessionId; if (sessionId) writeStore(sessionStore, 'kaveh_chat_session', sessionId);
      await typeMessage(data.reply || 'پاسخی دریافت نشد.');
    } catch (error) { render('error', error.message || 'خطا در ارتباط با سرور'); }
    finally { send.disabled = false; input.focus(); }
  });
})();
