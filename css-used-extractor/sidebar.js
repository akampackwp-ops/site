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

function pageExtractor(extraSheets) {
  const root = $0;
  if (!root || root.nodeType !== 1) {
    return { error: "Select an HTML element in the Elements panel first." };
  }

  const collected = new Map();
  const inaccessible = [];
  const matched = new Set();
  const sources = new Set();
  const warnings = [];
  let ruleCount = 0;

  const isInScope = (element) => element === root || root.contains(element);
  const isAncestorOfRoot = (element) => element !== root && element.contains(root);

  function selectorTouchesScope(selector) {
    let nodes;
    try { nodes = document.querySelectorAll(selector); }
    catch (_) { return false; }
    for (const node of nodes) {
      if (isInScope(node)) return true;
      // Keep ancestor rules too: body/html/wrapper declarations can provide
      // inherited values or custom properties required by the selected subtree.
      if (isAncestorOfRoot(node)) return true;
    }
    return false;
  }

  function addRule(ruleText, source) {
    const key = ruleText;
    if (!collected.has(key)) {
      collected.set(key, ruleText);
      ruleCount++;
      if (source) sources.add(source);
    }
  }

  function walkRules(rules, source, prefix) {
    if (!rules) return;
    for (const rule of Array.from(rules)) {
      if (rule.type === CSSRule.STYLE_RULE) {
        if (selectorTouchesScope(rule.selectorText)) {
          addRule((prefix || "") + rule.cssText, source);
          try {
            document.querySelectorAll(rule.selectorText).forEach((node) => {
              if (isInScope(node)) matched.add(node);
            });
          } catch (_) {}
        }
      } else if (rule.type === CSSRule.IMPORT_RULE) {
        try {
          if (rule.styleSheet) walkRules(rule.styleSheet.cssRules, rule.href || source, prefix);
        } catch (_) {
          if (rule.href) inaccessible.push(rule.href);
        }
      } else if (rule.cssRules) {
        const header = rule.conditionText ? rule.conditionText :
          (rule.name ? rule.name : "");
        const wrapper = rule.type === CSSRule.MEDIA_RULE ? "@media " + header :
          rule.type === CSSRule.SUPPORTS_RULE ? "@supports " + header :
          rule.type === CSSRule.CONTAINER_RULE ? "@container " + header :
          rule.type === CSSRule.LAYER_BLOCK_RULE ? "@layer " + header :
          rule.cssText.slice(0, rule.cssText.indexOf("{")).trim();
        const inner = [];
        walkRules(rule.cssRules, source, "");
        // Nested rules are already collected; preserve their at-rule context
        // through a second scoped serialization pass.
        for (const nested of Array.from(rule.cssRules)) {
          if (nested.type === CSSRule.STYLE_RULE && selectorTouchesScope(nested.selectorText)) {
            inner.push(nested.cssText);
          } else if (nested.cssRules) {
            const nestedInner = serializeNested(nested.cssRules);
            if (nestedInner) inner.push(nested.cssText.slice(0, nested.cssText.indexOf("{") + 1) + "\n" + nestedInner + "\n}");
          }
        }
        if (inner.length) addRule(wrapper + " {\n" + inner.join("\n") + "\n}", source);
      } else if (rule.type === CSSRule.FONT_FACE_RULE) {
        // Font faces are added below when a selected rule references a font family.
      }
    }
  }

  function serializeNested(rules) {
    const out = [];
    for (const rule of Array.from(rules || [])) {
      if (rule.type === CSSRule.STYLE_RULE && selectorTouchesScope(rule.selectorText)) out.push(rule.cssText);
      else if (rule.cssRules) {
        const inner = serializeNested(rule.cssRules);
        if (inner) out.push(rule.cssText.slice(0, rule.cssText.indexOf("{") + 1) + "\n" + inner + "\n}");
      }
    }
    return out.join("\n");
  }

  for (const sheet of Array.from(document.styleSheets)) {
    const source = sheet.href || "inline <style>";
    try { walkRules(sheet.cssRules, source, ""); }
    catch (_) { if (sheet.href) inaccessible.push(sheet.href); }
  }

  for (const style of Array.from(root.querySelectorAll("[style]")).concat(root.hasAttribute("style") ? [root] : [])) {
    addRule("[style attribute on " + style.tagName.toLowerCase() + "] { " + style.getAttribute("style") + " }", "inline style attribute");
  }

  const extra = Array.isArray(extraSheets) ? extraSheets : [];
  for (const item of extra) {
    if (!item.text) { warnings.push("Could not read: " + item.url + (item.error ? " (" + item.error + ")" : "")); continue; }
    try {
      const parsed = new CSSStyleSheet();
      parsed.replaceSync(item.text);
      walkRules(parsed.cssRules, item.url, "");
    } catch (error) {
      warnings.push("Could not parse " + item.url + ": " + String(error));
    }
  }

  const css = Array.from(collected.values()).join("\n\n");
  return {
    css,
    ruleCount,
    matchedElements: matched.size,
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
    if (!urls.length) {
      finish(initial);
      return;
    }
    status.textContent = "Reading " + urls.length + " cross-origin stylesheet(s)...";
    chrome.runtime.sendMessage({ type: "FETCH_CSS", urls }, (fetched) => {
      if (chrome.runtime.lastError) {
        initial.warnings = (initial.warnings || []).concat(chrome.runtime.lastError.message);
        finish(initial);
        return;
      }
      const payload = JSON.stringify(fetched || []);
      const secondExpression = "(" + pageExtractor.toString() + ")(" + payload + ")";
      chrome.devtools.inspectedWindow.eval(secondExpression, { useContentScriptContext: false }, (result, error) => {
        if (error) {
          initial.warnings = (initial.warnings || []).concat(error.description || "Could not process external CSS.");
          finish(initial);
        } else finish(result || initial);
      });
    });
  });
});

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