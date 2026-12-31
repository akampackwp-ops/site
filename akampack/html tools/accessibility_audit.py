"""Conservative static accessibility checks for generated HTML; no automatic approval."""
from __future__ import annotations
import json
from html.parser import HTMLParser
from pathlib import Path
from datetime import datetime, timezone

VOID = {"area","base","br","col","embed","hr","img","input","link","meta","param","source","track","wbr"}
CONTROLS = {"input","select","textarea"}
LANDMARKS = {"main","nav","header","footer","aside"}
INTERACTIVE = {"a","button","input","select","textarea"}

class PageParser(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.stack=[]; self.ids=[]; self.controls=[]; self.labels=[]; self.buttons=[]
        self.links=[]; self.headings=[]; self.landmarks=[]; self.images=[]; self.aria_refs=[]
        self._capture=None; self._capture_depth=0
    def handle_starttag(self, tag, attrs):
        a=dict(attrs); tag=tag.lower()
        if a.get("id"): self.ids.append(a["id"])
        if tag in CONTROLS: self.controls.append({"tag":tag,"id":a.get("id"),"type":a.get("type","text"),"name":a.get("name"),"aria_label":a.get("aria-label"),"aria_labelledby":a.get("aria-labelledby"),"title":a.get("title")})
        if tag=="label": self.labels.append({"for":a.get("for"),"text":""})
        if tag in {"button","a"} or (tag=="input" and a.get("type") in {"button","submit","reset","image"}):
            self.buttons.append({"tag":tag,"text":"","aria_label":a.get("aria-label"),"aria_labelledby":a.get("aria-labelledby"),"title":a.get("title"),"href":a.get("href")})
        if tag=="a" and a.get("href"): self.links.append({"href":a["href"],"target":a.get("target"),"rel":a.get("rel","")})
        if tag=="img": self.images.append({"src":a.get("src",""),"alt":a.get("alt"),"role":a.get("role")})
        if tag in {"h1","h2","h3","h4","h5","h6"}: self.headings.append({"level":int(tag[1]),"text":""})
        if tag in LANDMARKS or a.get("role") in {"main","navigation","banner","contentinfo","complementary","search","region"}:
            self.landmarks.append({"tag":tag,"role":a.get("role"),"label":a.get("aria-label") or a.get("aria-labelledby")})
        for attr in ("aria-labelledby","aria-describedby","aria-controls","aria-owns"):
            if a.get(attr): self.aria_refs.extend(a[attr].split())
        if tag not in VOID: self.stack.append(tag)
        if tag in {"label","button","a","h1","h2","h3","h4","h5","h6"}:
            self._capture=tag; self._capture_depth=len(self.stack)
    def handle_endtag(self, tag):
        tag=tag.lower()
        if self._capture==tag: self._capture=None
        if tag in self.stack:
            idx=len(self.stack)-1-self.stack[::-1].index(tag); self.stack=self.stack[:idx]
    def handle_data(self,data):
        if not data.strip(): return
        if self._capture=="label" and self.labels: self.labels[-1]["text"]+=data.strip()+" "
        elif self._capture in {"button","a"} and self.buttons: self.buttons[-1]["text"]+=data.strip()+" "
        elif self._capture and self._capture.startswith("h") and self.headings: self.headings[-1]["text"]+=data.strip()+" "

def audit_accessibility(html_path, output_dir, page_name=None):
    source=Path(html_path)
    if not source.is_file(): raise SystemExit(f"HTML file not found: {source}")
    parser=PageParser()
    try: parser.feed(source.read_text(encoding="utf-8-sig"))
    except OSError as exc: raise SystemExit(f"Cannot read HTML: {exc}") from exc
    ids=set(parser.ids); issues=[]
    def add(severity,code,message,element=None):
        issues.append({"severity":severity,"code":code,"message":message,"element":element})
    duplicates=sorted({x for x in parser.ids if parser.ids.count(x)>1})
    for value in duplicates: add("error","duplicate-id",f"ID appears more than once: {value}",value)
    labelled={x["for"] for x in parser.labels if x.get("for") and x.get("text","").strip()}
    for control in parser.controls:
        named=bool(control.get("aria_label") or control.get("aria_labelledby") or control.get("title") or (control.get("id") and control["id"] in labelled))
        if not named: add("error","control-no-accessible-name","Form control has no detectable label, aria-label, aria-labelledby or title.",control)
        if control.get("aria_labelledby"):
            for ref in control["aria_labelledby"].split():
                if ref not in ids: add("error","broken-aria-reference",f"aria-labelledby references missing ID: {ref}",control)
    for item in parser.buttons:
        if not (item.get("text","").strip() or item.get("aria_label") or item.get("aria_labelledby") or item.get("title")):
            add("error","interactive-no-name","Interactive element has no detectable accessible name.",item)
    for img in parser.images:
        if img["alt"] is None: add("error","image-missing-alt","Image has no alt attribute.",img)
        elif not img["alt"].strip() and img.get("role")!="presentation": add("warning","empty-alt","Image has empty alt; confirm it is decorative.",img)
    previous=0
    for heading in parser.headings:
        if previous and heading["level"]>previous+1: add("warning","heading-level-skip",f"Heading level jumps from h{previous} to h{heading['level']}.",heading)
        if not heading["text"].strip(): add("warning","empty-heading","Heading contains no detectable text.",heading)
        previous=heading["level"]
    for ref in parser.aria_refs:
        if ref not in ids: add("error","broken-aria-reference",f"ARIA attribute references missing ID: {ref}",None)
    for link in parser.links:
        if link.get("target")=="_blank" and "noopener" not in link.get("rel","").lower().split():
            add("warning","blank-link-noopener","Link opens a new tab without rel=noopener.",link)
    if not any(x["tag"]=="main" or x.get("role")=="main" for x in parser.landmarks):
        add("warning","missing-main-landmark","No main landmark was detected.")
    if not parser.headings: add("warning","no-headings","No heading elements were detected.")
    counts={s:sum(x["severity"]==s for x in issues) for s in ("error","warning")}
    result={"schema_version":1,"generated_at":datetime.now(timezone.utc).isoformat(),"source":str(source.resolve()),
      "status":"static_accessibility_review_required","summary":{"issues":len(issues),**counts},
      "issues":issues,"observed":{"controls":len(parser.controls),"interactive_elements":len(parser.buttons),"images":len(parser.images),"headings":len(parser.headings),"landmarks":len(parser.landmarks)},
      "limitations":["Static HTML checks cannot calculate computed accessible names, contrast, focus order, keyboard behavior, screen-reader output or runtime DOM changes.","A missing warning does not establish WCAG conformance; manual and browser-based testing remain necessary."],
      "approval":{"accessibility_reviewed":False,"wcag_conformance_approved":False,"release_authorized":False}}
    stem=Path(page_name or source.name).stem; out=Path(output_dir); out.mkdir(parents=True,exist_ok=True)
    jp=out/f"{stem}.accessibility-audit.json"; mp=out/f"{stem}.accessibility-audit.md"
    jp.write_text(json.dumps(result,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    lines=[f"# Accessibility audit: {page_name or source.name}","",f"- Errors: {counts['error']}",f"- Warnings: {counts['warning']}",""]
    for issue in issues: lines.append(f"- **{issue['severity'].upper()} · {issue['code']}** — {issue['message']}")
    lines += ["","## Manual checks still required","- Keyboard-only navigation and visible focus","- Screen-reader names, roles, states and reading order","- Text and non-text contrast in actual rendered states","- Zoom/reflow, dialogs, menus, validation and error recovery","- WCAG success-criterion review by a qualified tester","", "No WCAG conformance or release approval is granted."]
    mp.write_text("\n".join(lines)+"\n",encoding="utf-8")
    result["json_path"]=str(jp); result["markdown_path"]=str(mp)
    return result
