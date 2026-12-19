(() => {
  if (window.__chatgptAutoContinue26) return;
  window.__chatgptAutoContinue26 = true;

  const DEFAULTS = {
    enabled: false,
    triggerPhrase: "درست شد",
    autoMessage: "ادامه بده",
    maxSends: 0,
    sentCount: 0
  };

  let S = { ...DEFAULTS };
  let busy = false;
  let contextStarting = false;
  let pendingWorker = false;
  let lastCandidate = "";
  let baseline = "";
  let timer = null;
  let lastUrl = location.href;
  let pendingRetryAfter = 0;

  const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
  const status = value => {
    try {
      chrome.storage.local.set({ status: value }, () => {
        // Read lastError to prevent an unchecked runtime error in callback mode.
        void chrome.runtime.lastError;
      });
    } catch (_) {
      // Status reporting must never interrupt the extension workflow.
    }
  };
  const norm = value => (value || "").replace(/\u00a0/g, " ").replace(/\s+/g, " ").trim();

  function assistantNodes() {
    const direct = [...document.querySelectorAll('[data-message-author-role="assistant"]')];
    if (direct.length) return direct;
    const result = [];
    document.querySelectorAll('button[aria-label="Read aloud"]').forEach(button => {
      const node = button.closest('.group.flex.flex-col');
      if (node && !result.includes(node)) result.push(node);
    });
    return result;
  }

  function replyText(node) {
    if (!node) return "";
    const copy = node.cloneNode(true);
    copy.querySelectorAll('button,[role="toolbar"],svg').forEach(el => el.remove());
    return norm(copy.innerText || copy.textContent || "");
  }

  function latestReply() {
    const nodes = assistantNodes();
    if (!nodes.length) return null;
    const node = nodes[nodes.length - 1];
    return { node, text: replyText(node) };
  }

  function isVisibleElement(el) {
    if (!el || !el.isConnected) return false;
    const style = window.getComputedStyle(el);
    const rect = el.getBoundingClientRect();
    return style.display !== "none" && style.visibility !== "hidden"
      && rect.width > 0 && rect.height > 0;
  }

  function activeComposerForm() {
    const forms = [...document.querySelectorAll('form[data-chatgpt-composer]')];
    return forms.find(form => {
      const candidate = form.querySelector(
        'div.ProseMirror[contenteditable="true"][data-composer-markdown][aria-label="Ask ChatGPT"]'
      );
      return isVisibleElement(form) && isVisibleElement(candidate)
        && !candidate.closest('[aria-hidden="true"]');
    }) || null;
  }

  function editor() {
    // ChatGPT can leave hidden composer forms in the DOM during handoff.
    // Always use the visible editor, never the first matching (possibly hidden) one.
    const form = activeComposerForm();
    return form?.querySelector(
      'div.ProseMirror[contenteditable="true"][data-composer-markdown][aria-label="Ask ChatGPT"]'
    ) || null;
  }

  function sendButton(form = activeComposerForm()) {
    if (!form || !isVisibleElement(form)) return null;
    const button = form.querySelector('button[type="submit"][aria-label="Send"]');
    return button && isVisibleElement(button) && !button.disabled
      && button.getAttribute("aria-disabled") !== "true" ? button : null;
  }

  function voiceStartButton() {
    const form = activeComposerForm();
    const button = form?.querySelector('button[data-composer-voice-start="true"][aria-label="Start Voice"]');
    return isVisibleElement(button) ? button : null;
  }

  function composerActionButton() {
    const editorEl = editor();
    const container = editorEl?.closest('form') || editorEl?.parentElement?.parentElement || document;
    return container.querySelector('button[data-testid="stop-button"], button[aria-label="Stop"], button[aria-label="Stop generating"], button[data-testid="send-button"], button[aria-label="Send prompt"], button[aria-label="Send"], button[aria-label="Send message"]')
      || document.querySelector('button[data-testid="stop-button"], button[aria-label="Stop"], button[aria-label="Stop generating"], button[data-testid="send-button"], button[aria-label="Send prompt"], button[aria-label="Send"], button[aria-label="Send message"]');
  }

  function isGenerating() {
    const stop = document.querySelector('button[aria-label="Stop"], button[data-testid="stop-button"], button[aria-label="Stop generating"]');
    return !!stop && !stop.disabled && stop.getAttribute("aria-disabled") !== "true";
  }

  async function waitForOriginalReplyComplete(timeout = 240000) {
    // The context-full banner can appear while the previous chat is still
    // generating. Do not click its New chat button until Stop disappears and
    // the empty-composer Start Voice control returns and remains stable.
    const started = Date.now();
    let stableSince = 0;

    while (Date.now() - started < timeout) {
      const currentEditor = editor();
      const form = currentEditor?.closest('form[data-chatgpt-composer]') || currentEditor?.closest("form");
      const stop = form?.querySelector('button[aria-label="Stop"], button[aria-label="Stop generating"], button[data-testid="stop-button"]')
        || document.querySelector('button[aria-label="Stop"], button[aria-label="Stop generating"], button[data-testid="stop-button"]');
      const voice = form?.querySelector('button[data-composer-voice-start="true"][aria-label="Start Voice"]')
        || voiceStartButton();
      const editorReady = !!currentEditor && currentEditor.isConnected
        && currentEditor.getAttribute("contenteditable") === "true"
        && !currentEditor.hasAttribute("disabled")
        && currentEditor.getAttribute("aria-disabled") !== "true";
      const complete = !stop && !isGenerating() && !!voice && editorReady;

      if (complete) {
        if (!stableSince) stableSince = Date.now();
        if (Date.now() - stableSince >= 1500) return true;
      } else {
        stableSince = 0;
      }
      await sleep(250);
    }
    return false;
  }

  async function waitForComposerIdle(timeout = 60000) {
    // Empty composer normally shows Start Voice. That means the composer is
    // available; it is not the control used to submit a message.
    return await waitFor(() => {
      const el = editor();
      return !!el && !isGenerating()
        && !el.hasAttribute("disabled")
        && el.getAttribute("aria-disabled") !== "true"
        && !el.closest('[aria-disabled="true"]')
        && (!!voiceStartButton() || !!sendButton());
    }, timeout, 200);
  }

  async function waitForSendReady(timeout = 30000) {
    const end = Date.now() + timeout;
    let readySince = 0;
    while (Date.now() < end) {
      const button = sendButton();
      const ready = !isGenerating() && !!button
        && button.getAttribute("aria-label") === "Send"
        && button.getAttribute("type") === "submit"
        && !button.disabled
        && button.getAttribute("aria-disabled") !== "true";
      if (ready) {
        if (!readySince) readySince = Date.now();
        if (Date.now() - readySince >= 700) return true;
      } else {
        readySince = 0;
      }
      await sleep(150);
    }
    return false;
  }

  function editorText(el) {
    return norm(el?.innerText || el?.textContent || "");
  }

  function userMessageExists(message) {
    return [...document.querySelectorAll('[data-message-author-role="user"]')]
      .some(node => norm(node.innerText || node.textContent || "") === norm(message));
  }

  async function waitFor(predicate, timeout = 15000, interval = 250) {
    const end = Date.now() + timeout;
    while (Date.now() < end) {
      try { if (predicate()) return true; } catch (_) {}
      await sleep(interval);
    }
    return false;
  }

  function captureConversationForHandoff() {
    const nodes = [...document.querySelectorAll('[data-message-author-role="user"], [data-message-author-role="assistant"]')];
    const messages = nodes.map(node => {
      const role = node.getAttribute('data-message-author-role') === 'user' ? 'کاربر' : 'دستیار';
      const copy = node.cloneNode(true);
      copy.querySelectorAll('button, [role="toolbar"], svg, [data-testid*="copy"], [data-testid*="share"]').forEach(el => el.remove());
      const body = norm(copy.innerText || copy.textContent || '');
      return body ? `${role}: ${body}` : '';
    }).filter(Boolean);

    // Keep the most recent conversation context while limiting the first message size.
    const MAX_CHARS = 18000;
    let selected = [];
    let total = 0;
    for (let i = messages.length - 1; i >= 0; i--) {
      const item = messages[i];
      const cost = item.length + 2;
      if (total + cost > MAX_CHARS) {
        if (!selected.length) selected.unshift(item.slice(-MAX_CHARS));
        break;
      }
      selected.unshift(item);
      total += cost;
    }
    const transcript = selected.join('\n\n');
    if (!transcript) return '';
    return [
      'این پیام برای انتقال ادامهٔ یک گفت‌وگوی قبلی به چت جدید است.',
      'متن زیر سابقهٔ واقعی مکالمه است. آن را به‌عنوان زمینه و حافظهٔ همین کار در نظر بگیر.',
      'از آخرین درخواست کاربر و آخرین پاسخ دستیار دقیقاً از همان نقطه ادامه بده؛ اگر پاسخ دستیار ناتمام مانده، آن را کامل کن.',
      'اطلاعات، تصمیم‌ها، محدودیت‌ها و جزئیات قبلی را حفظ کن. مکالمه را از ابتدا شروع نکن و متن سابقه را بازگو نکن.',
      'پس از بررسی سابقه، کار را ادامه بده.',
      '',
      '===== سابقهٔ مکالمه =====',
      transcript,
      '===== پایان سابقه ====='
    ].join('\n');
  }

  function findNewChatControl() {
    // Exact target: the New chat button inside the Context window full banner.
    const banners = [...document.querySelectorAll('aside[aria-live="polite"][role="status"]')];
    const banner = banners.find(el =>
      norm(el.querySelector('h3')?.innerText || el.querySelector('h3')?.textContent || '').toLowerCase() === 'context window full'
    );

    if (banner) {
      const button = [...banner.querySelectorAll('button')].find(el => {
        const label = norm(el.innerText || el.textContent || '').toLowerCase();
        return label === 'new chat' && !el.disabled && el.getAttribute('aria-disabled') !== 'true';
      });
      if (button) return button;
    }

    // Fallback for ChatGPT's separate continuation-error screen.
    const candidates = [...document.querySelectorAll('button, a, [role="button"]')];
    return candidates.find(el => {
      if (el.disabled || el.getAttribute('aria-disabled') === 'true') return false;
      const label = norm([el.innerText, el.getAttribute('aria-label'), el.getAttribute('title')].filter(Boolean).join(' ')).toLowerCase();
      return label === 'new chat' || label.includes('start a new chat') || label.includes('new chat to keep going');
    }) || null;
  }

  async function activateNewChatButton(button, previousUrl) {
    if (!button || !button.isConnected) throw new Error('دکمه New chat دیگر در صفحه وجود ندارد');
    button.scrollIntoView({ block: 'center', inline: 'center' });
    await sleep(250);
    button.click();

    // Give the SPA time to react. If the same banner is still present,
    // perform one native click-event fallback rather than clicking repeatedly.
    const reacted = await waitFor(() => {
      const urlChanged = location.href !== previousUrl;
      const bannerStillVisible = [...document.querySelectorAll('aside[aria-live="polite"][role="status"]')]
        .some(el => norm(el.querySelector('h3')?.innerText || '').toLowerCase() === 'context window full');
      return urlChanged || !bannerStillVisible || !button.isConnected;
    }, 7000, 200);

    if (!reacted && button.isConnected) {
      button.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, view: window }));
      const retried = await waitFor(() => {
        const urlChanged = location.href !== previousUrl;
        const bannerStillVisible = [...document.querySelectorAll('aside[aria-live="polite"][role="status"]')]
          .some(el => norm(el.querySelector('h3')?.innerText || '').toLowerCase() === 'context window full');
        return urlChanged || !bannerStillVisible || !button.isConnected;
      }, 7000, 200);
      if (!retried) throw new Error('روی دکمه New chat کلیک شد، اما صفحه ChatGPT واکنشی نشان نداد');
    }
  }

  function continuedFromMarker() {
    const links = [...document.querySelectorAll('a[href^="/c/"]')];
    return links.find(link => {
      const row = link.parentElement?.parentElement;
      const text = norm(row?.innerText || row?.textContent || "").toLowerCase();
      return !!row && text.includes("continued from");
    }) || null;
  }

  async function waitForNewChatReady(previousUrl, timeout = 120000) {
    const started = Date.now();
    let stableSince = 0;
    let lastFingerprint = "";

    while (Date.now() - started < timeout) {
      const marker = continuedFromMarker();
      const currentEditor = editor();
      const form = currentEditor?.closest('form[data-chatgpt-composer]') || currentEditor?.closest("form");
      const voice = form?.querySelector('button[data-composer-voice-start="true"][aria-label="Start Voice"]');
      const urlChanged = location.href !== previousUrl;
      const editorReady = !!currentEditor && currentEditor.isConnected
        && currentEditor.getAttribute("contenteditable") === "true"
        && !currentEditor.hasAttribute("disabled")
        && currentEditor.getAttribute("aria-disabled") !== "true"
        && !currentEditor.closest('[aria-disabled="true"]');
      const bannerVisible = [...document.querySelectorAll('aside[aria-live="polite"][role="status"] h3')]
        .some(h => norm(h.innerText || h.textContent).toLowerCase() === "context window full");
      const ready = !!marker && urlChanged && editorReady && isVisibleElement(form) && isVisibleElement(voice) && !bannerVisible;
      const fingerprint = ready ? [location.href, marker.href, editorText(currentEditor)].join("|") : "";

      if (ready && fingerprint === lastFingerprint) {
        if (!stableSince) stableSince = Date.now();
        if (Date.now() - stableSince >= 1000) return true;
      } else {
        stableSince = 0;
      }
      lastFingerprint = fingerprint;
      await sleep(250);
    }
    return false;
  }

  async function fillEditor(el, message) {
    if (!el || !el.isConnected) return false;

    const form = el.closest('form[data-chatgpt-composer]');
    const exactSelector = 'div.ProseMirror[contenteditable="true"][data-composer-markdown][aria-label="Ask ChatGPT"]';
    if (!form || !isVisibleElement(form) || !isVisibleElement(el) || form.querySelector(exactSelector) !== el) {
      throw new Error("هدف تایپ، کادر واقعی پیام نیست؛ از نوشتن جلوگیری شد");
    }

    // Never overwrite text or use document-wide selectAll: that can select
    // unrelated page text if focus was not correctly established.
    if (editorText(el)) {
      throw new Error("کادر پیام خالی نیست؛ برای جلوگیری از حذف یا جایگزینی متن، تایپ متوقف شد");
    }

    el.focus();
    if (document.activeElement !== el) {
      throw new Error("فوکوس روی کادر واقعی پیام قرار نگرفت");
    }

    const selection = window.getSelection();
    const range = document.createRange();
    range.selectNodeContents(el);
    range.collapse(false);
    selection.removeAllRanges();
    selection.addRange(range);

    const inserted = document.execCommand("insertText", false, message);
    el.dispatchEvent(new InputEvent("input", {
      bubbles: true,
      cancelable: false,
      inputType: "insertText",
      data: message
    }));
    el.dispatchEvent(new Event("change", { bubbles: true }));

    const valid = await waitFor(() => {
      const current = editor();
      return current === el && editorText(current) === norm(message);
    }, 7000, 150);

    if (!valid) {
      throw new Error(inserted
        ? "متن در کادر واقعی پیام ثبت نشد"
        : "مرورگر نتوانست متن را داخل کادر واقعی پیام وارد کند");
    }
    return true;
  }

  async function send(message) {
    const composerReady = await waitFor(() => {
      const el = editor();
      return !!el && el.isConnected && el.getAttribute("contenteditable") === "true";
    }, 45000, 250);
    if (!composerReady) throw new Error("کادر پیام در چت جدید پیدا نشد");

    const idle = await waitFor(() => {
      const el = editor();
      const form = el?.closest('form[data-chatgpt-composer]') || el?.closest("form");
      const stop = form?.querySelector('button[aria-label="Stop"], button[aria-label="Stop generating"], button[data-testid="stop-button"]');
      const voice = form?.querySelector('button[data-composer-voice-start="true"][aria-label="Start Voice"]');
      return !!el && !stop && !!voice
        && el.getAttribute("contenteditable") === "true"
        && !el.closest('[aria-disabled="true"]');
    }, 90000, 250);
    if (!idle) throw new Error("کادر پیام هنوز آماده تایپ نیست");

    const el = editor();
    const targetForm = el?.closest('form[data-chatgpt-composer]');
    if (!el || !targetForm || targetForm.querySelector(
      'div.ProseMirror[contenteditable="true"][data-composer-markdown][aria-label="Ask ChatGPT"]'
    ) !== el) {
      throw new Error("فرم ویرایشگر چت جدید تأیید نشد؛ پیام ارسال نمی‌شود");
    }
    if (userMessageExists(message) && editorText(el) !== norm(message)) return true;

    if (!await fillEditor(el, message)) {
      throw new Error("متن در کادر پیام ظاهر نشد");
    }

    const buttonReady = await waitFor(() => {
      const currentEditor = editor();
      const form = currentEditor?.closest('form[data-chatgpt-composer]');
      const button = sendButton(form);
      const stop = form?.querySelector('button[aria-label="Stop"], button[aria-label="Stop generating"], button[data-testid="stop-button"]');
      return currentEditor === el && form === targetForm && !!button && !stop
        && !button.disabled && button.getAttribute("aria-disabled") !== "true";
    }, 30000, 200);
    if (!buttonReady) throw new Error("پس از نوشتن پیام، دکمه Send فعال نشد");

    const beforeCount = document.querySelectorAll('[data-message-author-role="user"]').length;
    const button = sendButton(targetForm);
    if (!button || button.closest('form[data-chatgpt-composer]') !== targetForm) throw new Error("دکمه Send در فرم فعال پیدا نشد");
    button.click();

    let accepted = await waitFor(() => {
      const current = editor();
      const count = document.querySelectorAll('[data-message-author-role="user"]').length;
      return count > beforeCount || userMessageExists(message)
        || (!!current && editorText(current) === "");
    }, 12000, 250);

    // If the click did not submit and the text remains, use Enter once.
    if (!accepted) {
      const current = editor();
      if (current && editorText(current) === norm(message) && !userMessageExists(message)) {
        current.focus();
        current.dispatchEvent(new KeyboardEvent("keydown", {
          key: "Enter", code: "Enter", keyCode: 13, which: 13,
          bubbles: true, cancelable: true
        }));
        current.dispatchEvent(new KeyboardEvent("keyup", {
          key: "Enter", code: "Enter", keyCode: 13, which: 13,
          bubbles: true, cancelable: true
        }));
        accepted = await waitFor(() => {
          const next = editor();
          return userMessageExists(message) || !next || editorText(next) === "";
        }, 12000, 250);
      }
    }

    if (!accepted) throw new Error("پیام ارسال نشد؛ متن در کادر باقی مانده است");
    return true;
  }

  async function sendPendingAfterNewChat() {
    if (pendingWorker || Date.now() < pendingRetryAfter) return;
    pendingWorker = true;
    try {
      const data = await chrome.storage.local.get({
        pendingNewChatContinue: false,
        pendingCreatedAt: 0,
        pendingFromUrl: "",
        pendingOldLastText: "",
        pendingHandoffMessage: ""
      });
      if (!data.pendingNewChatContinue) return;

      if (!data.pendingCreatedAt || Date.now() - Number(data.pendingCreatedAt) > 240000) {
        await chrome.storage.local.set({ pendingNewChatContinue: false });
        contextStarting = false;
        await status("درخواست ادامه منقضی شد؛ محدودیت گفتگو را دوباره بررسی کن");
        return;
      }

      await status("چت جدید باز شد؛ منتظر ردیف Continued from و آماده‌شدن کادر تایپ هستم...");
      const ready = await waitForNewChatReady(data.pendingFromUrl, 90000);

      if (!ready) throw new Error("چت جدید هنوز پایدار و آماده ارسال نشده است");
      // Give ChatGPT's automatic summary and composer a little extra time to settle.
      await sleep(2500);
      if (isGenerating()) {
        const generationFinished = await waitFor(() => !isGenerating(), 60000, 500);
        if (!generationFinished) throw new Error("ساخت خلاصه خودکار هنوز تمام نشده است");
      }
      const latest = await chrome.storage.local.get({ pendingNewChatContinue: false });
      if (!latest.pendingNewChatContinue) return;

      // Final safety gate: absolutely do not type into the previous chat.
      if (location.href === data.pendingFromUrl || !continuedFromMarker()) {
        throw new Error("چت جدید هنوز تأیید نشده؛ پیام ادامه در صفحه قبلی نوشته نمی‌شود");
      }

      // The "Continued from" marker confirms ChatGPT has linked the previous conversation.
      // Its automatic summary carries the context, so send the configured continuation
      // instruction (normally "ادامه بده") instead of pasting the entire transcript again.
      const continuationMessage = norm(S.autoMessage || "") || "ادامه بده";
      await status("چت به مکالمه قبلی متصل شد؛ در حال نوشتن و ارسال پیام ادامه...");
      await send(continuationMessage);
      const count = Math.max(0, Number(S.sentCount) || 0) + 1;
      await chrome.storage.local.set({
        pendingNewChatContinue: false,
        pendingHandoffMessage: "",
        pendingOldLastText: "",
        sentCount: count,
        status: "سابقه مکالمه به چت جدید منتقل و درخواست ادامه ارسال شد"
      });
      contextStarting = false;
      pendingRetryAfter = 0;
      baseline = latestReply()?.text || "";
      lastCandidate = "";
    } catch (error) {
      // Keep the request pending, but pause before retrying to avoid repeatedly
      // touching the composer while ChatGPT is still navigating or summarizing.
      contextStarting = true;
      pendingRetryAfter = Date.now() + 12000;
      await status("هنوز آماده ارسال نیست؛ ۱۲ ثانیه صبر می‌کنم و دوباره بررسی می‌کنم: " + (error?.message || String(error)));
    } finally {
      pendingWorker = false;
    }
  }

  async function detectContextFull() {
    const pageText = norm(document.body?.innerText || '').toLowerCase();
    const contextBanner = [...document.querySelectorAll('aside[aria-live="polite"][role="status"]')]
      .some(el => norm(el.querySelector('h3')?.innerText).toLowerCase() === 'context window full');
    const continuationError = pageText.includes("we couldn't continue this conversation")
      && pageText.includes('start a new chat to keep going');
    if (!contextBanner && !continuationError) return;
    if (!S.enabled || contextStarting) return;

    const count = Math.max(0, Number(S.sentCount) || 0);
    const max = Math.max(0, Number(S.maxSends) || 0);
    if (max > 0 && count >= max) {
      await status('سقف ارسال تعیین‌شده تکمیل شده است');
      return;
    }

    const button = findNewChatControl();
    if (!button) {
      await status('پیام محدودیت مکالمه پیدا شد، اما دکمه شروع چت جدید هنوز در دسترس نیست');
      return;
    }

    contextStarting = true;
    clearTimeout(timer);
    timer = null;
    try {
      await status('محدودیت گفتگو تشخیص داده شد؛ منتظرم پاسخ چت قبلی تمام شود...');
      const oldChatFinished = await waitForOriginalReplyComplete(240000);
      if (!oldChatFinished) {
        contextStarting = false;
        await status('پاسخ چت قبلی هنوز تمام نشده؛ دکمه New chat را نزدم. پس از پایان پاسخ دوباره بررسی می‌کنم.');
        return;
      }

      // Re-find the banner button after generation finishes; the page may have
      // re-rendered while waiting.
      const readyButton = findNewChatControl();
      if (!readyButton) throw new Error('پس از پایان پاسخ، دکمه New chat در بنر پیدا نشد');

      const oldText = latestReply()?.text || '';
      const handoffMessage = captureConversationForHandoff();
      const previousUrl = location.href;
      await chrome.storage.local.set({
        pendingNewChatContinue: true,
        pendingCreatedAt: Date.now(),
        pendingFromUrl: previousUrl,
        pendingOldLastText: oldText,
        pendingHandoffMessage: handoffMessage,
        status: 'پاسخ قبلی تمام شد؛ سابقه مکالمه ذخیره شد و چت جدید باز می‌شود...'
      });

      await activateNewChatButton(readyButton, previousUrl);
      sendPendingAfterNewChat();
    } catch (error) {
      contextStarting = false;
      await chrome.storage.local.set({ pendingNewChatContinue: false, pendingHandoffMessage: "", pendingOldLastText: "" });
      await status("بازکردن چت جدید ناموفق بود: " + (error?.message || String(error)));
    }
  }

  async function inspectReply() {
    // During a context-window handoff, never type into the old conversation.
    // The continuation message is sent only by sendPendingAfterNewChat().
    if (!S.enabled || busy || contextStarting || isGenerating()) return;
    if (document.querySelector('aside[aria-live="polite"][role="status"] h3')
        && [...document.querySelectorAll('aside[aria-live="polite"][role="status"] h3')]
          .some(h => norm(h.innerText || h.textContent).toLowerCase() === "context window full")) return;
    const item = latestReply();
    if (!item || !item.text) return;

    const trigger = norm(S.triggerPhrase || "");
    const text = item.text;
    if (!trigger || text === baseline || text === lastCandidate || !text.includes(trigger)) return;

    lastCandidate = text;
    clearTimeout(timer);
    timer = setTimeout(async () => {
      const again = latestReply();
      // Re-check handoff state inside the delayed callback; context detection
      // may have started after this timer was scheduled.
      if (!S.enabled || contextStarting || !again || again.text !== text || isGenerating()) return;
      const contextFullNow = [...document.querySelectorAll('aside[aria-live="polite"][role="status"] h3')]
        .some(h => norm(h.innerText || h.textContent).toLowerCase() === "context window full");
      if (contextFullNow) return;

      const count = Math.max(0, Number(S.sentCount) || 0);
      const max = Math.max(0, Number(S.maxSends) || 0);
      if (max > 0 && count >= max) {
        await status("سقف ارسال تعیین‌شده تکمیل شده است");
        return;
      }

      const key = location.href + "|" + text;
      const old = await chrome.storage.local.get({ lastSentKey: "" });
      if (old.lastSentKey === key) return;

      busy = true;
      await status("عبارت تشخیص داده شد؛ در حال ارسال...");
      try {
        await send(S.autoMessage || "ادامه بده");
        await chrome.storage.local.set({
          sentCount: count + 1,
          lastSentKey: key,
          status: "پیام خودکار ارسال شد"
        });
        baseline = text;
      } catch (error) {
        await status("خطا در ارسال: " + (error?.message || String(error)));
      } finally {
        busy = false;
      }
    }, 1800);
  }

  async function init() {
    S = { ...DEFAULTS, ...await chrome.storage.local.get(DEFAULTS) };
    baseline = latestReply()?.text || "";

    const runChecks = () => {
      if (location.href !== lastUrl) lastUrl = location.href;
      detectContextFull();
      inspectReply();
      sendPendingAfterNewChat();
    };

    const observer = new MutationObserver(runChecks);
    observer.observe(document.documentElement, {
      subtree: true,
      childList: true,
      characterData: true,
      attributes: true,
      attributeFilter: ["aria-label", "data-testid", "disabled", "aria-disabled"]
    });

    // A lightweight fallback; DOM observation remains the main trigger in background tabs.
    setInterval(runChecks, 2000);

    chrome.storage.onChanged.addListener((changes, area) => {
      if (area !== "local") return;
      for (const [key, change] of Object.entries(changes)) S[key] = change.newValue;
      if (changes.enabled?.newValue) {
        baseline = latestReply()?.text || baseline;
        lastCandidate = "";
      }
      runChecks();
    });

    await status(S.enabled ? "فعال؛ منتظر پاسخ جدید" : "غیرفعال");
    sendPendingAfterNewChat();
  }

  init().catch(error => status("خطای افزونه: " + (error?.message || String(error))));
})();
