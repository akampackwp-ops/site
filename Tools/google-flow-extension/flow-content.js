(() => {
  if (window.__aliFlowContentInstalled) return;
  window.__aliFlowContentInstalled = true;

  const wait = ms => new Promise(resolve => setTimeout(resolve, ms));

  function getRoots() {
    const roots = [];
    const seen = new Set();

    function scan(root) {
      if (!root || seen.has(root)) return;
      seen.add(root);
      roots.push(root);

      let elements = [];
      try {
        elements = [...root.querySelectorAll("*")];
      } catch (_) {
        return;
      }

      for (const el of elements) {
        if (el.shadowRoot) scan(el.shadowRoot);

        if (el.tagName === "IFRAME") {
          try {
            if (el.contentDocument) scan(el.contentDocument);
          } catch (_) {}
        }
      }
    }

    scan(document);
    return roots;
  }

  function all(selector) {
    const found = [];
    for (const root of getRoots()) {
      try {
        found.push(...root.querySelectorAll(selector));
      } catch (_) {}
    }
    return [...new Set(found)];
  }

  function visible(element) {
    if (!element || !element.getBoundingClientRect) return false;
    const rect = element.getBoundingClientRect();
    const style = element.ownerDocument.defaultView.getComputedStyle(element);

    return rect.width > 0 &&
      rect.height > 0 &&
      style.visibility !== "hidden" &&
      style.display !== "none" &&
      style.opacity !== "0";
  }

  function findPromptField() {
    const candidates = all(
      'textarea, [contenteditable="true"], [role="textbox"], input[type="text"]'
    ).filter(el => visible(el) && !el.disabled && !el.readOnly);

    const score = el => {
      const details = [
        el.getAttribute("placeholder"),
        el.getAttribute("aria-label"),
        el.getAttribute("data-placeholder"),
        el.getAttribute("name"),
        el.getAttribute("data-testid")
      ].join(" ").toLowerCase();

      let points = 0;
      if (/prompt|describe|type.*here|پرامپت|توضیح/.test(details)) points += 20;
      if (el.matches("textarea,[contenteditable=true],[role=textbox]")) points += 5;
      if (el.closest("form")) points += 1;
      return points;
    };

    return candidates.sort((a, b) => score(b) - score(a))[0] || null;
  }

  function fillPrompt(text) {
    const field = findPromptField();
    if (!field) {
      throw new Error("کادر پرامپت پیدا نشد؛ یک پروژه باز کنید و دوباره امتحان کنید.");
    }

    field.focus();

    if (field instanceof HTMLTextAreaElement || field instanceof HTMLInputElement) {
      const proto = field instanceof HTMLTextAreaElement
        ? HTMLTextAreaElement.prototype
        : HTMLInputElement.prototype;
      const setter = Object.getOwnPropertyDescriptor(proto, "value")?.set;

      if (setter) setter.call(field, text);
      else field.value = text;

      field.dispatchEvent(new InputEvent("input", {
        bubbles: true,
        inputType: "insertText",
        data: text
      }));
      field.dispatchEvent(new Event("change", { bubbles: true }));
      return;
    }

    const doc = field.ownerDocument;
    doc.execCommand("selectAll", false);
    doc.execCommand("insertText", false, text);
    field.dispatchEvent(new InputEvent("input", {
      bubbles: true,
      inputType: "insertText",
      data: text
    }));
  }

  function base64ToFile(base64, mimeType, fileName) {
    const binary = atob(base64);
    const bytes = new Uint8Array(binary.length);

    for (let i = 0; i < binary.length; i++) {
      bytes[i] = binary.charCodeAt(i);
    }

    const extension = mimeType.includes("jpeg")
      ? "jpg"
      : (mimeType.split("/")[1] || "png");

    return new File([bytes], fileName + "." + extension, { type: mimeType });
  }

  function pasteImageIntoPrompt(file) {
    const field = findPromptField();
    if (!field) {
      throw new Error("کادر پرامپت پیدا نشد؛ یک پروژه Google Flow باز کنید.");
    }

    field.focus();

    const transfer = new DataTransfer();
    transfer.items.add(file);

    try {
      const pasteEvent = new ClipboardEvent("paste", {
        bubbles: true,
        cancelable: true,
        clipboardData: transfer
      });
      field.dispatchEvent(pasteEvent);
    } catch (_) {}

    return { field };
  }

  async function insertImageAndPrompt(base64, mimeType, fileName, prompt) {
    // Always enter the prompt; paste a reference image only when one was selected.
    fillPrompt(prompt || "");
    if (base64) {
      const file = base64ToFile(
        base64,
        mimeType || "image/png",
        fileName || "alikave-reference-image"
      );
      pasteImageIntoPrompt(file);
    }
    return true;
  }

  chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
    if (message?.type !== "ALI_FLOW_INSERT") return;

    (async () => {
      try {
        await insertImageAndPrompt(
          message.imageBase64,
          message.mimeType || "image/png",
          message.fileName || "alikave-reference-image",
          message.prompt || ""
        );
        sendResponse({ ok: true });
      } catch (error) {
        sendResponse({
          ok: false,
          error: error.message || "ارسال اطلاعات ناموفق بود."
        });
      }
    })();

    return true;
  });
})();