(() => {
  if (window.__chatgptAutoContinue17) return;
  window.__chatgptAutoContinue17 = true;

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

  function sendButton() {
    return document.querySelector('button[data-testid="send-button"]')
      || document.querySelector('button[aria-label="Send prompt"]')
      || document.querySelector('button[aria-label="Send"]');
  }

  function isGenerating() {
    return !!document.querySelector('button[data-testid="stop-button"]');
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
    const el = editor();
    if (!el) throw new Error("کادر نوشتن پیام پیدا نشد");

    // Prevent a duplicate if the previous click succeeded but its confirmation was delayed.
    if (userMessageExists(message) && editorText(el) !== norm(message)) return true;

    if (!await fillEditor(el, message)) {
      throw new Error("متن در کادر پیام به‌درستی ثبت نشد");
    }

    const buttonReady = await waitFor(() => {
      const button = sendButton();
      return button && !button.disabled && button.getAttribute("aria-disabled") !== "true";
    }, 10000, 200);
    if (!buttonReady) throw new Error("دکمه ارسال فعال نشد");

    const beforeCount = document.querySelectorAll('[data-message-author-role="user"]').length;
    const button = sendButton();
    if (!button || button.disabled) throw new Error("دکمه ارسال پیش از کلیک غیرفعال شد");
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
        retryButton.click();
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
    if (pendingWorker) return;
    pendingWorker = true;
    try {
      const data = await chrome.storage.local.get({
        pendingNewChatContinue: false,
        pendingCreatedAt: 0,
        pendingFromUrl: "",
        pendingOldLastText: ""
      });
      if (!data.pendingNewChatContinue) return;

      if (!data.pendingCreatedAt || Date.now() - Number(data.pendingCreatedAt) > 240000) {
        await chrome.storage.local.set({ pendingNewChatContinue: false });
        contextStarting = false;
        await status("درخواست ادامه منقضی شد؛ محدودیت گفتگو را دوباره بررسی کن");
        return;
      }

      await status("منتظر آماده‌شدن گفتگوی جدید هستم...");
      const ready = await waitFor(() => {
        const urlChanged = !data.pendingFromUrl || location.href !== data.pendingFromUrl;
        const oldReplyGone = !data.pendingOldLastText
          || !document.body.innerText.includes(data.pendingOldLastText.slice(0, 100));
        const bannerGone = ![...document.querySelectorAll('aside[aria-live="polite"][role="status"] h3')]
          .some(h => norm(h.innerText).toLowerCase() === "context window full");
        return !!editor() && bannerGone && (urlChanged || oldReplyGone);
      }, 45000, 350);

      if (!ready) throw new Error("چت جدید در زمان تعیین‌شده آماده نشد");
      await sleep(1200);
      const latest = await chrome.storage.local.get({ pendingNewChatContinue: false });
      if (!latest.pendingNewChatContinue) return;

      await send(S.autoMessage || "ادامه بده");
      const count = Math.max(0, Number(S.sentCount) || 0) + 1;
      await chrome.storage.local.set({
        pendingNewChatContinue: false,
        sentCount: count,
        status: "ادامه گفتگو در چت جدید ارسال شد"
      });
      contextStarting = false;
      baseline = latestReply()?.text || "";
      lastCandidate = "";
    } catch (error) {
      contextStarting = false;
      await status("خطا در ادامه چت جدید: " + (error?.message || String(error)));
    } finally {
      pendingWorker = false;
    }
  }

  async function detectContextFull() {
    const banner = [...document.querySelectorAll('aside[aria-live="polite"][role="status"]')]
      .find(el => norm(el.querySelector("h3")?.innerText).toLowerCase() === "context window full");
    if (!banner) {
      contextStarting = false;
      return;
    }
    if (!S.enabled || contextStarting) return;

    const count = Math.max(0, Number(S.sentCount) || 0);
    const max = Math.max(0, Number(S.maxSends) || 0);
    if (max > 0 && count >= max) {
      await status("سقف ارسال تعیین‌شده تکمیل شده است");
      return;
    }

    const button = [...banner.querySelectorAll("button")]
      .find(el => norm(el.innerText) === "New chat" && !el.disabled);
    if (!button) return;

    contextStarting = true;
    const oldText = latestReply()?.text || "";
    await chrome.storage.local.set({
      pendingNewChatContinue: true,
      pendingCreatedAt: Date.now(),
      pendingFromUrl: location.href,
      pendingOldLastText: oldText,
      status: "محدودیت گفتگو تشخیص داده شد؛ در حال بازکردن چت جدید..."
    });
    button.click();
    sendPendingAfterNewChat();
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
