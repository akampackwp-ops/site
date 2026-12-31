"""Build a human/multimodal visual comparison packet from browser captures and reviewed references."""
from __future__ import annotations
import html
import json
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import quote

def _read_json(path, default):
    try:
        return json.loads(Path(path).read_text(encoding="utf-8-sig"))
    except (OSError, json.JSONDecodeError):
        return default

def _relative_href(source, report_dir):
    try:
        rel = Path(source).resolve().relative_to(report_dir.resolve())
    except ValueError:
        rel = Path(__import__("os").path.relpath(Path(source).resolve(), report_dir.resolve()))
    return "/".join(quote(part) for part in rel.as_posix().split("/"))

def _positive_reference_keys(review):
    entries = review.get("entries", {}) if isinstance(review, dict) else {}
    result = []
    for key, entry in entries.items():
        if not isinstance(entry, dict) or entry.get("kind") != "references":
            continue
        try:
            rating = int(entry.get("rating"))
        except (TypeError, ValueError):
            continue
        if rating >= 4:
            result.append((key, entry))
    return result

def build_visual_comparison(output_root, page_name, audit_path=None):
    out = Path(output_root).resolve()
    pages = out / "pages"
    stem = Path(page_name).stem
    audit_file = Path(audit_path).resolve() if audit_path else pages / f"{stem}.browser-audit.json"
    if not audit_file.is_file():
        raise SystemExit(f"Browser audit JSON not found: {audit_file}. Run browser-audit first.")
    audit = _read_json(audit_file, {})
    if not audit.get("snapshots"):
        raise SystemExit("Browser audit has no viewport snapshots to compare.")

    tool_root = out.parent
    review = _read_json(out / "visual-review.json", {})
    index = _read_json(out / "visual-input-index.json", {})
    indexed = {(x.get("kind"), x.get("path")): x for x in index.get("items", []) if isinstance(x, dict)}
    reviewed = _positive_reference_keys(review)
    report_dir = out / "visual-comparisons" / stem
    report_dir.mkdir(parents=True, exist_ok=True)

    reference_cards = []
    for key, entry in reviewed:
        item = indexed.get(("references", entry.get("path")), {})
        source = tool_root / "references" / entry.get("path", "")
        if not source.is_file():
            continue
        reference_cards.append({
            "key": key, "path": entry.get("path", ""), "rating": entry.get("rating"),
            "notes": entry.get("notes", ""), "traits": {
                field: entry.get(field) for field in
                ("composition", "whitespace", "density", "palette", "typography", "shape", "imagery", "mood")
                if entry.get(field)
            },
            "href": _relative_href(source, report_dir),
            "dimensions": item.get("dimensions_label", "dimensions unknown")
        })

    captures = []
    for shot in audit.get("snapshots", []):
        screenshot = shot.get("screenshot")
        if screenshot and Path(screenshot).is_file():
            captures.append({
                "name": shot.get("name", "viewport"), "width": shot.get("viewport", {}).get("width"),
                "height": shot.get("viewport", {}).get("height"),
                "href": _relative_href(screenshot, report_dir),
                "horizontal_overflow": shot.get("snapshot", {}).get("horizontalOverflow"),
                "page_errors": len(shot.get("page_errors", [])),
                "broken_images": len(shot.get("snapshot", {}).get("brokenImages", []))
            })

    prompt = f"""# Multimodal visual comparison — {page_name}

You are reviewing a real Chromium capture of a website page against user-approved design references.
The attached target screenshots are browser captures, not mockups. The reference images are explicitly rated 4 or 5 by the user. Compare design language and execution, not brand identity.

## Attach these exact images
Target screenshots:
{chr(10).join('- '+x['name']+': '+str(Path(audit['snapshots'][i]['screenshot']).name) for i,x in enumerate(captures))}
Approved design references:
{chr(10).join('- '+x['path']+' (rating '+str(x['rating'])+'/5)' for x in reference_cards) if reference_cards else '- No positive-rated reference images were found. Do not invent a comparison baseline.'}

## Review rules
- Distinguish direct visual observations from interpretation and recommendations.
- Compare composition, visual hierarchy, whitespace, density, palette, typography, geometry, image treatment, cropping, alignment, section rhythm and responsive behavior.
- Assess each viewport separately; do not assume the desktop design scales correctly to mobile.
- Use the DOM measurements and browser diagnostics in the accompanying JSON report as supporting evidence, not as a replacement for looking at images.
- Do not infer brand facts, product properties, certifications, performance claims or company identity from visual appearance.
- Do not recommend copying logos, text, distinctive brand marks or proprietary content from reference images.
- Do not propose edits to original/shared assets. Suggestions must target the page HTML or the isolated *-new CSS/JS files only.
- Do not claim an issue unless it is visible or supported by the supplied measurements. If uncertain, say so.
- Prioritize issues by impact; avoid cosmetic churn and preserve already successful design decisions.

## Return valid JSON only
Use this schema:
{{
  "page": "{page_name}",
  "overall_assessment": "short evidence-based summary",
  "reference_baseline": "available | insufficient",
  "strong_matches": [{{"trait":"", "evidence":"", "viewport":""}}],
  "issues": [
    {{
      "id":"V01",
      "priority":"critical | high | medium | low",
      "viewport":"desktop | tablet | mobile | all",
      "location":"section name, heading, or visible landmark",
      "observation":"what is visibly wrong",
      "evidence":"specific screenshot evidence or supplied browser metric",
      "likely_cause":"hypothesis, clearly marked as such",
      "recommended_change":"smallest effective correction",
      "target_file":"output/pages/{page_name} or one *-new file",
      "verification":"what should change in the next browser capture"
    }}
  ],
  "uncertainties": ["..."],
  "preserve": ["successful details that should not be changed"],
  "do_not_change_shared_assets": true
}}
Do not write code or claim you have changed files. This is an analysis handoff; the implementation and re-capture are separate controlled steps.
"""
    prompt_path = report_dir / f"{stem}.visual-review-prompt.md"
    prompt_path.write_text(prompt, encoding="utf-8")

    cards = []
    for shot in captures:
        cards.append(f"""<article class="card"><h2>{html.escape(shot['name'])} · {shot['width']}×{shot['height']}</h2>
<img src="{html.escape(shot['href'], quote=True)}" alt="{html.escape(shot['name'])}">
<p>Horizontal overflow: {shot['horizontal_overflow']} · broken images: {shot['broken_images']} · page errors: {shot['page_errors']}</p></article>""")
    refs = []
    for ref in reference_cards:
        trait_text = ", ".join(f"{k}: {', '.join(v) if isinstance(v,list) else v}" for k,v in ref["traits"].items())
        refs.append(f"""<article class="card"><h2>{html.escape(ref['path'])} · rating {ref['rating']}/5</h2>
<img src="{html.escape(ref['href'], quote=True)}" alt="{html.escape(ref['path'])}">
<p>{html.escape(ref['dimensions'])}</p><p>{html.escape(trait_text)}</p><p>{html.escape(ref['notes'])}</p></article>""")
    gallery = f"""<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Visual comparison · {html.escape(page_name)}</title><style>
*{{box-sizing:border-box}}body{{margin:0;background:#f4f6f8;color:#202832;font:15px/1.55 system-ui,sans-serif}}
main{{max-width:1500px;margin:auto;padding:24px}}h1{{margin:0}}h2{{font-size:16px;overflow-wrap:anywhere}}
.grid{{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,420px),1fr));gap:16px}}
.card{{background:white;border:1px solid #dce2e8;border-radius:8px;padding:14px;min-width:0}}
img{{width:100%;height:auto;max-height:760px;object-fit:contain;background:#e9edf1;border:1px solid #e1e5e9}}
.note{{color:#5c6875}}section{{margin-top:30px}}a{{overflow-wrap:anywhere}}
</style><main><h1>Visual comparison · {html.escape(page_name)}</h1>
<p class="note">Target screenshots are captured by Chromium. References below are only user-rated 4–5. This gallery does not calculate semantic similarity.</p>
<section><h2>Actual page captures</h2><div class="grid">{''.join(cards) or '<p>No screenshot files found.</p>'}</div></section>
<section><h2>Approved visual references</h2><div class="grid">{''.join(refs) or '<p>No positive-rated reference images were found. Add and review references before making taste-based comparisons.</p>'}</div></section>
<section><h2>Multimodal review handoff</h2><p>Open the prompt file next to this gallery, attach the exact screenshots and selected references to a multimodal model, then paste its JSON response into the project review workflow.</p>
<p><a href="{html.escape(prompt_path.name, quote=True)}">Open visual review prompt</a></p></section></main></html>"""
    gallery_path = report_dir / f"{stem}.visual-comparison.html"
    gallery_path.write_text(gallery, encoding="utf-8")
    manifest = {
        "schema_version": 1, "generated_at": datetime.now(timezone.utc).isoformat(),
        "page": page_name, "browser_audit": str(audit_file),
        "captures": captures, "positive_reference_count": len(reference_cards),
        "positive_references": reference_cards,
        "status": "comparison_packet_ready_for_multimodal_human_review",
        "limitations": [
            "This module assembles evidence and exact image paths; it does not itself run a vision model.",
            "Only explicit positive-rated references are used as taste baselines.",
            "The visual judgement must be returned by a multimodal reviewer and checked by a human before implementation."
        ],
        "approval": {"visual_comparison_reviewed": False, "fixes_approved": False, "html_generation_authorized": False},
        "gallery": str(gallery_path), "prompt": str(prompt_path)
    }
    manifest_path = report_dir / f"{stem}.visual-comparison.json"
    manifest_path.write_text(json.dumps(manifest, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    return manifest
