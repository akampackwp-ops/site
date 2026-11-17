const extractButton = document.getElementById("extract");
const copyButton = document.getElementById("copy");
const downloadButton = document.getElementById("download");
const output = document.getElementById("output");
const status = document.getElementById("status");

function setResult(css, details) {
  output.value = css || "";
  copyButton.disabled = !css;
  downloadButton.disabled = !css;
  status.textContent = details;
}

// Runs inside the inspected page, where DevTools exposes the selected node as $0.
function pageExtractor(extraSheets) {
  const root = $0;
  if (!root || root.nodeType !== 1) return { error: "Select an HTML element in the Elements panel first." };

  const inaccessible = [];
  const warnings = [];
  const sources = new Set();
  const matchedElements = new Set();
  const outputRules = [];
  const seen = new Set();
  let ruleCount = 0;

  const inSubtree = (node) => node === root || root.contains(node);
  const isAncestor = (node) => node !== root && node.contains(root);

  function splitSelectors(text) {
    const parts = [];
    let start = 0, depth = 0, quote = "";
    for (let i = 0; i < text.length; i++) {
      const c = text[i];
      if (quote) {
        if (c === quote && text[i - 1] !== "\\") quote = "";
      } else if (c === '"' || c === "'") quote = c;
      else if (c === "(" || c === "[") depth++;
      else if (c === ")" || c === "]") depth--;
      else if (c === "," && depth === 0) {
        parts.push(text.slice(start, i).trim());
        start = i + 1;
      }
    }
    parts.push(text.slice(start).trim());
    return parts.filter(Boolean);
  }

  function relaxSelector(selector) {
    return selector
      .replace(/::[\w-]+(?:\([^)]*\))?/g, "")
      .replace(/:(hover|focus|focus-visible|focus-within|active|visited|link|target|checked|disabled|enabled|required|optional|valid|invalid|read-only|read-write)\b/g, "");
  }

  function selectorTouchesScope(selector) {
    const testSelector = relaxSelector(selector);
    try {
      for (const node of document.querySelectorAll(testSelector || "*")) {
        // Keep matching descendants and matching ancestors such as html/body
        // and layout wrappers: their inherited values and custom properties matter.
        if (inSubtree(node) || isAncestor(node)) return true;
      }
    } catch (_) {}
    return false;
  }

  function add(text, source) {
    const key = text.trim();
    if (!key || seen.has(key)) return;
    seen.add(key);
    outputRules.push(key);
    if (source) sources.add(source);
  }

  function collect(rules, source) {
    const chunks = [];
    for (const rule of Array.from(rules || [])) {
      if (rule.type === CSSRule.STYLE_RULE) {
        const relevant = splitSelectors(rule.selectorText).filter(selectorTouchesScope);
        if (relevant.length) {
          chunks.push(rule.cssText);
          ruleCount++;
          for (const selector of relevant) {
            try {
              document.querySelectorAll(relaxSelector(selector) || "*").forEach(node => {
                if (inSubtree(node)) matchedElements.add(node);
              });
            } catch (_) {}
          }
        }
      } else if (rule.type === CSSRule.IMPORT_RULE) {
        try {
          if (rule.styleSheet) chunks.push(...collect(rule.styleSheet.cssRules, rule.href || source));
        } catch (_) {
          if (rule.href) inaccessible.push(rule.href);
        }
      } else if (rule.cssRules) {
        const nested = collect(rule.cssRules, source);
        if (nested.length) {
          const open = rule.cssText.indexOf("{");
          const header = open >= 0 ? rule.cssText.slice(0, open).trim() : "@media all";
          chunks.push(header + " {\n" + nested.join("\n") + "\n}");
        }
      }
    }
    if (chunks.length && source) sources.add(source);
    return chunks;
  }

  for (const sheet of Array.from(document.styleSheets)) {
    const source = sheet.href || "inline <style>";
    try {
      const chunks = collect(sheet.cssRules, source);
      if (chunks.length) add(chunks.join("\n"), source);
    } catch (_) {
      if (sheet.href) inaccessible.push(sheet.href);
    }
  }

  // Inline styles on the selected subtree and all its ancestors (including body/html).
  const inlineNodes = new Set();
  for (let node = root; node && node.nodeType === 1; node = node.parentElement) {
    if (node.hasAttribute("style")) inlineNodes.add(node);
  }
  root.querySelectorAll("[style]").forEach(node => inlineNodes.add(node));
  for (const node of inlineNodes) {
    add("/* inline style attribute: " + node.tagName.toLowerCase() + " */\n" +
      node.tagName.toLowerCase() + " { " + node.getAttribute("style") + " }", "inline style attribute");
  }

  for (const item of (Array.isArray(extraSheets) ? extraSheets : [])) {
    if (!item.text) {
      warnings.push("Could not read " + item.url + (item.error ? ": " + item.error : ""));
      continue;
    }
    try {
      const parsed = new CSSStyleSheet();
      parsed.replaceSync(item.text);
      const chunks = collect(parsed.cssRules, item.url);
      if (chunks.length) add(chunks.join("\n"), item.url);
    } catch (error) {
      warnings.push("Could not parse " + item.url + ": " + String(error));
    }
  }

  // Include matching @font-face definitions used by the extracted declarations.
  const cssBeforeFonts = outputRules.join("\n\n");
  const usedFonts = new Set();
  for (const match of cssBeforeFonts.matchAll(/font-family\s*:\s*([^;}]+)/gi)) {
    match[1].split(",").forEach(font => usedFonts.add(font.trim().replace(/^["']|["']$/g, "").toLowerCase()));
  }
  if (usedFonts.size) {
    for (const sheet of Array.from(document.styleSheets)) {
      try {
        const scanFonts = (rules) => {
          for (const rule of Array.from(rules || [])) {
            if (rule.type === CSSRule.FONT_FACE_RULE) {
              const family = rule.style.getPropertyValue("font-family").trim().replace(/^["']|["']$/g, "").toLowerCase();
              if (usedFonts.has(family)) add(rule.cssText, sheet.href || "inline <style>");
            } else if (rule.cssRules) scanFonts(rule.cssRules);
          }
        };
        scanFonts(sheet.cssRules);
      } catch (_) {}
    }
  }

  return {
    css: outputRules.join("\n\n"),
    ruleCount,
    matchedElements: matchedElements.size,
    sourceCount: sources.size,
    inaccessible: Array.from(new Set(inaccessible)),
    warnings,
    selected: root.tagName.toLowerCase() + (root.id ? "#" + root.id : "") +
      (root.classList.length ? "." + Array.from(root.classList).join(".") : "")
  };
}

extractButton.addEventListener("click", requestExtraction);

let extractionInProgress = false;
let extractionQueued = false;

function requestExtraction() {
  if (extractionInProgress) {
    extractionQueued = true;
    return;
  }
  extractionInProgress = true;
  extractButton.disabled = true;
  status.textContent = "Element selected — extracting CSS automatically...";
  runExtraction();
}

function runExtraction() {
  const expression = "(" + pageExtractor.toString() + ")([])";
  chrome.devtools.inspectedWindow.eval(expression, { useContentScriptContext: false }, (initial, exceptionInfo) => {
    if (exceptionInfo) {
      setResult("", "Extraction failed: " + (exceptionInfo.description || "Could not inspect the selected element."));
      finishAuto();
      return;
    }
    if (initial?.error) {
      setResult("", initial.error);
      finishAuto();
      return;
    }
    const urls = initial?.inaccessible || [];
    if (!urls.length) {
      finish(initial);
      finishAuto();
      return;
    }
    status.textContent = "Reading " + urls.length + " cross-origin stylesheet(s)...";
    chrome.runtime.sendMessage({ type: "FETCH_CSS", urls }, (fetched) => {
      if (chrome.runtime.lastError) {
        initial.warnings = (initial.warnings || []).concat(chrome.runtime.lastError.message);
        finish(initial);
        finishAuto();
        return;
      }
      const expressionWithFetched = "(" + pageExtractor.toString() + ")(" + JSON.stringify(fetched || []) + ")";
      chrome.devtools.inspectedWindow.eval(expressionWithFetched, { useContentScriptContext: false }, (result, error) => {
        if (error) {
          initial.warnings = (initial.warnings || []).concat(error.description || "Could not process external CSS.");
          finish(initial);
        } else finish(result || initial);
        finishAuto();
      });
    });
  });
}

function finishAuto() {
  extractionInProgress = false;
  extractButton.disabled = false;
  if (extractionQueued) {
    extractionQueued = false;
    requestExtraction();
  }
}

chrome.runtime.onMessage.addListener((message) => {
  if (message?.type === "CSS_USED_SELECTION_CHANGED") requestExtraction();
});

// Extract the current Elements-panel selection as soon as the sidebar opens.
requestExtraction();

function finish(result) {
  const warnings = result.warnings?.length ? "\nWarnings: " + result.warnings.join(" | ") : "";
  setResult(result.css || "", "Selected: " + result.selected +
    "\nRules: " + result.ruleCount + " | Matched elements: " + result.matchedElements +
    " | Sources: " + result.sourceCount + warnings);
  extractButton.disabled = false;
}

copyButton.addEventListener("click", async () => {
  try {
    await navigator.clipboard.writeText(output.value);
    status.textContent += "\nCopied to clipboard.";
  } catch (_) {
    output.focus(); output.select(); document.execCommand("copy");
    status.textContent += "\nCopied (fallback).";
  }
});

downloadButton.addEventListener("click", () => {
  const blob = new Blob([output.value], { type: "text/css;charset=utf-8" });
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url; link.download = "selected-section.css"; link.click();
  URL.revokeObjectURL(url);
});