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

  function findUploadMediaButton() {
    const candidates = all('button,[role="button"],label,[data-state]').filter(visible);
    const score = el => {
      const text = [
        el.innerText,
        el.textContent,
        el.getAttribute("aria-label"),
        el.getAttribute("title"),
        el.getAttribute("data-tooltip"),
        el.getAttribute("data-testid")
      ].filter(Boolean).join(" ").replace(/\s+/g, " ").trim().toLowerCase();

      if (/upload\s+media|upload\s+image|add\s+image|add\s+media|add\s+assets|upload\s+assets|بارگذاری رسانه|بارگذاری تصویر|افزودن تصویر/.test(text)) return 100;
      if (/attach|reference|asset|image|media|upload|add\s+file/.test(text)) return 20;
      return 0;
    };
    return candidates
      .map(el => ({ el, score: score(el) }))
      .filter(item => item.score > 0)
      .sort((a, b) => b.score - a.score)[0]?.el || null;
  }

  async function waitForFileInput(timeout = 5000) {
    const started = Date.now();
    while (Date.now() - started < timeout) {
      const input = all('input[type="file"]').find(el => !el.disabled);
      if (input) return input;
      await wait(100);
    }
    throw new Error('ورودی انتخاب تصویر در Google Flow پیدا نشد. داخل یک پروژه، بخش افزودن تصویر یا Assets را باز کنید.');
  }

  async function uploadReferenceFiles(files) {
    // Some Flow versions keep the file input in the DOM without a visible upload button.
    let input = all('input[type="file"]').find(el => !el.disabled);

    if (!input) {
      const uploadButton = findUploadMediaButton();
      if (!uploadButton) {
        throw new Error('بخش افزودن تصویر در Google Flow پیدا نشد. مطمئن شوید داخل پروژه هستید و کادر ساخت تصویر باز است.');
      }
      uploadButton.click();
      input = await waitForFileInput();
    }

    const transfer = new DataTransfer();
    files.forEach(file => transfer.items.add(file));
    input.files = transfer.files;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
    await wait(500);
  }

  async function insertImagesAndPrompt(images, prompt) {
    if (!Array.isArray(images) || !images.length) {
      throw new Error("هیچ تصویری برای ارسال دریافت نشد.");
    }
    const files = images.map((image, index) => {
      const item = image || {};
      return base64ToFile(
        item.imageBase64,
        item.mimeType || "image/png",
        item.fileName || ("alikave-reference-" + (index + 1))
      );
    });
    await uploadReferenceFiles(files);
    fillPrompt(prompt || "");
    return true;
  }

  chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
    if (message?.type !== "ALI_FLOW_INSERT") return;
    (async () => {
      try {
        const images = Array.isArray(message.images) ? message.images : (message.imageBase64 ? [{ imageBase64: message.imageBase64, mimeType: message.mimeType, fileName: message.fileName }] : []);
        await insertImagesAndPrompt(images, message.prompt || "");
        sendResponse({ ok: true });
      } catch (error) {
        sendResponse({ ok: false, error: error.message || "ارسال اطلاعات ناموفق بود." });
      }
    })();
    return true;
  });
})();