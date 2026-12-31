"""Build a human-reviewable CSS fix brief from real-browser audit evidence."""
from __future__ import annotations

import json
import os
import re
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import unquote, urlsplit

from change_control import ASSET_MARKERS


def _read_json(path):
    try:
        value = json.loads(Path(path).read_text(encoding="utf-8-sig"))
    except (OSError, json.JSONDecodeError) as exc:
        raise SystemExit(f"Cannot read browser audit JSON: {exc}") from exc
    if not isinstance(value, dict) or not isinstance(value.get("snapshots"), list):
        raise SystemExit("Input is not a supported browser-audit report.")
    return value


def _editable_target(source, output_root):
    if not source or source == "inline stylesheet":
        return None
    parsed = urlsplit(str(source))
    if parsed.scheme not in ("", "file"):
        return None
    raw_path = unquote(parsed.path) if parsed.scheme == "file" else str(source)
    if os.name == "nt" and re.match(r"^/[A-Za-z]:/", raw_path):
        raw_path = raw_path[1:]
    candidate = Path(raw_path)
    if not candidate.is_absolute():
        return None
    try:
        resolved = candidate.resolve(strict=True)
        root = Path(output_root).resolve(strict=True)
        resolved.relative_to(root)
    except (OSError, ValueError):
        return None
    if resolved.name not in ASSET_MARKERS or not resolved.is_file():
        return None
    return resolved.name


def build_browser_fix_draft(audit_path, page_name, output_root, output_dir=None):
    audit = _read_json(audit_path)
    page = Path(page_name).name
    if page != page_name or not page.lower().endswith(".html"):
        raise SystemExit("Page name must be a simple HTML filename.")
    out = Path(output_root).resolve()
    dest = Path(output_dir).resolve() if output_dir else out / "pages"
    dest.mkdir(parents=True, exist_ok=True)

    priorities = {}
    for item in audit.get("summary", {}).get("priority_findings", []):
        priorities[(item.get("viewport"), item.get("type"))] = item.get("priority", "review")

    findings = []
    seen = set()

    def add_finding(viewport, kind, element, extra=None):
        identity = (
            viewport, kind, element.get("id", ""), tuple(element.get("classes", [])),
            element.get("tag", ""), element.get("text", "")[:80]
        )
        if identity in seen:
            return
        seen.add(identity)
        evidence = element.get("cssEvidence") or {}
        rules = evidence.get("matchedRules") or []
        inline = evidence.get("inlineDeclarations") or []
        sources = []
        for rule in rules:
            source = rule.get("source", "")
            sources.append({
                "source": source,
                "selector": rule.get("selector", ""),
                "context": rule.get("context", []),
                "declarations": rule.get("declarations", []),
                "editable_target": _editable_target(source, out)
            })
        findings.append({
            "id": f"F{len(findings)+1:03d}",
            "viewport": viewport,
            "kind": kind,
            "priority": priorities.get((viewport, kind), "review"),
            "element": {
                "tag": element.get("tag", ""),
                "id": element.get("id", ""),
                "classes": element.get("classes", []),
                "text": element.get("text", ""),
                "rect": element.get("rect"),
                "position": element.get("position", "")
            },
            "measurement": extra or {},
            "css_evidence": sources,
            "inline_declarations": inline,
            "editable_targets": sorted({x["editable_target"] for x in sources if x["editable_target"]}),
            "recommendation": (
                "Inspect the matched declarations and confirm intended design before proposing a minimal change."
                if sources or inline else
                "No readable matching CSS evidence; inspect computed styles and stylesheet access manually."
            ),
            "patch": {
                "created": False,
                "reason": "A browser symptom does not determine the intended design value. Supply an exact unique source anchor and reviewed replacement in a separate change specification."
            }
        })

    for snapshot in audit["snapshots"]:
        viewport = snapshot.get("name", "unknown")
        layout = snapshot.get("snapshot", {}).get("layoutDiagnostics", {})
        for item in layout.get("textClippingCandidates", []):
            add_finding(viewport, "text-clipping-candidate", item, {
                "scroll_difference": item.get("scrollDifference")
            })
        for item in layout.get("smallTouchTargets", []):
            add_finding(viewport, "small-touch-target", item, {
                "width": item.get("targetWidth"), "height": item.get("targetHeight")
            })
        for pair in layout.get("floatingControlOverlaps", []):
            add_finding(viewport, "floating-control-overlap", pair.get("floating", {}), {
                "overlap_ratio": pair.get("overlapRatio"),
                "overlap_width": pair.get("overlapWidth"),
                "overlap_height": pair.get("overlapHeight"),
                "other_element": pair.get("other", {})
            })

    result = {
        "schema_version": 1,
        "created_at": datetime.now(timezone.utc).isoformat(),
        "status": "review_required_no_patch_generated",
        "page": page,
        "source_audit": str(Path(audit_path).resolve()),
        "finding_count": len(findings),
        "findings": findings,
        "responsive_patterns": audit.get("summary", {}).get("responsive_patterns", []),
        "change_control": {
            "next_command": "change-plan",
            "requires_human_authored_exact_anchor": True,
            "requires_explicit_approval": True,
            "source_files_modified": False,
            "apply_or_rollback_performed": False
        },
        "limitations": [
            "Browser overlap and clipping signals are heuristic observations, not proof of a design defect.",
            "Matched CSS rules may be incomplete when stylesheets are cross-origin or inaccessible to the browser.",
            "A matching selector does not prove which declaration caused the symptom; cascade, specificity, inheritance and runtime states matter.",
            "The tool deliberately does not invent replacement values or write patches. A human must inspect the screenshot and author a minimal exact-match change specification.",
            "Only existing isolated *-new assets inside the output directory are marked as editable targets; shared production assets are never targets."
        ]
    }
    stem = Path(page).stem
    json_path = dest / f"{stem}.browser-fix-draft.json"
    md_path = dest / f"{stem}.browser-fix-draft.md"
    json_path.write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    lines = [
        f"# Browser fix draft: {page}", "",
        "- Status: review required; no patch was generated or applied.",
        f"- Source audit: {result['source_audit']}",
        f"- Findings: {len(findings)}", "",
        "## Findings"
    ]
    if not findings:
        lines.append("- No supported clipping, small-target or floating-overlap candidates were present in this audit.")
    for finding in findings:
        el = finding["element"]
        identity = el["id"] or " ".join(el["classes"]) or el["tag"] or "element"
        lines += [
            f"### {finding['id']} · {finding['priority']} · {finding['viewport']} · {finding['kind']}",
            f"- Element: {identity}",
            f"- Text: {el['text'][:160] or '[no text]'}",
            f"- Measurement: {json.dumps(finding['measurement'], ensure_ascii=False)}",
            f"- Recommendation: {finding['recommendation']}"
        ]
        for rule in finding["css_evidence"]:
            declarations = ", ".join(
                f"{x.get('property')}: {x.get('value')}" for x in rule["declarations"]
            )
            lines.append(
                f"- CSS: {rule['selector'] or '[unknown selector]'} · {rule['source'] or '[unknown source]'} · {declarations or '[no relevant declarations]'}"
            )
            lines.append(f"- Editable isolated asset: {rule['editable_target'] or 'not verified'}")
        if finding["inline_declarations"]:
            lines.append(f"- Inline declarations: {json.dumps(finding['inline_declarations'], ensure_ascii=False)}")
        lines.append(f"- Patch: not generated — {finding['patch']['reason']}")
        lines.append("")
    lines += ["", "## Cross-viewport context"]
    patterns = result["responsive_patterns"]
    if patterns:
        for pattern in patterns[:40]:
            element = pattern.get("element", {})
            identity = element.get("id") or " ".join(element.get("classes", [])) or element.get("tag") or "element"
            lines.append(
                f"- {pattern.get('kind')} · {identity} · observed on: "
                f"{', '.join(pattern.get('viewports', [])) or 'unknown'} · "
                f"{pattern.get('interpretation', '')}"
            )
            for context in pattern.get("css_contexts", [])[:6]:
                lines.append(
                    f"  - CSS context · {context.get('viewport')} · "
                    f"{context.get('condition')} · {context.get('status')}"
                )
    else:
        lines.append("- No cross-viewport grouping was included in the source audit.")
    lines += [
        "## Controlled correction workflow",
        "1. Open the matching viewport screenshot and confirm the issue is real and unintended.",
        "2. Inspect the selector, cascade, media query and existing design intent.",
        "3. Write a minimal exact-match JSON change specification targeting only the page HTML or its isolated *-new block.",
        "4. Run change-plan and inspect the unified diff; rejected or ambiguous anchors must be corrected, not bypassed.",
        "5. Apply only with the explicit --approve flag, then rerun browser-audit and compare before/after.",
        "6. Roll back with change-rollback if the result regresses.",
        "",
        "No source file was modified. No design approval or release authorization was granted."
    ]
    md_path.write_text("\n".join(lines) + "\n", encoding="utf-8")
    result["json_path"] = str(json_path)
    result["markdown_path"] = str(md_path)
    return result
