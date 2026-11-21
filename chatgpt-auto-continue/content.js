(() => {
  if (window.__chatgptAutoContinue23) return;
  window.__chatgptAutoContinue23 = true;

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
  const status = value => chrome.storage.local.set({ status: value }).catch(() => {});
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

  function editor() {
    return document.querySelector('#prompt-textarea[contenteditable="true"]')
      || document.querySelector('div.ProseMirror[role="textbox"][aria-label="Ask ChatGPT"]')
      || document.querySelector('div.ProseMirror[contenteditable="true"]')
      || document.querySelector('[contenteditable="true"][role="textbox"]');
  }

  function composerActionButton() {
    const editorEl = editor();
    const container = editorEl?.closest('form') || editorEl?.parentElement?.parentElement || document;
    return container.querySelector('button[data-testid="stop-button"], button[aria-label="Stop"], button[aria-label="Stop generating"], button[data-testid="send-button"], button[aria-label="Send prompt"], button[aria-label="Send"], button[aria-label="Send message"]')
      || document.querySelector('button[data-testid="stop-button"], button[aria-label="Stop"], button[aria-label="Stop generating"], button[data-testid="send-button"], button[aria-label="Send prompt"], button[aria-label="Send"], button[aria-label="Send message"]');
  }

  function isGenerating() {
    const stop = document.querySelector('button[data-testid="stop-button"], button[aria-label="Stop"], button[aria-label="Stop generating"]');
    return !!stop && !stop.disabled && stop.getAttribute("aria-disabled") !== "true";
  }

  function sendButton() {
    // The real submit control appears only after text is entered.
    // Start Voice is the empty-composer control and must never be clicked.
    return [...document.querySelectorAll('button[aria-label="Send"][type="submit"]')]
      .find(button => !button.disabled && button.getAttribute("aria-disabled") !== "true") || null;
  }

  function voiceStartButton() {
    return document.querySelector('button[data-composer-voice-start="true"][aria-label="Start Voice"]');
  }

  function isGenerating() {
    const stop = document.querySelector('button[aria-label="Stop"], button[data-testid="stop-button"], button[aria-label="Stop generating"]');
    return !!stop && !stop.disabled && stop.getAttribute("aria-disabled") !== "true";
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

  async function waitForNewChatReady(previousUrl, timeout = 90000) {
    const started = Date.now();
    let stableSince = 0;
    let lastFingerprint = "";

    while (Date.now() - started < timeout) {
      const currentEditor = editor();
      const urlChanged = location.href !== previousUrl;
      const bannerVisible = [...document.querySelectorAll('aside[aria-live="polite"][role="status"] h3')]
        .some(h => norm(h.innerText).toLowerCase() === "context window full");
      const editorReady = !!currentEditor
        && !currentEditor.hasAttribute("disabled")
        && currentEditor.getAttribute("aria-disabled") !== "true"
        && !currentEditor.closest('[aria-disabled="true"]');
      const ready = urlChanged && editorReady && !bannerVisible && !isGenerating();
      const fingerprint = ready
        ? [location.href, editorText(currentEditor), latestReply()?.text || ""].join("|")
        : "";

      if (ready && fingerprint === lastFingerprint) {
        if (!stableSince) stableSince = Date.now();
        if (Date.now() - stableSince >= 3000) return true;
      } else {
        stableSince = 0;
      }
      lastFingerprint = fingerprint;
      await sleep(400);
    }
    return false;
  }

  async function fillEditor(el, message) {
    el.focus();
    try {
      const selection = window.getSelection();
      const range = document.createRange();
      range.selectNodeContents(el);
      selection.removeAllRanges();
      selection.addRange(range);
    } catch (_) {}

    // execCommand keeps the contenteditable framework state in sync better than
    // replacing DOM children directly (which can display text without updating React).
    document.execCommand("selectAll", false, null);
    document.execCommand("delete", false, null);
    const inserted = document.execCommand("insertText", false, message);
    el.dispatchEvent(new InputEvent("input", {
      bubbles: true,
      inputType: "insertText",
      data: message
    }));

    if (!inserted && editorText(el) !== norm(message)) {
      throw new Error("ChatGPT کادر پیام را نپذیرفت؛ متن وارد وضعیت داخلی ویرایشگر نشد");
    }
    return await waitFor(() => editorText(editor()) === norm(message), 5000, 150);
  }

  async function send(message) {
    const composerReady = await waitFor(() => !!editor(), 30000, 250);
    if (!composerReady) throw new Error("کادر نوشتن پیام پیدا نشد");
    if (!await waitForComposerIdle(60000)) throw new Error("کادر پیام هنوز آماده نیست یا ChatGPT در حال تولید پاسخ است");
    const el = editor();
    if (!el) throw new Error("کادر نوشتن پیام پیدا نشد");

    // Prevent a duplicate if the previous click succeeded but its confirmation was delayed.
    if (userMessageExists(message) && editorText(el) !== norm(message)) return true;

    if (!await fillEditor(el, message)) {
      throw new Error("متن در کادر پیام به‌درستی ثبت نشد");
    }

    const buttonReady = await waitForSendReady(30000);
    if (!buttonReady) throw new Error("دکمه هنوز روی حالت توقف/تولید است و برای ارسال آماده نشده است");

    const beforeCount = document.querySelectorAll('[data-message-author-role="user"]').length;
    const button = sendButton();
    if (isGenerating() || !button || button.disabled || button.getAttribute("aria-disabled") === "true") {
      throw new Error("ChatGPT هنوز در حال کار است؛ ارسال انجام نشد");
    }
    button.click();

    let accepted = await waitFor(() => {
      const current = editor();
      const afterCount = document.querySelectorAll('[data-message-author-role="user"]').length;
      return afterCount > beforeCount || userMessageExists(message) || !current || editorText(current) === "";
    }, 10000, 250);

    // Retry only if the exact text is still in the editor and no matching user message exists.
    if (!accepted) {
      const current = editor();
      const retryButton = sendButton();
      if (current && editorText(current) === norm(message) && !userMessageExists(message)
          && retryButton && !retryButton.disabled && !isGenerating()) {
        await sleep(700);
        if (await waitForSendReady(10000) && !isGenerating()) sendButton()?.click();
        accepted = await waitFor(() => {
          const next = editor();
          return userMessageExists(message) || !next || editorText(next) === "";
        }, 10000, 250);
      }
    }

    if (!accepted) throw new Error("ارسال تأیید نشد؛ متن هنوز در کادر پیام است");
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

      await status("چت جدید باز شد؛ منتظر پایان بارگذاری و آماده‌شدن صفحه هستم...");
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

      const handoff = data.pendingHandoffMessage || data.pendingOldLastText || S.autoMessage || "ادامه بده";
      await send(handoff);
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
    const oldText = latestReply()?.text || '';
    const handoffMessage = captureConversationForHandoff();
    await chrome.storage.local.set({
      pendingNewChatContinue: true,
      pendingCreatedAt: Date.now(),
      pendingFromUrl: location.href,
      pendingOldLastText: oldText,
      pendingHandoffMessage: handoffMessage,
      status: 'محدودیت گفتگو تشخیص داده شد؛ سابقه مکالمه ذخیره شد و چت جدید باز می‌شود...'
    });
    try {
      await activateNewChatButton(button, location.href);
      sendPendingAfterNewChat();
    } catch (error) {
      contextStarting = false;
      await chrome.storage.local.set({ pendingNewChatContinue: false, pendingHandoffMessage: "", pendingOldLastText: "" });
      await status("بازکردن چت جدید ناموفق بود: " + (error?.message || String(error)));
    }
  }

  async function inspectReply() {
    if (!S.enabled || busy || isGenerating()) return;
    const item = latestReply();
    if (!item || !item.text) return;

    const trigger = norm(S.triggerPhrase || "");
    const text = item.text;
    if (!trigger || text === baseline || text === lastCandidate || !text.includes(trigger)) return;

    lastCandidate = text;
    clearTimeout(timer);
    timer = setTimeout(async () => {
      const again = latestReply();
      if (!S.enabled || !again || again.text !== text || isGenerating()) return;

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
