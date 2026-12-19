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

chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
  if (message?.type !== "ALI_FLOW_SEND") return;

  (async () => {
    try {
      const prompt = String(message.prompt || "");
      const imageUrl = String(message.imageUrl || "");

      let imagePayload = {};
      if (imageUrl) {
        // Fetch the selected reference image when one is available.
        const imageResponse = await fetch(imageUrl, { cache: "no-store" });
        if (!imageResponse.ok) {
          throw new Error("دریافت تصویر از هاست ناموفق بود: " + imageResponse.status);
        }

        const imageBlob = await imageResponse.blob();
        if (!imageBlob.type.startsWith("image/")) {
          throw new Error("آدرس انتخاب‌شده فایل تصویر برنگرداند.");
        }

        imagePayload = {
          imageBase64: toBase64(await imageBlob.arrayBuffer()),
          mimeType: imageBlob.type,
          fileName: "alikave-reference-image"
        };
      }

      const tabs = await chrome.tabs.query({ url: FLOW_URL_PATTERNS });
      if (!tabs.length) {
        throw new Error("ابتدا Google Flow را در یک تب باز کنید و وارد یک پروژه شوید.");
      }

      const targetTab = tabs.sort(
        (a, b) => (b.lastAccessed || 0) - (a.lastAccessed || 0)
      )[0];

      const result = await chrome.tabs.sendMessage(targetTab.id, {
        type: "ALI_FLOW_INSERT",
        prompt,
        ...imagePayload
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