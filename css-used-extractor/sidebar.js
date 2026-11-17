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

// This function is serialized and executed inside the inspected page.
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

  function selectorTouchesScope(selector) {
    // Pseudo-elements cannot be queried; dynamic state pseudo-classes are
    // relaxed so hover/focus/active rules are not lost when inactive.
    const testSelector = selector
      .replace(/::[\\w-]+(?:\\([^)]*\\))?/g, "")
      .replace(/:(hover|focus|focus-visible|focus-within|active|visited|link|target|checked|disabled|enabled|required|optional|valid|invalid|read-only|read-write)\\b/g, "");
    try {
      const nodes = document.querySelectorAll(testSelector || "*");
      for (const node of nodes) {
        if (inSubtree(node) || isAncestor(node)) return true;
      }
    } catch (_) {
      // Invalid/unsupported selectors are ignored rather than aborting extraction.
    }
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
        const selectors = splitSelectors(rule.selectorText);
        const relevant = selectors.filter(selectorTouchesScope);
        if (relevant.length) {
          const cssText = rule.cssText;
          chunks.push(cssText);
          ruleCount++;
          try {
            for (const selector of relevant) {
              const relaxed = selector
                .replace(/::[\\w-]+(?:\\([^)]*\\))?/g, "")
                .replace(/:(hover|focus|focus-visible|focus-within|active|visited|link|target|checked|disabled|enabled|required|optional|valid|invalid|read-only|read-write)\\b/g, "");
              document.querySelectorAll(relaxed || "*").forEach(node => {
                if (inSubtree(node)) matchedElements.add(node);
              });
            }
          } catch (_) {}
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
          chunks.push(header + " {\\n" + nested.join("\\n") + "\\n}");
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
      if (chunks.length) add(chunks.join("\\n"), source);
    } catch (_) {
      if (sheet.href) inaccessible.push(sheet.href);
    }
  }

  const inlineNodes = Array.from(root.querySelectorAll("[style]"));
  if (root.hasAttribute("style")) inlineNodes.unshift(root);
  for (const node of inlineNodes) {
    add("/* inline style attribute: " + node.tagName.toLowerCase() + " */\\n" +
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
      if (chunks.length) add(chunks.join("\\n"), item.url);
    } catch (error) {
      warnings.push("Could not parse " + item.url + ": " + String(error));
    }
  }

  // Include font-face declarations when a selected rule uses a font family.
  const cssText = outputRules.join("\\n\\n");
  const usedFonts = new Set();
  for (const match of cssText.matchAll(/font-family\\s*:\\s*([^;}]+)/gi)) {
    match[1].split(",").forEach(font => usedFonts.add(font.trim().replace(/^["']|["']$/g, "").toLowerCase()));
  }
  if (usedFonts.size) {
    const allSheets = Array.from(document.styleSheets);
    for (const sheet of allSheets) {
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
    css: outputRules.join("\\n\\n"),
    ruleCount,
    matchedElements: matchedElements.size,
    sourceCount: sources.size,
    inaccessible: Array.from(new Set(inaccessible)),
    warnings,
    selected: root.tagName.toLowerCase() + (root.id ? "#" + root.id : "") +
      (root.classList.length ? "." + Array.from(root.classList).join(".") : "")
  };
}

extractButton.addEventListener("click", () => {
  extractButton.disabled = true;
  status.textContent = "Scanning stylesheets...";
  const expression = "(" + pageExtractor.toString() + ")([])";
  chrome.devtools.inspectedWindow.eval(expression, { useContentScriptContext: false }, (initial, exceptionInfo) => {
    if (exceptionInfo) {
      setResult("", "Extraction failed: " + (exceptionInfo.description || "Could not inspect the selected element."));
      extractButton.disabled = false;
      return;
    }
    if (initial?.error) {
      setResult("", initial.error);
      extractButton.disabled = false;
      return;
    }
    const urls = initial?.inaccessible || [];
    if (!urls.length) return finish(initial);
    status.textContent = "Reading " + urls.length + " cross-origin stylesheet(s)...";
    chrome.runtime.sendMessage({ type: "FETCH_CSS", urls }, (fetched) => {
      if (chrome.runtime.lastError) {
        initial.warnings = (initial.warnings || []).concat(chrome.runtime.lastError.message);
        return finish(initial);
      }
      const expressionWithFetched = "(" + pageExtractor.toString() + ")(" + JSON.stringify(fetched || []) + ")";
      chrome.devtools.inspectedWindow.eval(expressionWithFetched, { useContentScriptContext: false }, (result, error) => {
        if (error) {
          initial.warnings = (initial.warnings || []).concat(error.description || "Could not process external CSS.");
          finish(initial);
        } else finish(result || initial);
      });
    });
  });
});

function finish(result) {
  const warnings = result.warnings?.length ? "\\nWarnings: " + result.warnings.join(" | ") : "";
  setResult(result.css || "", "Selected: " + result.selected +
    "\\nRules: " + result.ruleCount + " | Matched elements: " + result.matchedElements +
    " | Sources: " + result.sourceCount + warnings);
  extractButton.disabled = false;
}

copyButton.addEventListener("click", async () => {
  try {
    await navigator.clipboard.writeText(output.value);
    status.textContent += "\\nCopied to clipboard.";
  } catch (_) {
    output.focus(); output.select(); document.execCommand("copy");
    status.textContent += "\\nCopied (fallback).";
  }
});

downloadButton.addEventListener("click", () => {
  const blob = new Blob([output.value], { type: "text/css;charset=utf-8" });
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url; link.download = "selected-section.css"; link.click();
  URL.revokeObjectURL(url);
});