"""Optional real-browser responsive audit using Playwright Chromium; read-only."""
from __future__ import annotations
import json
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import urlparse

VIEWPORTS = {
    "desktop": {"width": 1440, "height": 1000},
    "tablet": {"width": 768, "height": 1024},
    "mobile": {"width": 390, "height": 844},
}
LAZY_LOAD_WARMUP_SCRIPT = r"""
async () => {
  const originalX = window.scrollX, originalY = window.scrollY;
  const maxY = Math.max(0, document.documentElement.scrollHeight - innerHeight);
  const step = Math.max(240, Math.floor(innerHeight * 0.75));
  for (let y = 0; y < maxY; y += step) {
    window.scrollTo(0, y);
    await new Promise(resolve => setTimeout(resolve, 80));
  }
  window.scrollTo(0, maxY);
  await new Promise(resolve => setTimeout(resolve, 180));
  const imageCount = document.images.length;
  const loaded = Array.from(document.images).filter(img => img.complete && img.naturalWidth > 0).length;
  const pending = Array.from(document.images).filter(img => !img.complete).length;
  window.scrollTo(originalX, originalY);
  await new Promise(resolve => setTimeout(resolve, 120));
  return {image_count:imageCount, loaded_images:loaded, pending_images:pending, scroll_restored:window.scrollY===originalY};
}
"""

SNAPSHOT_SCRIPT = r"""
() => {
  const round = n => Math.round(n * 100) / 100;
  const rect = el => { const r = el.getBoundingClientRect(); return {
    x: round(r.x), y: round(r.y), width: round(r.width), height: round(r.height),
    top: round(r.top), right: round(r.right), bottom: round(r.bottom), left: round(r.left)
  }; };
  const describe = el => ({
    tag: el.tagName.toLowerCase(), id: el.id || "",
    classes: Array.from(el.classList || []).slice(0, 12),
    text: (el.innerText || el.textContent || "").replace(/\s+/g, " ").trim().slice(0, 180),
    rect: rect(el), scrollWidth: el.scrollWidth, clientWidth: el.clientWidth,
    scrollHeight: el.scrollHeight, clientHeight: el.clientHeight,
    overflowX: getComputedStyle(el).overflowX,
    overflowY: getComputedStyle(el).overflowY,
    fontFamily: getComputedStyle(el).fontFamily,
    fontSize: getComputedStyle(el).fontSize,
    lineHeight: getComputedStyle(el).lineHeight,
    display: getComputedStyle(el).display,
    position: getComputedStyle(el).position
  });
  const cssEvidence = el => {
    const relevant = ["overflow","overflow-x","overflow-y","height","min-height","max-height",
      "width","min-width","max-width","line-height","font-size","font-family","font-weight",
      "color","background-color","direction","writing-mode","text-align","white-space",
      "text-overflow","-webkit-line-clamp","padding","padding-top","padding-bottom",
      "padding-left","padding-right","position","z-index","inset","top","right","bottom","left",
      "margin","display","transform","box-sizing","flex","flex-basis","flex-grow","flex-shrink",
      "grid-template-columns","grid-template-rows","gap","align-items","justify-content"];
    const computed = getComputedStyle(el);
    const computedValues = {};
    for (const prop of relevant) {
      const value = computed.getPropertyValue(prop);
      if (value) computedValues[prop] = value.trim();
    }
    const matches = [];
    let sourceOrder = 0;
    let inaccessibleStylesheets = 0;
    const walk = (rules, source, sheetIndex, trail) => {
      for (let i=0; i<rules.length && matches.length<24; i++) {
        const rule=rules[i];
        const order = sourceOrder++;
        if (rule.selectorText && rule.style) {
          let matched=false;
          try { matched=el.matches(rule.selectorText); } catch (_) {}
          if (!matched) continue;
          const declarations=[];
          for (const prop of relevant) {
            const value=rule.style.getPropertyValue(prop);
            if(value) declarations.push({
              property:prop,value:value.trim(),
              important:rule.style.getPropertyPriority(prop)==="important",
              computedValue:computed.getPropertyValue(prop).trim() || null
            });
          }
          if(declarations.length) matches.push({
            source,stylesheetIndex:sheetIndex,sourceOrder:order,
            selector:rule.selectorText,context:trail,declarations
          });
        } else if (rule.cssRules) {
          let active=true, conditionStatus="active_or_unconditional";
          try {
            if (rule.media && rule.conditionText) {
              active=window.matchMedia(rule.conditionText).matches;
              conditionStatus=active?"active":"inactive";
            } else if (rule.constructor && rule.constructor.name==="CSSSupportsRule" && rule.conditionText) {
              active=window.CSS && CSS.supports(rule.conditionText);
              conditionStatus=active?"active":"inactive";
            }
          } catch (_) { conditionStatus="unknown"; }
          if(active) walk(rule.cssRules,source,sheetIndex,trail.concat({
            type:rule.constructor?.name||"grouping-rule",
            condition:rule.conditionText||"",
            status:conditionStatus
          }));
        }
      }
    };
    Array.from(document.styleSheets).forEach((sheet,sheetIndex) => {
      try { walk(sheet.cssRules,sheet.href||"inline stylesheet",sheetIndex,[]); }
      catch (_) { inaccessibleStylesheets++; }
    });
    const inline=[];
    if(el.style) for(const prop of relevant) {
      const value=el.style.getPropertyValue(prop);
      if(value) inline.push({
        property:prop,value:value.trim(),
        important:el.style.getPropertyPriority(prop)==="important",
        computedValue:computed.getPropertyValue(prop).trim() || null
      });
    }
    const inheritedProperties = ["color","font-family","font-size","font-weight","line-height",
      "direction","writing-mode","text-align","white-space"];
    const ancestors=[];
    let parent=el.parentElement;
    while(parent && ancestors.length<4) {
      const style=getComputedStyle(parent);
      const values={};
      for(const prop of inheritedProperties) values[prop]=style.getPropertyValue(prop).trim();
      ancestors.push({
        tag:parent.tagName.toLowerCase(),id:parent.id||"",
        classes:Array.from(parent.classList||[]).slice(0,6),
        computedStyle:values
      });
      parent=parent.parentElement;
    }
    return {
      matchedRules:matches,inlineDeclarations:inline,
      computedStyle:computedValues,ancestorComputedStyles:ancestors,
      inaccessibleStylesheets
    };
  };
  const candidates = Array.from(document.querySelectorAll(
    "main, header, footer, section, article, [class*='hero'], [class*='container'], [class*='wrapper'], h1, h2"
  )).slice(0, 250);
  const images = Array.from(document.images).map(img => {
    const s = getComputedStyle(img);
    const box = rect(img);
    const naturalRatio = img.naturalHeight ? round(img.naturalWidth / img.naturalHeight) : null;
    const renderedRatio = box.height ? round(box.width / box.height) : null;
    return {
      src: img.currentSrc || img.src, alt: img.alt || "",
      complete: img.complete, naturalWidth: img.naturalWidth, naturalHeight: img.naturalHeight,
      rect: box, loading: img.loading, objectFit: s.objectFit, objectPosition: s.objectPosition,
      naturalRatio, renderedRatio,
      cropRatioDelta: naturalRatio && renderedRatio ? round(Math.abs(naturalRatio-renderedRatio)) : null
    };
  }).slice(0, 200);
  const textSamples = Array.from(document.querySelectorAll("h1,h2,h3,p,a,button,li,label"))
    .filter(el => (el.innerText || "").trim()).slice(0, 250).map(el => {
      const text = (el.innerText || "").slice(0, 300);
      const rtl = (text.match(/[\u0590-\u08FF]/g) || []).length;
      const latin = (text.match(/[A-Za-z]/g) || []).length;
      const style = getComputedStyle(el);
      return {tag:el.tagName.toLowerCase(), id:el.id||"", classes:Array.from(el.classList||[]).slice(0,8),
        direction:style.direction, lang:el.lang||el.closest("[lang]")?.lang||document.documentElement.lang||"",
        rtlCharacters:rtl, latinCharacters:latin, mixedScript:rtl>0 && latin>0, text:text.replace(/\s+/g," ").trim().slice(0,120)};
    });
  const fontFaces = document.fonts ? Array.from(document.fonts).map(f => ({
    family:f.family, weight:f.weight, style:f.style, status:f.status
  })).slice(0,100) : [];
  const fontChecks = [];
  for (const family of new Set([getComputedStyle(document.body).fontFamily, ...Array.from(document.querySelectorAll("h1,h2,p,button")).slice(0,30).map(el=>getComputedStyle(el).fontFamily)])) {
    const first = (family.split(",")[0]||"").trim().replace(/^['"]|['"]$/g,"");
    if(first) fontChecks.push({family:first, regular:document.fonts ? document.fonts.check('16px "'+first+'"') : null});
  }
  const overflow = Array.from(document.querySelectorAll("body *")).filter(el => {
    const s = getComputedStyle(el);
    return (s.overflowX === "hidden" || s.overflowX === "clip") &&
      (el.scrollWidth > el.clientWidth + 2 || el.scrollHeight > el.clientHeight + 2);
  }).slice(0, 100).map(describe);
  const visible = el => {
    const r=el.getBoundingClientRect(), st=getComputedStyle(el);
    return r.width>0 && r.height>0 && st.display!=="none" && st.visibility!=="hidden" && Number(st.opacity)!==0;
  };
  const textClippingCandidates = Array.from(document.querySelectorAll("h1,h2,h3,h4,p,li,label,button,a"))
    .filter(el => visible(el) && el.clientHeight>0 && el.scrollHeight>el.clientHeight+2 &&
      (["hidden","clip"].includes(getComputedStyle(el).overflowY) || getComputedStyle(el).webkitLineClamp!=="none"))
    .slice(0,100).map(el => ({...describe(el),scrollDifference:el.scrollHeight-el.clientHeight,cssEvidence:cssEvidence(el)}));
  const smallTouchTargets = Array.from(document.querySelectorAll("button,[role=button],input[type=button],input[type=submit],a[role=button],a.button,.btn"))
    .filter(visible).map(el => ({...describe(el),targetWidth:round(el.getBoundingClientRect().width),targetHeight:round(el.getBoundingClientRect().height),cssEvidence:cssEvidence(el)}))
    .filter(x => x.targetWidth<40 || x.targetHeight<40).slice(0,100);
  const controlSelector = "button,[role=button],input[type=button],input[type=submit],a[role=button],a.button,.btn";
  const controls = Array.from(document.querySelectorAll(controlSelector)).filter(visible).slice(0,160);
  const floatingControlOverlaps = [];
  for (const floating of controls.filter(el => ["fixed","sticky"].includes(getComputedStyle(el).position))) {
    const fr=floating.getBoundingClientRect();
    for (const other of controls) {
      if (other===floating || floating.contains(other) || other.contains(floating)) continue;
      const or=other.getBoundingClientRect();
      const w=Math.max(0,Math.min(fr.right,or.right)-Math.max(fr.left,or.left));
      const h=Math.max(0,Math.min(fr.bottom,or.bottom)-Math.max(fr.top,or.top));
      const area=w*h, smaller=Math.min(fr.width*fr.height,or.width*or.height);
      if (smaller>0 && area/smaller>=0.15) floatingControlOverlaps.push({
        floating:{...describe(floating),cssEvidence:cssEvidence(floating)}, other:{...describe(other),cssEvidence:cssEvidence(other)},
        overlapRatio:round(area/smaller), overlapWidth:round(w), overlapHeight:round(h)
      });
      if(floatingControlOverlaps.length>=50) break;
    }
    if(floatingControlOverlaps.length>=50) break;
  }
  const visualElements = Array.from(document.querySelectorAll(
    "main,header,footer,section,article,[class*='hero'],[class*='container'],h1,h2,h3,p,button,a,img,[role=button]"
  )).slice(0, 250);
  const visualRegions = visualElements.map((el, index) => {
    const box = rect(el);
    return {
      ...describe(el),
      documentRect: {x:round(box.x+scrollX), y:round(box.y+scrollY), width:box.width, height:box.height},
      regionIndex: index,
      cssEvidence: index < 120 ? cssEvidence(el) : {matchedRules:[],inlineDeclarations:[]}
    };
  }).filter(item => item.documentRect.width > 0 && item.documentRect.height > 0);
  const root = document.documentElement;
  return {
    url: location.href, title: document.title, lang: root.lang || "",
    direction: getComputedStyle(root).direction,
    viewport: {width: innerWidth, height: innerHeight, devicePixelRatio},
    document: {scrollWidth: root.scrollWidth, clientWidth: root.clientWidth,
      scrollHeight: root.scrollHeight, clientHeight: root.clientHeight},
    horizontalOverflow: root.scrollWidth > root.clientWidth + 2,
    fonts: {status: document.fonts ? document.fonts.status : "unsupported",
      bodyFont: getComputedStyle(document.body).fontFamily,
      bodyFontSize: getComputedStyle(document.body).fontSize, faces:fontFaces, checks:fontChecks},
    sections: candidates.map(describe),
    visualRegions, images, textSamples,
    layoutDiagnostics: {textClippingCandidates, smallTouchTargets, floatingControlOverlaps},
    directionDiagnostics: {rootDirection:getComputedStyle(root).direction, rootLang:root.lang||"",
      rtlSamples:textSamples.filter(x=>x.rtlCharacters>0).length,
      mixedScriptSamples:textSamples.filter(x=>x.mixedScript).length,
      directionMismatches:textSamples.filter(x=>x.rtlCharacters>0 && x.direction==="ltr" && !/[A-Za-z]/.test(x.text)).length},
    brokenImages: images.filter(x => x.complete && x.naturalWidth === 0),
    clippedOverflowCandidates: overflow
  };
}
"""

def _normalize_url(value):
    parsed = urlparse(str(value))
    if parsed.scheme in {"http", "https", "file"}:
        return str(value)
    path = Path(value).expanduser().resolve()
    if not path.is_file():
        raise SystemExit(f"Browser audit target is neither an HTTP(S)/file URL nor an existing HTML file: {value}")
    return path.as_uri()

def summarize_responsive_patterns(snapshots):
    """Group repeated responsive symptoms by stable, conservative element identity."""
    grouped = {}
    for snapshot in snapshots:
        viewport = snapshot.get("name", "unknown")
        layout = snapshot.get("snapshot", {}).get("layoutDiagnostics", {})
        candidates = []
        candidates.extend(("text-clipping-candidate", item, {
            "scroll_difference": item.get("scrollDifference")
        }) for item in layout.get("textClippingCandidates", []))
        candidates.extend(("small-touch-target", item, {
            "width": item.get("targetWidth"), "height": item.get("targetHeight")
        }) for item in layout.get("smallTouchTargets", []))
        candidates.extend(("floating-control-overlap", pair.get("floating", {}), {
            "overlap_ratio": pair.get("overlapRatio"),
            "overlap_width": pair.get("overlapWidth"),
            "overlap_height": pair.get("overlapHeight"),
            "other_element": {
                "id": pair.get("other", {}).get("id", ""),
                "tag": pair.get("other", {}).get("tag", ""),
                "classes": pair.get("other", {}).get("classes", []),
                "text": pair.get("other", {}).get("text", "")[:100],
            },
        }) for pair in layout.get("floatingControlOverlaps", []))
        occurrences = {}
        for kind, element, measurement in candidates:
            element = element or {}
            element_id = str(element.get("id") or "").strip()
            classes = tuple(str(x) for x in element.get("classes", [])[:4])
            tag = str(element.get("tag") or "element")
            text = " ".join(str(element.get("text") or "").split())[:100]
            base = ("id:" + element_id) if element_id else "|".join((tag, ".".join(classes), text))
            occurrences[base] = occurrences.get(base, 0) + 1
            identity = base + ("" if element_id else f"|occurrence:{occurrences[base]}")
            key = (kind, identity)
            entry = grouped.setdefault(key, {
                "kind": kind, "identity": identity,
                "element": {"id": element_id, "tag": tag, "classes": list(classes), "text": text},
                "viewports": [], "measurements": {}, "css_contexts": [],
                "selectors": [], "sources": [],
            })
            if viewport not in entry["viewports"]:
                entry["viewports"].append(viewport)
            entry["measurements"][viewport] = measurement
            evidence = element.get("cssEvidence") or {}
            for rule in evidence.get("matchedRules", [])[:12]:
                for context in rule.get("context", []):
                    condition = context.get("condition")
                    if condition:
                        item = {"viewport": viewport, "condition": condition, "status": context.get("status", "unknown")}
                        if item not in entry["css_contexts"]:
                            entry["css_contexts"].append(item)
                selector = rule.get("selector")
                source = rule.get("source")
                if selector and selector not in entry["selectors"]:
                    entry["selectors"].append(selector)
                if source and source not in entry["sources"]:
                    entry["sources"].append(source)
    patterns = []
    for entry in grouped.values():
        entry["viewport_count"] = len(entry["viewports"])
        entry["scope"] = "multiple_viewports" if len(entry["viewports"]) > 1 else "single_observed_viewport"
        entry["interpretation"] = (
            "The same conservative element identity has a diagnostic signal in multiple captured viewports."
            if len(entry["viewports"]) > 1 else
            "The signal was observed in one captured viewport only; absence elsewhere is not proof of correctness."
        )
        patterns.append(entry)
    return sorted(patterns, key=lambda item: (
        -item["viewport_count"], item["kind"], item["identity"]
    ))


def _section_for_element(element, section_regions):
    """Return the smallest section/article containing an issue element."""
    rect = element.get("documentRect") or element.get("rect") or {}
    try:
        left, top = float(rect.get("x", rect.get("left", 0))), float(rect.get("y", rect.get("top", 0)))
        right = left + float(rect.get("width", 0))
        bottom = top + float(rect.get("height", 0))
    except (TypeError, ValueError):
        return None
    if right <= left or bottom <= top:
        return None
    matches = []
    for region in section_regions:
        box = region.get("documentRect") or region.get("rect") or {}
        try:
            x, y = float(box.get("x", box.get("left", 0))), float(box.get("y", box.get("top", 0)))
            w, h = float(box.get("width", 0)), float(box.get("height", 0))
        except (TypeError, ValueError):
            continue
        if w <= 0 or h <= 0:
            continue
        overlap_w = max(0.0, min(right, x + w) - max(left, x))
        overlap_h = max(0.0, min(bottom, y + h) - max(top, y))
        overlap = overlap_w * overlap_h
        element_area = (right - left) * (bottom - top)
        if overlap > 0 and overlap / element_area >= 0.5:
            matches.append((w * h, region))
    return min(matches, key=lambda pair: pair[0])[1] if matches else None


def summarize_responsive_sections(snapshots):
    """Aggregate element-level responsive findings into their containing sections."""
    grouped = {}
    for snapshot in snapshots:
        viewport = snapshot.get("name", "unknown")
        data = snapshot.get("snapshot", {})
        layout = data.get("layoutDiagnostics", {})
        regions = data.get("visualRegions", [])
        sections = [r for r in regions if str(r.get("tag", "")).lower() in {"section", "article"}]
        candidates = []
        candidates.extend(("text-clipping-candidate", item, {"scroll_difference": item.get("scrollDifference")})
                          for item in layout.get("textClippingCandidates", []))
        candidates.extend(("small-touch-target", item, {"width": item.get("targetWidth"), "height": item.get("targetHeight")})
                          for item in layout.get("smallTouchTargets", []))
        candidates.extend(("floating-control-overlap", pair.get("floating", {}), {
            "overlap_ratio": pair.get("overlapRatio"), "overlap_width": pair.get("overlapWidth"),
            "overlap_height": pair.get("overlapHeight"),
            "other_element": {"id": pair.get("other", {}).get("id", ""),
                             "tag": pair.get("other", {}).get("tag", ""),
                             "classes": pair.get("other", {}).get("classes", [])}
        }) for pair in layout.get("floatingControlOverlaps", []))
        for kind, element, measurement in candidates:
            element = element or {}
            section = _section_for_element(element, sections)
            if not section:
                continue
            sid = str(section.get("id") or "").strip()
            classes = tuple(str(x) for x in section.get("classes", [])[:4])
            section_text = " ".join(str(section.get("text") or "").split())[:100]
            identity = ("id:" + sid) if sid else "|".join((str(section.get("tag", "section")), ".".join(classes), section_text))
            key = identity
            entry = grouped.setdefault(key, {
                "section_identity": identity,
                "section": {"id": sid, "tag": section.get("tag", "section"),
                            "classes": list(classes), "text": section_text},
                "viewports": [], "findings_by_viewport": {}, "issue_types": [],
                "affected_elements": [], "selectors": [], "sources": [],
                "css_contexts": []
            })
            if viewport not in entry["viewports"]:
                entry["viewports"].append(viewport)
            entry["findings_by_viewport"].setdefault(viewport, []).append({
                "type": kind, "element": {
                    "id": element.get("id", ""), "tag": element.get("tag", ""),
                    "classes": element.get("classes", [])[:6],
                    "text": " ".join(str(element.get("text") or "").split())[:100]
                }, "measurement": measurement
            })
            if kind not in entry["issue_types"]:
                entry["issue_types"].append(kind)
            affected = entry["findings_by_viewport"][viewport][-1]["element"]
            if affected not in entry["affected_elements"]:
                entry["affected_elements"].append(affected)
            for rule in (element.get("cssEvidence") or {}).get("matchedRules", [])[:12]:
                selector, source = rule.get("selector"), rule.get("source")
                if selector and selector not in entry["selectors"]:
                    entry["selectors"].append(selector)
                if source and source not in entry["sources"]:
                    entry["sources"].append(source)
                for context in rule.get("context", []):
                    condition = context.get("condition")
                    item = {"viewport": viewport, "condition": condition,
                            "status": context.get("status", "unknown")}
                    if condition and item not in entry["css_contexts"]:
                        entry["css_contexts"].append(item)
    results = []
    for entry in grouped.values():
        entry["viewport_count"] = len(entry["viewports"])
        entry["scope"] = "multiple_viewports" if entry["viewport_count"] > 1 else "single_observed_viewport"
        entry["finding_count"] = sum(len(items) for items in entry["findings_by_viewport"].values())
        entry["interpretation"] = (
            "Section contains diagnostic signals in multiple captured viewports; inspect its affected descendants."
            if entry["viewport_count"] > 1 else
            "Section contains a signal in one captured viewport; other viewport states are not certified."
        )
        results.append(entry)
    return sorted(results, key=lambda item: (-item["viewport_count"], -item["finding_count"], item["section_identity"]))


def summarize_section_dependencies(snapshots):
    """Map observed shared class tokens, CSS selectors and stylesheet sources to sections."""
    sections_by_identity = {}
    for snapshot in snapshots:
        viewport = snapshot.get("name", "unknown")
        data = snapshot.get("snapshot", {})
        regions = data.get("visualRegions", [])
        section_regions = [r for r in regions if str(r.get("tag", "")).lower() in {"section", "article"}]
        for section in section_regions:
            sid = str(section.get("id") or "").strip()
            classes = tuple(str(x) for x in section.get("classes", [])[:8])
            label = " ".join(str(section.get("text") or "").split())[:100]
            identity = ("id:" + sid) if sid else "|".join((str(section.get("tag", "section")), ".".join(classes), label))
            entry = sections_by_identity.setdefault(identity, {
                "section_identity": identity,
                "section": {"id": sid, "tag": section.get("tag", "section"), "classes": list(classes), "text": label},
                "viewports": [], "class_tokens": [], "selectors": [], "sources": [],
                "descendant_count_by_viewport": {}, "evidence_count_by_viewport": {}
            })
            if viewport not in entry["viewports"]:
                entry["viewports"].append(viewport)
            class_tokens = set(entry["class_tokens"])
            class_tokens.update(classes)
            entry["class_tokens"] = sorted(class_tokens)
            selector_set, source_set = set(entry["selectors"]), set(entry["sources"])
            for rule in (section.get("cssEvidence") or {}).get("matchedRules", [])[:12]:
                if rule.get("selector"):
                    selector_set.add(rule["selector"])
                if rule.get("source"):
                    source_set.add(rule["source"])
            descendants = 0
            evidence_count = 0
            for region in regions:
                if region is section or str(region.get("tag", "")).lower() in {"section", "article"}:
                    continue
                owner = _section_for_element(region, section_regions)
                if not owner:
                    continue
                owner_id = str(owner.get("id") or "").strip()
                owner_classes = tuple(str(x) for x in owner.get("classes", [])[:8])
                owner_label = " ".join(str(owner.get("text") or "").split())[:100]
                owner_identity = ("id:" + owner_id) if owner_id else "|".join((str(owner.get("tag", "section")), ".".join(owner_classes), owner_label))
                if owner_identity != identity:
                    continue
                descendants += 1
                class_tokens.update(str(token) for token in region.get("classes", [])[:12])
                for rule in (region.get("cssEvidence") or {}).get("matchedRules", [])[:12]:
                    selector, source = rule.get("selector"), rule.get("source")
                    if selector:
                        selector_set.add(selector)
                        evidence_count += 1
                    if source:
                        source_set.add(source)
            entry["class_tokens"] = sorted(class_tokens)
            entry["selectors"] = sorted(selector_set)
            entry["sources"] = sorted(source_set)
            entry["descendant_count_by_viewport"][viewport] = descendants
            entry["evidence_count_by_viewport"][viewport] = evidence_count

    class_usage, selector_usage, source_usage = {}, {}, {}
    for identity, entry in sections_by_identity.items():
        for token in entry["class_tokens"]:
            class_usage.setdefault(token, set()).add(identity)
        for selector in entry["selectors"]:
            selector_usage.setdefault(selector, set()).add(identity)
        for source in entry["sources"]:
            source_usage.setdefault(source, set()).add(identity)

    def shared_rows(usage):
        return [
            {"value": value, "section_count": len(identities), "sections": sorted(identities)}
            for value, identities in usage.items() if len(identities) > 1
        ]

    sections = []
    for entry in sections_by_identity.values():
        entry["shared_class_tokens"] = [x for x in entry["class_tokens"] if len(class_usage.get(x, ())) > 1]
        entry["shared_selectors"] = [x for x in entry["selectors"] if len(selector_usage.get(x, ())) > 1]
        entry["shared_sources"] = [x for x in entry["sources"] if len(source_usage.get(x, ())) > 1]
        entry["interpretation"] = "Shared dependencies are observed in multiple section regions; changing them may affect more than one section."
        sections.append(entry)
    return {
        "sections": sorted(sections, key=lambda x: x["section_identity"]),
        "shared_class_tokens": sorted(shared_rows(class_usage), key=lambda x: (-x["section_count"], x["value"])),
        "shared_selectors": sorted(shared_rows(selector_usage), key=lambda x: (-x["section_count"], x["value"])),
        "shared_stylesheet_sources": sorted(shared_rows(source_usage), key=lambda x: (-x["section_count"], x["value"])),
        "limitations": [
            "Dependencies are inferred from visible DOM class tokens and CSS rules matched by the browser audit; they are not a complete static import or cascade graph.",
            "A shared class token or selector may be intentional and does not prove that two sections share a reusable component.",
            "Only captured section/article regions and available CSS evidence are included; inaccessible stylesheets and unobserved runtime states may be missing.",
            "Changing a shared selector can affect every matching element, including elements outside the captured sections."
        ]
    }


def summarize_snapshots(snapshots):
    return {
        "viewport_count": len(snapshots),
        "responsive_patterns": summarize_responsive_patterns(snapshots),
        "responsive_sections": summarize_responsive_sections(snapshots),
        "section_dependencies": summarize_section_dependencies(snapshots),
        "horizontal_overflow_viewports": [x["name"] for x in snapshots if x["snapshot"].get("horizontalOverflow")],
        "broken_images": [
            {"viewport": x["name"], **image}
            for x in snapshots for image in x["snapshot"].get("brokenImages", [])
        ],
        "lazy_load": {x["name"]: x["snapshot"].get("lazy_load_warmup", {}) for x in snapshots},
        "section_counts": {x["name"]: len(x["snapshot"].get("sections", [])) for x in snapshots},
        "font_status": {x["name"]: x["snapshot"].get("fonts", {}).get("status") for x in snapshots},
        "font_checks_failed": {x["name"]: sum(f.get("regular") is False for f in x["snapshot"].get("fonts", {}).get("checks", [])) for x in snapshots},
        "direction_mismatches": {x["name"]: x["snapshot"].get("directionDiagnostics", {}).get("directionMismatches") for x in snapshots},
        "clipped_overflow_candidates": {x["name"]: len(x["snapshot"].get("clippedOverflowCandidates", [])) for x in snapshots},
        "image_crop_candidates": {x["name"]: sum((im.get("cropRatioDelta") or 0) > 0.35 and im.get("objectFit") in {"cover", "fill"} for im in x["snapshot"].get("images", [])) for x in snapshots},
        "text_clipping_candidates": {x["name"]: len(x["snapshot"].get("layoutDiagnostics", {}).get("textClippingCandidates", [])) for x in snapshots},
        "small_touch_targets": {x["name"]: len(x["snapshot"].get("layoutDiagnostics", {}).get("smallTouchTargets", [])) for x in snapshots},
        "floating_control_overlaps": {x["name"]: len(x["snapshot"].get("layoutDiagnostics", {}).get("floatingControlOverlaps", [])) for x in snapshots},
        "css_rule_evidence": {
            x["name"]: sum(
                len(item.get("cssEvidence", {}).get("matchedRules", []))
                for key in ("textClippingCandidates", "smallTouchTargets")
                for item in x["snapshot"].get("layoutDiagnostics", {}).get(key, [])
            ) + sum(
                len(part.get("cssEvidence", {}).get("matchedRules", []))
                for pair in x["snapshot"].get("layoutDiagnostics", {}).get("floatingControlOverlaps", [])
                for part in (pair.get("floating", {}), pair.get("other", {}))
            )
            for x in snapshots
        },
        "priority_findings": (
            [{"viewport": x["name"], "priority": "high", "type": "horizontal-overflow", "count": 1}
             for x in snapshots if x["snapshot"].get("horizontalOverflow")]
            + [{"viewport": x["name"], "priority": "high", "type": "broken-images", "count": len(x["snapshot"].get("brokenImages", []))}
               for x in snapshots if x["snapshot"].get("brokenImages")]
            + [{"viewport": x["name"], "priority": "high", "type": "floating-control-overlap", "count": len(x["snapshot"].get("layoutDiagnostics", {}).get("floatingControlOverlaps", []))}
               for x in snapshots if x["snapshot"].get("layoutDiagnostics", {}).get("floatingControlOverlaps")]
            + [{"viewport": x["name"], "priority": "medium", "type": "text-clipping-candidate", "count": len(x["snapshot"].get("layoutDiagnostics", {}).get("textClippingCandidates", []))}
               for x in snapshots if x["snapshot"].get("layoutDiagnostics", {}).get("textClippingCandidates")]
            + [{"viewport": x["name"], "priority": "medium", "type": "small-touch-target", "count": len(x["snapshot"].get("layoutDiagnostics", {}).get("smallTouchTargets", []))}
               for x in snapshots if x["snapshot"].get("layoutDiagnostics", {}).get("smallTouchTargets")]
        ),
        "page_errors": sum(len(x.get("page_errors", [])) for x in snapshots),
        "failed_requests": sum(len(x.get("failed_requests", [])) for x in snapshots),
    }

def run_browser_audit(target, output_dir, page_name=None, executable_path=None, timeout_ms=30000):
    url = _normalize_url(target)
    try:
        from playwright.sync_api import sync_playwright
    except ImportError as exc:
        raise SystemExit(
            "Playwright is not installed. Install it with: python -m pip install playwright "
            "and then run: python -m playwright install chromium."
        ) from exc

    out = Path(output_dir)
    out.mkdir(parents=True, exist_ok=True)
    stem = Path(page_name or urlparse(url).path or "page").stem or "page"
    snapshots = []
    with sync_playwright() as playwright:
        launch = {"headless": True}
        if executable_path:
            launch["executable_path"] = str(Path(executable_path).expanduser().resolve())
        browser = playwright.chromium.launch(**launch)
        try:
            for name, viewport in VIEWPORTS.items():
                page = browser.new_page(viewport=viewport, device_scale_factor=1)
                console_errors, page_errors, failed_requests = [], [], []
                page.on("console", lambda msg, bucket=console_errors: bucket.append(msg.text[:500]) if msg.type == "error" else None)
                page.on("pageerror", lambda exc, bucket=page_errors: bucket.append(str(exc)[:1000]))
                page.on("requestfailed", lambda req, bucket=failed_requests: bucket.append({
                    "url": req.url[:1000], "failure": (req.failure or "request failed")[:500]
                }))
                navigation_error = None
                try:
                    page.goto(url, wait_until="domcontentloaded", timeout=timeout_ms)
                    try:
                        page.wait_for_load_state("networkidle", timeout=min(timeout_ms, 6000))
                    except Exception:
                        pass
                    try:
                        page.evaluate("""() => Promise.race([
                          document.fonts ? document.fonts.ready : Promise.resolve(),
                          new Promise(resolve => setTimeout(resolve, 2500))
                        ])""")
                    except Exception:
                        pass
                    lazy_load = page.evaluate(LAZY_LOAD_WARMUP_SCRIPT)
                    snapshot = page.evaluate(SNAPSHOT_SCRIPT)
                    snapshot["lazy_load_warmup"] = lazy_load
                except Exception as exc:
                    navigation_error = str(exc)[:1500]
                    snapshot = {"url": url, "viewport": viewport, "horizontalOverflow": None,
                                "sections": [], "images": [], "brokenImages": [], "fonts": {"status": "unknown"}}
                screenshot = out / f"{stem}.{name}.png"
                if not navigation_error:
                    try:
                        page.screenshot(path=str(screenshot), full_page=True, animations="disabled")
                    except Exception as exc:
                        navigation_error = f"Screenshot failed: {exc}"[:1500]
                snapshots.append({
                    "name": name, "viewport": viewport, "snapshot": snapshot,
                    "screenshot": str(screenshot) if screenshot.is_file() else None,
                    "navigation_error": navigation_error, "console_errors": console_errors[:100],
                    "page_errors": page_errors[:100], "failed_requests": failed_requests[:100]
                })
                page.close()
        finally:
            browser.close()

    summary = summarize_snapshots(snapshots)
    result = {
        "schema_version": 1, "generated_at": datetime.now(timezone.utc).isoformat(),
        "status": "real_browser_observation_requires_human_visual_review",
        "target": url, "browser": "Chromium via Playwright", "snapshots": snapshots,
        "summary": summary,
        "limitations": [
            "Screenshots and DOM measurements are real browser observations at the specified viewport sizes, not a full visual design judgement.",
            "The audit does not compare screenshots to references with semantic vision and does not automatically repair layout.",
            "A successful page load does not prove all interactions, accessibility, SEO, performance or content accuracy.",
            "The audit scrolls through the page to trigger ordinary lazy-loaded images, then restores the original scroll position before capture. Content requiring clicks, complex intersection state, or delayed application logic may still remain unloaded.",
            "The tool does not modify source HTML, CSS, JavaScript or shared assets."
        ],
        "approval": {
            "human_reviewed_all_screenshots": False, "responsive_layout_approved": False,
            "visual_reference_match_approved": False, "html_generation_authorized": False
        }
    }
    dependencies = summary.get("section_dependencies", {})
    lines += ["", "## Shared section CSS dependencies", ""]
    for label, key in [
        ("Shared class tokens", "shared_class_tokens"),
        ("Shared CSS selectors", "shared_selectors"),
        ("Shared stylesheet sources", "shared_stylesheet_sources")
    ]:
        rows = dependencies.get(key, [])
        lines.append(f"### {label}")
        if not rows:
            lines.append("- No shared dependency was observed in the captured section evidence.")
        for row in rows[:30]:
            lines.append(f"- {row['value']} · used in {row['section_count']} sections")
    for note in dependencies.get("limitations", []):
        lines.append(f"- Limitation: {note}")

    section_patterns = summary.get("responsive_sections", [])
    lines += ["", "## Section-level responsive findings", ""]
    if not section_patterns:
        lines.append("- No section-attributed responsive findings were observed in the captured diagnostics.")
    for section in section_patterns:
        lines += [
            f"### {section['section'].get('id') or section['section_identity']}",
            f"- Viewports: {', '.join(section['viewports'])}",
            f"- Findings: {section['finding_count']} · types: {', '.join(section['issue_types'])}",
            f"- Affected descendants: {len(section['affected_elements'])}",
            f"- CSS selectors: {', '.join(section['selectors'][:12]) or 'not available'}",
            f"- CSS sources: {', '.join(section['sources'][:8]) or 'not available'}",
            f"- Interpretation: {section['interpretation']}"
        ]
        for viewport, findings in section["findings_by_viewport"].items():
            for finding in findings[:8]:
                lines.append(f"  - {viewport}: {finding['type']} · {finding['element'].get('id') or finding['element'].get('tag')} · {finding['measurement']}")

    json_path = out / f"{stem}.browser-audit.json"
    md_path = out / f"{stem}.browser-audit.md"
    json_path.write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    lines = [
        f"# Browser audit: {page_name or url}", "",
        "- Status: Chromium observations captured; human visual review required",
        f"- Target: {url}", f"- Horizontal overflow: {', '.join(summary['horizontal_overflow_viewports']) or 'not detected'}",
        f"- Broken images: {len(summary['broken_images'])}",
        f"- Browser page errors: {summary['page_errors']}",
        f"- Failed requests: {summary['failed_requests']}", ""
    ]
    for item in snapshots:
        snap = item["snapshot"]
        lines += [
            f"## {item['name']} · {item['viewport']['width']}×{item['viewport']['height']}",
            f"- Screenshot: {item['screenshot'] or '[not captured]'}",
            f"- Document width: {snap.get('document', {}).get('scrollWidth', 'unknown')} / viewport {item['viewport']['width']}",
            f"- Sections/elements observed: {len(snap.get('sections', []))}",
            f"- Lazy-load warmup: {snap.get('lazy_load_warmup', {}).get('loaded_images', 'unknown')}/{snap.get('lazy_load_warmup', {}).get('image_count', 'unknown')} images loaded; pending: {snap.get('lazy_load_warmup', {}).get('pending_images', 'unknown')}; scroll restored: {snap.get('lazy_load_warmup', {}).get('scroll_restored', 'unknown')}",
            f"- Font loading: {snap.get('fonts', {}).get('status', 'unknown')}; failed family checks: {sum(x.get('regular') is False for x in snap.get('fonts', {}).get('checks', []))}",
            f"- RTL direction mismatch candidates: {snap.get('directionDiagnostics', {}).get('directionMismatches', 'unknown')}",
            f"- Clipped overflow candidates: {len(snap.get('clippedOverflowCandidates', []))}; possible image crop candidates: {sum((im.get('cropRatioDelta') or 0) > 0.35 and im.get('objectFit') in {'cover', 'fill'} for im in snap.get('images', []))}",
            f"- Console errors: {len(item['console_errors'])}; page errors: {len(item['page_errors'])}",
            f"- Failed requests: {len(item['failed_requests'])}"
        ]
        if item.get("navigation_error"):
            lines.append(f"- Navigation/screenshot issue: {item['navigation_error']}")
        diagnostics = snap.get("layoutDiagnostics", {})
        evidence_groups = [
            ("Text clipping", diagnostics.get("textClippingCandidates", [])),
            ("Small touch target", diagnostics.get("smallTouchTargets", [])),
            ("Floating overlap", [
                part for pair in diagnostics.get("floatingControlOverlaps", [])
                for part in (pair.get("floating", {}), pair.get("other", {}))
            ])
        ]
        for label, findings in evidence_groups:
            for finding in findings[:12]:
                evidence = finding.get("cssEvidence", {})
                rules = evidence.get("matchedRules", [])
                inline = evidence.get("inlineDeclarations", [])
                if not rules and not inline:
                    continue
                identity = finding.get("id") or ".".join(finding.get("classes", [])[:2]) or finding.get("tag", "element")
                lines.append(f"  - CSS evidence · {label} · {identity}")
                for rule in rules[:5]:
                    declarations = ", ".join(f"{x['property']}: {x['value']}" for x in rule.get("declarations", [])[:8])
                    lines.append(f"    - selector {rule.get('selector', '')} ({rule.get('source', 'stylesheet')}): {declarations}")
                if inline:
                    declarations = ", ".join(f"{x['property']}: {x['value']}" for x in inline[:8])
                    lines.append(f"    - inline style: {declarations}")
    lines += ["", "## Cross-viewport responsive patterns"]
    if summary.get("responsive_patterns"):
        for pattern in summary["responsive_patterns"][:40]:
            element = pattern.get("element", {})
            identity = element.get("id") or " ".join(element.get("classes", [])) or element.get("tag") or "element"
            viewports = ", ".join(pattern.get("viewports", []))
            lines.append(
                f"- {pattern['kind']} · {identity} · observed: {viewports} "
                f"· {pattern['interpretation']}"
            )
            for context in pattern.get("css_contexts", [])[:6]:
                lines.append(
                    f"  - Media/supports context · {context['viewport']} · "
                    f"{context['condition']} · {context['status']}"
                )
    else:
        lines.append("- No responsive diagnostic patterns were captured.")

    lines += ["", "## Prioritized findings"]
    if summary["priority_findings"]:
        for finding in summary["priority_findings"]:
            lines.append(f"- {finding['priority'].upper()} · {finding['viewport']} · {finding['type']} · {finding['count']}")
    else:
        lines.append("- No findings matched the current priority rules.")
    lines += ["", "## Required human review",
              "- Open all three screenshots and inspect composition, text wrapping, spacing, crop, hierarchy and mobile navigation.",
              "- Compare with the approved references; this report does not calculate semantic visual similarity.",
              "- Confirm any detected issue before editing code.",
              "", "No visual approval or HTML-generation authorization is granted."]
    md_path.write_text("\n".join(lines) + "\n", encoding="utf-8")
    result["json_path"] = str(json_path)
    result["markdown_path"] = str(md_path)
    return result
