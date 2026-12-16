chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
  if ((message?.type !== "FETCH_CSS" && message?.type !== "FETCH_RESOURCES") || !Array.isArray(message?.urls)) return;
  Promise.all(message.urls.map(async (url) => {
    try {
      const response = await fetch(url, { credentials: "include" });
      if (!response.ok) throw new Error("HTTP " + response.status);
      return { url, text: await response.text() };
    } catch (error) {
      return { url, error: String(error) };
    }
  })).then(sendResponse);
  return true;
});