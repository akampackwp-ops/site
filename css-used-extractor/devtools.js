chrome.devtools.panels.elements.createSidebarPane("CSS Used", (pane) => {
  pane.setPage("sidebar.html");
});

chrome.devtools.panels.elements.onSelectionChanged.addListener(() => {
  chrome.runtime.sendMessage({ type: "CSS_USED_SELECTION_CHANGED" });
});