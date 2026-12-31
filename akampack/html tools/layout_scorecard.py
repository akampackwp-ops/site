"""Evidence-based comparison matrix for three isolated layout previews.

This module reports measurable differences; it never declares a visual winner.
"""
from __future__ import annotations
import json, re
from datetime import datetime, timezone
from html.parser import HTMLParser
from pathlib import Path

class MetricsParser(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.tags={}; self.headings=[]; self.images=[]; self.links=0; self.buttons=0
        self.sections=0; self.words=0; self.text_chars=0; self.missing_alt=0
        self.ids=[]; self.inline_styles=0; self.inline_handlers=0
    def handle_starttag(self, tag, attrs):
        tag=tag.lower(); a=dict(attrs); self.tags[tag]=self.tags.get(tag,0)+1
        if tag in {"section","article"}: self.sections+=1
        if tag in {"h1","h2","h3","h4","h5","h6"}: self.headings.append(tag)
        if tag=="img":
            self.images.append({"src":a.get("src",""),"alt":a.get("alt")})
            if a.get("alt") is None: self.missing_alt+=1
        if tag=="a": self.links+=1
        if tag=="button": self.buttons+=1
        if a.get("id"): self.ids.append(a["id"])
        if a.get("style") is not None: self.inline_styles+=1
        self.inline_handlers+=sum(1 for k in a if k.lower().startswith("on"))
    def handle_data(self, data):
        value=re.sub(r"\s+"," ",data).strip()
        if value: self.text_chars+=len(value); self.words+=len(value.split())

def _read_json(path):
    try: return json.loads(Path(path).read_text(encoding="utf-8-sig"))
    except (OSError,json.JSONDecodeError): return None

def _browser_metrics(path):
    data=_read_json(path) if path else None
    if not isinstance(data,dict) or not isinstance(data.get("snapshots"),list): return None
    snaps=data["snapshots"]
    return {"report":str(Path(path).resolve()),"viewports":len(snaps),
        "horizontal_overflow_viewports":[x.get("name") for x in snaps if x.get("snapshot",{}).get("horizontalOverflow") is True],
        "unknown_overflow_viewports":[x.get("name") for x in snaps if x.get("snapshot",{}).get("horizontalOverflow") is None],
        "broken_images":sum(len(x.get("snapshot",{}).get("brokenImages",[])) for x in snaps),
        "page_errors":sum(len(x.get("page_errors",[])) for x in snaps),
        "failed_requests":sum(len(x.get("failed_requests",[])) for x in snaps),
        "screenshots_present":sum(bool(x.get("screenshot") and Path(x["screenshot"]).is_file()) for x in snaps),
        "image_observations":sum(len(x.get("snapshot",{}).get("images",[])) for x in snaps),
        "image_crop_candidates":sum(1 for x in snaps for im in x.get("snapshot",{}).get("images",[])
            if (im.get("cropRatioDelta") or 0)>0.35 and im.get("objectFit") in {"cover","fill"})}

def _accessibility_metrics(path):
    data=_read_json(path) if path else None
    if not isinstance(data,dict): return None
    summary=data.get("summary",{})
    if not isinstance(summary,dict): summary={}
    return {"report":str(Path(path).resolve()),"status":data.get("status"),
        "errors":summary.get("error",summary.get("errors")),"warnings":summary.get("warning",summary.get("warnings")),
        "issues":data.get("issues")}

def _css_metrics(path):
    source=Path(path).read_text(encoding="utf-8-sig",errors="replace")
    return {"bytes":len(source.encode("utf-8")),"rule_blocks":len(re.findall(r"[^{}]+\{[^{}]*\}",source)),
        "media_queries":len(re.findall(r"@media\b",source)),
        "breakpoint_conditions":re.findall(r"@media\s*([^\{]+)",source)[:20],
        "uses_reduced_motion":bool(re.search(r"prefers-reduced-motion",source)),
        "uses_focus_visible":bool(re.search(r":focus-visible",source))}

def compare_layout_previews(manifest_path, output_dir, evidence_path=None, expected_page=None):
    manifest=_read_json(manifest_path)
    if not isinstance(manifest,dict) or not isinstance(manifest.get("previews"),list) or len(manifest["previews"])!=3:
        raise ValueError("A valid layout-previews manifest with exactly three previews is required.")
    if expected_page and manifest.get("page") != expected_page:
        raise ValueError(f"Preview manifest page mismatch: expected {expected_page}, got {manifest.get('page')}.")
    preview_root=Path(manifest.get("preview_root","")).resolve()
    if not preview_root.is_dir() or preview_root.is_symlink():
        raise ValueError("Preview manifest root is missing or is not a safe directory.")
    evidence=_read_json(evidence_path) if evidence_path else {}
    if not isinstance(evidence,dict): raise ValueError("Evidence mapping must be a JSON object.")
    results=[]
    for item in manifest["previews"]:
        key=item.get("id")
        if key not in {"narrative","image-led","conversion"}: raise ValueError("Unknown concept id in preview manifest.")
        expected_dir=(preview_root/key).resolve()
        try: expected_dir.relative_to(preview_root)
        except ValueError: raise ValueError("Concept directory resolves outside the preview root.")
        html_path=Path(item.get("html","")).resolve(); css_path=Path(item.get("css","")).resolve()
        if expected_dir.is_symlink() or html_path != expected_dir/"index.html" or css_path != expected_dir/"preview.css":
            raise ValueError(f"Preview paths are not confined to the expected concept directory: {key}.")
        if not html_path.is_file() or not css_path.is_file() or html_path.is_symlink() or css_path.is_symlink():
            raise ValueError(f"Preview files are missing or unsafe for {key}.")
        parser=MetricsParser(); parser.feed(html_path.read_text(encoding="utf-8-sig",errors="replace"))
        duplicates=sorted({x for x in parser.ids if parser.ids.count(x)>1})
        ev=evidence.get(key,{})
        if not isinstance(ev,dict): raise ValueError(f"Evidence for {key} must be an object.")
        browser=_browser_metrics(ev.get("browser_audit"))
        accessibility=_accessibility_metrics(ev.get("accessibility_audit"))
        results.append({"id":key,"title":item.get("title",key),
            "files":{"html":str(html_path),"css":str(css_path),"js":item.get("js")},
            "structure":{"sections_and_articles":parser.sections,"heading_count":len(parser.headings),
                "heading_sequence":parser.headings,"h1_count":parser.headings.count("h1"),
                "images":len(parser.images),"images_missing_alt":parser.missing_alt,
                "links":parser.links,"buttons":parser.buttons,"duplicate_ids":duplicates},
            "content_density":{"visible_text_characters":parser.text_chars,"approximate_words":parser.words,
                "note":"Text counts are source-level estimates; hidden tabs/accordions and browser-rendered visibility are not resolved."},
            "implementation":{"html_bytes":html_path.stat().st_size,"css":_css_metrics(css_path),
                "inline_style_attributes":parser.inline_styles,"inline_event_handlers":parser.inline_handlers},
            "browser":browser,"accessibility":accessibility,
            "evidence_completeness":{"browser_audit":browser is not None,"accessibility_audit":accessibility is not None,
                "all_three_viewports":bool(browser and browser["viewports"]>=3),
                "screenshots":bool(browser and browser["screenshots_present"]>=3)}})
    dimensions=["content and section structure","text density","image inventory and alt coverage",
        "CSS complexity and responsive breakpoints","browser overflow, broken images and runtime errors",
        "accessibility findings","human visual judgement and brand-reference fit"]
    report={"schema_version":1,"generated_at":datetime.now(timezone.utc).isoformat(),
        "page":manifest.get("page"),"preview_manifest":str(Path(manifest_path).resolve()),
        "status":"measurable_comparison_ready_human_selection_required","concepts":results,
        "comparison_dimensions":dimensions,
        "selection_policy":{"automatic_winner":False,"design_quality_score":None,
            "reason":"Static counts and browser diagnostics cannot judge visual quality, brand fit, clarity or conversion intent reliably.",
            "human_selection_required":True},
        "limitations":["Text and structure counts do not represent perceived visual hierarchy or actual reading effort.",
            "CSS rule counts are complexity indicators, not performance measurements.",
            "Browser and accessibility results are included only when explicitly supplied and are not rerun here.",
            "No semantic image understanding, contrast conformance, WCAG certification, SEO validation or conversion prediction is performed."],
        "approval":{"concept_selected":False,"selection_reviewed":False,"production_generation_authorized":False}}
    out=Path(output_dir).resolve(); out.mkdir(parents=True,exist_ok=True)
    stem=Path(manifest.get("page","page.html")).stem
    jp=out/f"{stem}.layout-scorecard.json"; mp=out/f"{stem}.layout-scorecard.md"
    jp.write_text(json.dumps(report,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    lines=[f"# Layout comparison scorecard: {manifest.get('page','page.html')}","",
        "- Status: measurable comparison only; human selection required","",
        "| Measure | Narrative-led | Image-led | Decision-led |","|---|---:|---:|---:|"]
    for label,group,field in [("Sections","structure","sections_and_articles"),("Headings","structure","heading_count"),
        ("Images","structure","images"),("Images missing alt","structure","images_missing_alt"),
        ("Approx. words","content_density","approximate_words"),("CSS bytes","implementation","css")]:
        vals=[]
        for item in results:
            value=item[group].get(field)
            if field=="css": value=value.get("bytes")
            vals.append(str(value if value is not None else "not available"))
        lines.append("| "+label+" | "+" | ".join(vals)+" |")
    lines += ["","## Browser and accessibility evidence"]
    for item in results:
        lines += [f"### {item['title']}","- Browser audit: "+("available" if item["browser"] else "not supplied"),
            "- Accessibility audit: "+("available" if item["accessibility"] else "not supplied")]
        if item["browser"]:
            b=item["browser"]; lines += [f"- Horizontal overflow: {', '.join(b['horizontal_overflow_viewports']) or 'not detected'}",
                f"- Broken images: {b['broken_images']}; page errors: {b['page_errors']}; failed requests: {b['failed_requests']}"]
        if item["accessibility"]:
            a=item["accessibility"]; lines += [f"- Accessibility findings: {a.get('errors','unknown')} errors; {a.get('warnings','unknown')} warnings"]
    lines += ["","## Selection dimensions"]+["- "+x for x in dimensions]+["",
        "No automatic winner is declared. Select only after opening the real previews and reviewing all viewports, content, brand imagery and references."]
    mp.write_text("\n".join(lines)+"\n",encoding="utf-8")
    report["json_path"]=str(jp); report["markdown_path"]=str(mp)
    return report
