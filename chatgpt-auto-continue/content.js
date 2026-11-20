(() => {
  if (window.__chatgptAutoContinue16) return;
  window.__chatgptAutoContinue16 = true;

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

  function assistantNodes() {
    const result = [];
    document.querySelectorAll('button[aria-label="Read aloud"]').forEach(button => {
      const node = button.closest('.group.flex.flex-col') || button.closest('[data-message-author-role="assistant"]');
      if (node && !result.includes(node)) result.push(node);
    });
    return result;
  }

  function replyText(node) {
    if (!node) return "";
    const copy = node.cloneNode(true);
    copy.querySelectorAll('button,[role="toolbar"],svg').forEach(el => el.remove());
    return (copy.innerText || copy.textContent || "").replace(/\u00a0/g, " ").trim();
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
    return (el?.innerText || el?.textContent || "").trim();
  }

  async function waitFor(predicate, timeout = 12000, interval = 200) {
    const end = Date.now() + timeout;
    while (Date.now() < end) {
      try { if (predicate()) return true; } catch (_) {}
      await sleep(interval);
    }
    return false;
  }

  async function fillEditor(el, message) {
    el.focus();
    el.click();
    document.execCommand("selectAll", false, null);
    document.execCommand("delete", false, null);
    document.execCommand("insertText", false, message);
    await sleep(250);
    if (editorText(el) !== message) {
      el.replaceChildren(document.createTextNode(message));
      el.dispatchEvent(new InputEvent("input", {
        bubbles: true,
        inputType: "insertText",
        data: message
      }));
    }
    return await waitFor(() => editorText(editor()) === message, 3000, 100);
  }

  async function send(message) {
    const el = editor();
    if (!el) throw new Error("کادر نوشتن پیام پیدا نشد");

    if (!await fillEditor(el, message)) {
      throw new Error("متن در کادر پیام قرار نگرفت");
    }

    const buttonReady = await waitFor(() => {
      const button = sendButton();
      return button && !button.disabled && button.getAttribute("aria-disabled") !== "true";
    }, 7000, 150);

    if (!buttonReady) throw new Error("دکمه ارسال فعال نشد");

    // Use the actual ChatGPT send button instead of synthetic Enter key events.
    sendButton().click();

    let accepted = await waitFor(() => {
      const current = editor();
      return isGenerating() || !current || editorText(current) === "";
    }, 5000, 200);

    // One guarded retry only if the exact text is still in the composer and no generation began.
    if (!accepted) {
      const current = editor();
      const button = sendButton();
      if (current && editorText(current) === message && button && !button.disabled && !isGenerating()) {
        button.click();
        accepted = await waitFor(() => {
          const next = editor();
          return isGenerating() || !next || editorText(next) === "";
        }, 5000, 200);
      }
    }

    if (!accepted) throw new Error("ارسال از طرف ChatGPT تأیید نشد؛ متن هنوز در کادر است");
    return true;
  }

  async function sendPendingAfterNewChat() {
    if (pendingWorker) return;
    pendingWorker = true;
    try {
      const data = await chrome.storage.local.get({
        pendingNewChatContinue: false,
        pendingCreatedAt: 0,
        pendingFromUrl: ""
      });
      if (!data.pendingNewChatContinue) return;

      if (Date.now() - Number(data.pendingCreatedAt) > 180000) {
        await chrome.storage.local.set({ pendingNewChatContinue: false });
        await status("درخواست ادامه منقضی شد؛ دوباره تلاش کن");
        return;
      }

      await status("منتظر آماده‌شدن گفتگوی جدید هستم...");
      const ready = await waitFor(() => {
        const changed = !data.pendingFromUrl || location.href !== data.pendingFromUrl;
        return changed && !!editor() && !document.querySelector('aside[aria-live="polite"][role="status"] h3');
      }, 30000, 300);

      if (!ready) throw new Error("گفتگوی جدید آماده نشد");
      await sleep(900);
      const latest = await chrome.storage.local.get({ pendingNewChatContinue: false });
      if (!latest.pendingNewChatContinue) return;

      await send(S.autoMessage || "ادامه بده");
      const count = Math.max(0, Number(S.sentCount) || 0) + 1;
      await chrome.storage.local.set({
        pendingNewChatContinue: false,
        sentCount: count,
        status: "ادامه گفتگو در چت جدید ارسال شد"
      });
      baseline = latestReply()?.text || "";
      lastCandidate = "";
    } catch (error) {
      // Keep pending state so a transient SPA/navigation delay can be recovered by the next check.
      await status("خطا در ادامه چت جدید: " + (error?.message || String(error)));
    } finally {
      pendingWorker = false;
    }
  }

  async function detectContextFull() {
    if (!S.enabled || contextStarting) return;
    const banner = [...document.querySelectorAll('aside[aria-live="polite"][role="status"]')]
      .find(el => (el.querySelector("h3")?.innerText || "").trim().toLowerCase() === "context window full");
    if (!banner) return;

    const count = Math.max(0, Number(S.sentCount) || 0);
    const max = Math.max(0, Number(S.maxSends) || 0);
    if (max > 0 && count >= max) {
      await status("سقف ارسال تعیین‌شده تکمیل شده است");
      return;
    }

    const button = [...banner.querySelectorAll("button")]
      .find(el => (el.innerText || "").trim() === "New chat");
    if (!button) return;

    contextStarting = true;
    await chrome.storage.local.set({
      pendingNewChatContinue: true,
      pendingCreatedAt: Date.now(),
      pendingFromUrl: location.href,
      status: "محدودیت گفتگو تشخیص داده شد؛ در حال بازکردن چت جدید..."
    });
    button.click();
    // Run the pending workflow in this same content-script instance (ChatGPT navigation is often SPA-based).
    sendPendingAfterNewChat();
  }

  async function inspectReply() {
    if (!S.enabled || busy || isGenerating()) return;
    const item = latestReply();
    if (!item || !item.text) return;

    const trigger = (S.triggerPhrase || "").trim();
    const text = item.text.trim();
    if (!trigger || text === baseline || text === lastCandidate || !text.includes(trigger)) return;

    lastCandidate = text;
    clearTimeout(timer);
    timer = setTimeout(async () => {
      const again = latestReply();
      if (!S.enabled || !again || again.text.trim() !== text || isGenerating()) return;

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

    const observer = new MutationObserver(() => {
      detectContextFull();
      inspectReply();
      sendPendingAfterNewChat();
    });
    observer.observe(document.documentElement, {
      subtree: true,
      childList: true,
      characterData: true,
      attributes: true,
      attributeFilter: ["aria-label", "data-testid", "disabled", "aria-disabled"]
    });

    // Polling is a fallback for background-tab DOM changes; MutationObserver remains the primary trigger.
    setInterval(() => {
      if (location.href !== lastUrl) lastUrl = location.href;
      detectContextFull();
      inspectReply();
      sendPendingAfterNewChat();
    }, 1000);

    chrome.storage.onChanged.addListener((changes, area) => {
      if (area !== "local") return;
      for (const [key, change] of Object.entries(changes)) S[key] = change.newValue;
      if (changes.enabled?.newValue) {
        baseline = latestReply()?.text || baseline;
        lastCandidate = "";
      }
      detectContextFull();
      inspectReply();
      sendPendingAfterNewChat();
    });

    await status(S.enabled ? "فعال؛ منتظر پاسخ جدید" : "غیرفعال");
    sendPendingAfterNewChat();
  }

  init().catch(error => status("خطای افزونه: " + (error?.message || String(error))));
})();
