(() => {
  if (window.__aliFlowBridgeInstalled) return;
  window.__aliFlowBridgeInstalled = true;

  window.addEventListener("message", (event) => {
    if (event.source !== window || event.origin !== location.origin) return;
    if (event.data?.type !== "ALI_FLOW_SEND") return;

    chrome.runtime.sendMessage({
      type: "ALI_FLOW_SEND",
      prompt: String(event.data.prompt || ""),
      imageUrls: Array.isArray(event.data.imageUrls) ? event.data.imageUrls.map(String).filter(Boolean).slice(0, 4) : (event.data.imageUrl ? [String(event.data.imageUrl)] : [])
    }, (response) => {
      const runtimeError = chrome.runtime.lastError;
      window.postMessage({
        type: "ALI_FLOW_RESULT",
        ok: !runtimeError && Boolean(response?.ok),
        error: runtimeError?.message || response?.error || ""
      }, location.origin);
    });
  });
})();