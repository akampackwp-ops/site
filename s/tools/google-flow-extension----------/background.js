const FLOW_URL_PATTERNS = [
  "https://labs.google/fx/tools/flow*",
  "https://flow.google.com/*"
];

function toBase64(arrayBuffer) {
  const bytes = new Uint8Array(arrayBuffer);
  let binary = "";
  const chunkSize = 0x8000;

  for (let i = 0; i < bytes.length; i += chunkSize) {
    binary += String.fromCharCode(...bytes.subarray(i, i + chunkSize));
  }

  return btoa(binary);
}

async function sendToFlowTab(tabId, payload) {
  try {
    return await chrome.tabs.sendMessage(tabId, payload);
  } catch (error) {
    const message = String(error?.message || error || "");
    if (!/receiving end does not exist|could not establish connection|no receiver/i.test(message)) {
      throw error;
    }

    // The Flow tab may have been opened before the extension was installed/reloaded.
    await chrome.scripting.executeScript({
      target: { tabId },
      files: ["flow-content.js"]
    });

    await new Promise(resolve => setTimeout(resolve, 150));
    return await chrome.tabs.sendMessage(tabId, payload);
  }
}

chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
  if (message?.type !== "ALI_FLOW_SEND") return;

  (async () => {
    try {
      const prompt = String(message.prompt || "");
      const imageUrls = Array.isArray(message.imageUrls) ? message.imageUrls.map(String).filter(Boolean).slice(0, 4) : (message.imageUrl ? [String(message.imageUrl)] : []);
      if (!imageUrls.length) throw new Error("آدرس تصویر در پنل مشخص نشده است.");
      const images = [];
      for (const imageUrl of imageUrls) {
        const panelUrl = sender?.tab?.url || "";
        const resolvedImageUrl = /^https?:\/\//i.test(imageUrl) ? imageUrl : (panelUrl ? new URL(imageUrl, panelUrl).href : imageUrl);
        const imageResponse = await fetch(resolvedImageUrl, { cache: "no-store", credentials: "include" });
        if (!imageResponse.ok) throw new Error("دریافت تصویر از هاست ناموفق بود: " + imageResponse.status);
        const imageBlob = await imageResponse.blob();
        if (!imageBlob.type.startsWith("image/")) throw new Error("یکی از آدرس‌ها فایل تصویر برنگرداند.");
        images.push({ imageBase64: toBase64(await imageBlob.arrayBuffer()), mimeType: imageBlob.type, fileName: "alikave-reference-" + (images.length + 1) });
      }

      const tabs = await chrome.tabs.query({ url: FLOW_URL_PATTERNS });
      if (!tabs.length) {
        throw new Error("ابتدا Google Flow را در یک تب باز کنید و وارد یک پروژه شوید.");
      }

      const targetTab = tabs.sort((a, b) => (b.lastAccessed || 0) - (a.lastAccessed || 0))[0];
      const result = await sendToFlowTab(targetTab.id, {
        type: "ALI_FLOW_INSERT",
        prompt,
        images
      });

      if (!result?.ok) throw new Error(result?.error || "ارسال به Google Flow ناموفق بود.");

      await chrome.tabs.update(targetTab.id, { active: true });
      sendResponse({ ok: true });
    } catch (error) {
      sendResponse({ ok: false, error: error.message || "خطای نامشخص" });
    }
  })();

  return true;
});
