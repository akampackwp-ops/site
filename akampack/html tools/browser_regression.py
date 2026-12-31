"""Compare Chromium audits for responsive regressions and reviewable layout shifts."""
from __future__ import annotations

import html
import json
import os
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import quote


def _read(path):
    try:
        data = json.loads(Path(path).read_text(encoding="utf-8-sig"))
    except (OSError, json.JSONDecodeError) as exc:
        raise SystemExit(f"Cannot read browser audit JSON {path}: {exc}") from exc
    if not isinstance(data, dict) or not isinstance(data.get("snapshots"), list):
        raise SystemExit(f"Invalid browser audit report: {path}")
    return data


def _count(value):
    return len(value) if isinstance(value, list) else 0


def _metrics(shot):
    snap = shot.get("snapshot", {})
    diagnostics = snap.get("layoutDiagnostics", {})
    images = snap.get("images", [])
    return {
        "horizontal_overflow": bool(snap.get("horizontalOverflow")),
        "broken_images": _count(snap.get("brokenImages")),
        "page_errors": _count(shot.get("page_errors")),
        "console_errors": _count(shot.get("console_errors")),
        "failed_requests": _count(shot.get("failed_requests")),
        "direction_mismatches": snap.get("directionDiagnostics", {}).get("directionMismatches"),
        "mixed_script_samples": snap.get("directionDiagnostics", {}).get("mixedScriptSamples"),
        "font_status": snap.get("fonts", {}).get("status"),
        "font_checks_failed": sum(x.get("regular") is False for x in snap.get("fonts", {}).get("checks", [])),
        "clipped_overflow_candidates": _count(snap.get("clippedOverflowCandidates")),
        "text_clipping_candidates": _count(diagnostics.get("textClippingCandidates")),
        "small_touch_targets": _count(diagnostics.get("smallTouchTargets")),
        "floating_control_overlaps": _count(diagnostics.get("floatingControlOverlaps")),
        "image_crop_candidates": sum(
            (image.get("cropRatioDelta") or 0) > 0.35 and image.get("objectFit") in {"cover", "fill"}
            for image in images if isinstance(image, dict)
        ),
        "images": _count(images),
        "sections": _count(snap.get("sections")),
        "screenshot": shot.get("screenshot"),
        "navigation_error": bool(shot.get("navigation_error")),
    }


def _section_key(item):
    tag = str(item.get("tag") or "element").lower()
    element_id = str(item.get("id") or "").strip()
    if element_id:
        return f"{tag}#{element_id}"
    classes = [str(x) for x in item.get("classes", [])[:3] if x]
    if classes:
        return f"{tag}.{'.'.join(classes)}"
    text = " ".join(str(item.get("text") or "").split())[:70].casefold()
    return f"{tag}:{text}"


def _section_map(snapshot):
    result = {}
    occurrences = {}
    for item in snapshot.get("sections", []) if isinstance(snapshot.get("sections"), list) else []:
        if not isinstance(item, dict) or not isinstance(item.get("rect"), dict):
            continue
        base = _section_key(item)
        occurrences[base] = occurrences.get(base, 0) + 1
        key = f"{base}::#{occurrences[base]}"
        result[key] = {**item, "_occurrence": occurrences[base]}
    return result


def _compare_section_geometry(before_shot, after_shot):
    old_map = _section_map(before_shot.get("snapshot", {}))
    new_map = _section_map(after_shot.get("snapshot", {}))
    viewport = after_shot.get("viewport") or before_shot.get("viewport") or {}
    viewport_height = float(viewport.get("height") or 844)
    viewport_width = float(viewport.get("width") or 390)
    changes = []
    for key in old_map.keys() | new_map.keys():
        old, new = old_map.get(key), new_map.get(key)
        if old is None:
            changes.append({"element": key, "kind": "new_element", "status": "needs_review"})
            continue
        if new is None:
            changes.append({"element": key, "kind": "element_missing_after", "status": "needs_review",
                            "before": old.get("rect")})
            continue
        a, b = old["rect"], new["rect"]
        deltas = {
            "x": round(float(b.get("x", 0)) - float(a.get("x", 0)), 2),
            "y": round(float(b.get("y", 0)) - float(a.get("y", 0)), 2),
            "width": round(float(b.get("width", 0)) - float(a.get("width", 0)), 2),
            "height": round(float(b.get("height", 0)) - float(a.get("height", 0)), 2),
        }
        changed = (
            abs(deltas["x"]) > max(24, viewport_width * 0.06)
            or abs(deltas["y"]) > max(32, viewport_height * 0.08)
            or abs(deltas["width"]) > max(24, float(a.get("width", 0)) * 0.08)
            or abs(deltas["height"]) > max(28, float(a.get("height", 0)) * 0.10)
        )
        if not changed:
            continue
        old_width, old_height = float(a.get("width", 0)), float(a.get("height", 0))
        new_width, new_height = float(b.get("width", 0)), float(b.get("height", 0))
        collapsed = (
            (old_width > 60 and new_width < max(24, old_width * 0.25))
            or (old_height > 60 and new_height < max(12, old_height * 0.25))
        )
        changes.append({
            "element": key, "kind": "geometry_changed",
            "status": "high_attention_needs_review" if collapsed else "needs_review",
            "before": a, "after": b, "delta": deltas,
            "possible_collapse": collapsed,
        })
    return changes


def _relative_href(source, report_dir):
    if not source:
        return ""
    try:
        rel = os.path.relpath(Path(source).resolve(), report_dir.resolve())
    except (OSError, ValueError):
        return ""
    return "/".join(quote(part) for part in Path(rel).as_posix().split("/"))


def compare_browser_audits(before_path, after_path, output_dir=None, page_name=None):
    before, after = _read(before_path), _read(after_path)
    bmap = {x.get("name"): x for x in before["snapshots"] if isinstance(x, dict) and x.get("name")}
    amap = {x.get("name"): x for x in after["snapshots"] if isinstance(x, dict) and x.get("name")}
    names = list(dict.fromkeys(list(bmap) + list(amap)))
    rows = []
    lower_better = (
        "broken_images", "page_errors", "console_errors", "failed_requests",
        "direction_mismatches", "font_checks_failed", "clipped_overflow_candidates",
        "text_clipping_candidates", "small_touch_targets", "floating_control_overlaps",
        "image_crop_candidates",
    )
    for name in names:
        if name not in bmap or name not in amap:
            rows.append({
                "viewport": name, "status": "not_comparable",
                "before": _metrics(bmap[name]) if name in bmap else None,
                "after": _metrics(amap[name]) if name in amap else None,
                "layout_changes": [],
            })
            continue
        old, new = _metrics(bmap[name]), _metrics(amap[name])
        changes = []
        for key in lower_better:
            if old[key] is not None and new[key] is not None and new[key] != old[key]:
                changes.append({
                    "metric": key, "before": old[key], "after": new[key],
                    "result": "improved" if new[key] < old[key] else "regressed",
                })
        if old["horizontal_overflow"] != new["horizontal_overflow"]:
            changes.append({
                "metric": "horizontal_overflow", "before": old["horizontal_overflow"],
                "after": new["horizontal_overflow"],
                "result": "improved" if old["horizontal_overflow"] else "regressed",
            })
        if old["font_status"] != new["font_status"]:
            changes.append({
                "metric": "font_status", "before": old["font_status"],
                "after": new["font_status"], "result": "changed_review",
            })
        if old["navigation_error"] != new["navigation_error"]:
            changes.append({
                "metric": "navigation_error", "before": old["navigation_error"],
                "after": new["navigation_error"],
                "result": "improved" if old["navigation_error"] else "regressed",
            })
        layout_changes = _compare_section_geometry(bmap[name], amap[name])
        pixel_diff = {"status": "unavailable", "reason": "Before/after screenshot path unavailable."}
        if old.get("screenshot") and new.get("screenshot"):
            from pixel_diff import compare_pngs
            heatmap_path = None
            if output_dir:
                page_stem = Path(page_name or after.get("page") or "page").stem
                safe_viewport = "".join(char if char.isalnum() or char in "-_" else "_" for char in str(name))[:40] or "viewport"
                heatmap_path = Path(output_dir) / f"{page_stem}.{safe_viewport}.pixel-diff.png"
            pixel_diff = compare_pngs(
                old["screenshot"], new["screenshot"], heatmap_path=heatmap_path,
                before_regions=bmap[name].get("snapshot", {}).get("visualRegions", []),
                after_regions=amap[name].get("snapshot", {}).get("visualRegions", []),
            )
            if pixel_diff.get("status") == "dimension_mismatch":
                changes.append({"metric": "pixel_diff_dimensions", "before": pixel_diff.get("before_dimensions"),
                                "after": pixel_diff.get("after_dimensions"), "result": "changed_review"})
            elif pixel_diff.get("status") == "compared" and pixel_diff.get("changed_pixels", 0) > 0:
                changes.append({"metric": "pixel_diff", "before": 0,
                                "after": pixel_diff.get("changed_percent"), "result": "changed_review"})
        outcomes = {x["result"] for x in changes}
        if "regressed" in outcomes:
            status = "regression_detected"
        elif layout_changes:
            status = "layout_changed_needs_review"
        elif "improved" in outcomes:
            status = "measurable_improvement"
        elif changes:
            status = "changed_needs_review"
        else:
            status = "no_measurable_change"
        rows.append({
            "viewport": name, "status": status, "before": old, "after": new,
            "changes": changes, "layout_changes": layout_changes, "pixel_diff": pixel_diff,
        })

    regression = sum(x["status"] == "regression_detected" for x in rows)
    improvements = sum(x["status"] == "measurable_improvement" for x in rows)
    geometry_review = sum(len(x.get("layout_changes", [])) for x in rows)
    pixel_compared = sum(x.get("pixel_diff", {}).get("status") == "compared" for x in rows)
    pixel_changed = sum(x.get("pixel_diff", {}).get("status") == "compared" and x.get("pixel_diff", {}).get("changed_pixels", 0) > 0 for x in rows)
    if regression:
        overall = "regressions_detected"
    elif geometry_review:
        overall = "layout_changes_need_review"
    elif improvements:
        overall = "improvement_observed"
    else:
        overall = "no_measurable_improvement"

    result = {
        "schema_version": 2,
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "page": page_name or after.get("page") or after.get("target"),
        "before_report": str(Path(before_path)),
        "after_report": str(Path(after_path)),
        "summary": {
            "viewports_compared": sum(x["status"] != "not_comparable" for x in rows),
            "regression_viewports": regression,
            "improved_viewports": improvements,
            "layout_changes_needing_review": geometry_review,
            "pixel_diff_viewports_compared": pixel_compared,
            "pixel_diff_viewports_changed": pixel_changed,
            "status": overall,
        },
        "viewports": rows,
        "approval": {
            "regression_free": False, "visual_review_complete": False,
            "production_ready": False,
        },
        "limitations": [
            "This comparison combines DOM/browser diagnostics, element geometry and bounded sampled PNG pixel differences; it does not provide semantic visual understanding.",
            "Section candidates are heuristic DOM samples; new, missing, or moved candidates require human interpretation.",
            "Content changes can legitimately move or resize sections; geometry changes are review flags, not automatic failures.",
            "A result without measured regressions is not proof of visual equivalence or production readiness.",
            "Pixel differences are sampled evidence only; DOM region attribution is approximate spatial overlap and does not prove CSS causation.",
            "CSS selectors and declarations are reported only when captured from readable stylesheets; cross-origin or inaccessible rules may be absent.",
            "Open the paired screenshots at the same viewport to inspect typography, image crop, color, spacing, and visual hierarchy.",
        ],
    }

    if output_dir:
        out = Path(output_dir)
        out.mkdir(parents=True, exist_ok=True)
        stem = Path(result["page"] or "page").stem
        json_path = out / (stem + ".browser-regression.json")
        md_path = out / (stem + ".browser-regression.md")
        gallery_path = out / (stem + ".browser-regression.html")
        report_dir = gallery_path.parent
        for row in rows:
            old_shot = bmap.get(row["viewport"], {})
            new_shot = amap.get(row["viewport"], {})
            row["before_screenshot"] = old_shot.get("screenshot")
            row["after_screenshot"] = new_shot.get("screenshot")
            row["before_screenshot_href"] = _relative_href(row["before_screenshot"], report_dir)
            row["after_screenshot_href"] = _relative_href(row["after_screenshot"], report_dir)
            row["heatmap_href"] = _relative_href(row.get("pixel_diff", {}).get("heatmap_path"), report_dir)
        json_path.write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        lines = [
            "# Browser regression comparison — " + str(result["page"]), "",
            f"- Status: {result['summary']['status']}",
            f"- Viewports compared: {result['summary']['viewports_compared']}",
            f"- Regression viewports: {regression}",
            f"- Layout changes requiring review: {geometry_review}", "",
        ]
        for row in rows:
            lines += ["## " + row["viewport"] + " — " + row["status"]]
            for change in row.get("changes", []):
                lines.append(f"- {change['metric']}: {change['before']} → {change['after']} ({change['result']})")
            pixel = row.get("pixel_diff", {})
            if pixel.get("status") == "compared":
                lines.append(f"- Pixel comparison: {pixel.get('changed_percent')}% sampled pixels changed; mean channel delta {pixel.get('mean_absolute_channel_delta')} (review evidence only)")
                attribution = pixel.get("region_attribution", {})
                for side in ("after", "before"):
                    for region in attribution.get(side, [])[:8]:
                        rules = region.get("matched_css_rules", [])[:3]
                        selectors = ", ".join(rule.get("selector", "") for rule in rules if rule.get("selector"))
                        sources = ", ".join(rule.get("source", "") for rule in rules if rule.get("source"))
                        contexts = ", ".join(context for rule in rules for context in rule.get("context", []) if context)
                        inline = ", ".join(f"{item.get('property')}: {item.get('value')}" for item in region.get("inline_declarations", [])[:6])
                        computed = ", ".join(f"{key}: {value}" for key, value in list((region.get("computed_style") or {}).items())[:12])
                        lines.append(
                            f"- Changed area · {side} · {region.get('element')} · {region.get('changed_samples')} changed samples "
                            f"· CSS selector: {selectors or 'not captured'} · source: {sources or 'not captured'} "
                            f"· context: {contexts or 'none captured'} · inline: {inline or 'none captured'} "
                            f"· computed: {computed or 'not captured'}"
                        )
                for style_change in attribution.get("computed_style_changes", [])[:12]:
                    values = ", ".join(f"{item['property']}: {item['before']} → {item['after']}" for item in style_change.get("properties", [])[:12])
                    lines.append(f"- Computed style changed · {style_change.get('element')} · {values}")
                for candidate in attribution.get("likely_css_causes", [])[:5]:
                    props = ", ".join(
                        f"{item.get('property')}: {item.get('before')} → {item.get('after')}"
                        for item in candidate.get("changed_properties", [])[:5]
                    )
                    selectors = ", ".join(candidate.get("selectors", [])[:5])
                    sources = ", ".join(candidate.get("sources", [])[:4])
                    lines.append(
                        f"- Likely CSS cause candidate · {candidate.get('label')} · {candidate.get('element')} "
                        f"· score {candidate.get('score')}/100 · {candidate.get('confidence')} confidence "
                        f"· properties: {props or 'not captured'} · selectors: {selectors or 'not captured'} "
                        f"· sources: {sources or 'not captured'} · {candidate.get('reason')} "
                        f"· hypothesis only; human review required"
                    )
            elif pixel.get("status") != "unavailable":
                lines.append(f"- Pixel comparison: {pixel.get('status')} — {pixel.get('reason', '')}")
            for change in row.get("layout_changes", []):
                lines.append(
                    f"- Layout · {change['kind']} · {change['element']} · {change['status']}"
                    + (f" · delta {change.get('delta')}" if change.get("delta") else "")
                )
        lines += ["", "## Required review"] + ["- " + x for x in result["limitations"]]
        md_path.write_text("\n".join(lines) + "\n", encoding="utf-8")

        cards = []
        for row in rows:
            before_href, after_href = row.get("before_screenshot_href"), row.get("after_screenshot_href")
            before_img = f'<img src="{html.escape(before_href, quote=True)}" alt="Before {html.escape(row["viewport"])}">' if before_href else "<p>Before screenshot unavailable.</p>"
            after_img = f'<img src="{html.escape(after_href, quote=True)}" alt="After {html.escape(row["viewport"])}">' if after_href else "<p>After screenshot unavailable.</p>"
            details = []
            for change in row.get("changes", []):
                details.append(f'<li>{html.escape(change["metric"])}: {html.escape(str(change["before"]))} → {html.escape(str(change["after"]))} ({html.escape(change["result"])})</li>')
            pixel = row.get("pixel_diff", {})
            if pixel.get("status") == "compared":
                details.append(f'<li>Pixel comparison: {pixel.get("changed_percent")}% changed; mean channel delta {pixel.get("mean_absolute_channel_delta")} (review only)</li>')
                attribution = pixel.get("region_attribution", {})
                for side in ("after", "before"):
                    regions = attribution.get(side, [])
                    if regions:
                        details.append(f'<li><strong>DOM regions with spatial overlap ({html.escape(side)}):</strong><ul>')
                        for region in regions[:8]:
                            rules = region.get("matched_css_rules", [])[:3]
                            selectors = ", ".join(rule.get("selector", "") for rule in rules if rule.get("selector"))
                            sources = ", ".join(rule.get("source", "") for rule in rules if rule.get("source"))
                            contexts = ", ".join(context for rule in rules for context in rule.get("context", []) if context)
                            declarations = "; ".join(
                                f'{decl.get("property")}: {decl.get("value")}'
                                for rule in rules[:2] for decl in rule.get("declarations", [])[:4]
                            )
                            inline = "; ".join(
                                f'{decl.get("property")}: {decl.get("value")}'
                                for decl in region.get("inline_declarations", [])[:6]
                            )
                            details.append(
                                f'<li>{html.escape(region.get("element", "element"))} · {region.get("changed_samples")} samples · '
                                f'{html.escape(region.get("text", "")[:90])} · '
                                f'Selector: {html.escape(selectors or "no captured matched selector")} · '
                                f'Source: {html.escape(sources or "not captured")} · '
                                f'Context: {html.escape(contexts or "none captured")} · '
                                f'CSS: {html.escape(declarations or "not captured")} · '
                                f'Inline: {html.escape(inline or "none captured")}</li>'
                            )
                        details.append('</ul><small>Spatial overlap is not proof of CSS causation.</small></li>')
                style_changes = attribution.get("computed_style_changes", [])
                if style_changes:
                    details.append('<li><strong>Computed CSS value changes:</strong><ul>')
                    for style_change in style_changes[:12]:
                        details.append(f'<li>{html.escape(style_change.get("element", "element"))}: ')
                        values = "; ".join(
                            f'{item.get("property")}: {item.get("before")} → {item.get("after")}'
                            for item in style_change.get("properties", [])[:16]
                        )
                        details.append(f'{html.escape(values)}</li>')
                    details.append('</ul><small>Computed values show the browser result; matched rules are candidate evidence, not a complete cascade trace.</small></li>')
                candidates = attribution.get("likely_css_causes", [])
                if candidates:
                    details.append('<li><strong>Ranked likely CSS cause candidates (heuristic):</strong><ol>')
                    for candidate in candidates[:5]:
                        props = "; ".join(
                            f'{item.get("property")}: {item.get("before")} → {item.get("after")}'
                            for item in candidate.get("changed_properties", [])[:5]
                        )
                        selectors = ", ".join(candidate.get("selectors", [])[:5])
                        sources = ", ".join(candidate.get("sources", [])[:4])
                        details.append(
                            f'<li><strong>{html.escape(candidate.get("label", "CSS candidate"))}</strong> · '
                            f'{html.escape(candidate.get("element", "element"))} · score {candidate.get("score")}/100 · '
                            f'{html.escape(candidate.get("confidence", "low"))} confidence · '
                            f'{html.escape(props or "no computed property delta")} · '
                            f'Selectors: {html.escape(selectors or "not captured")} · '
                            f'Sources: {html.escape(sources or "not captured")} · '
                            f'{html.escape(candidate.get("reason", ""))}</li>'
                        )
                    details.append('</ol><small>Heuristic hypotheses only. They do not prove CSS causation or identify the winning cascade declaration.</small></li>')
                if row.get("heatmap_href"):
                    href = html.escape(row["heatmap_href"], quote=True)
                    details.append(f'<li>Difference heatmap (red = sampled pixel change):<br><a href="{href}">Open heatmap</a><br><img class="heatmap" src="{href}" alt="Sampled pixel difference heatmap"></li>')
            elif pixel.get("status") != "unavailable":
                details.append(f'<li>Pixel comparison: {html.escape(str(pixel.get("status")))} — {html.escape(str(pixel.get("reason", "")))}</li>')
            for change in row.get("layout_changes", []):
                delta = change.get("delta", {})
                details.append(f'<li>Layout: {html.escape(change["element"])} — {html.escape(change["status"])}; Δ {html.escape(json.dumps(delta, ensure_ascii=False))}</li>')
            cards.append(
                f'<article class="card"><h2>{html.escape(row["viewport"])} · {html.escape(row["status"])}</h2>'
                f'<div class="pair"><section><h3>Before</h3>{before_img}</section>'
                f'<section><h3>After</h3>{after_img}</section></div>'
                f'<ul>{"".join(details) or "<li>No measured change.</li>"}</ul></article>'
            )
        gallery = (
            '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            f'<title>Before / after browser comparison · {html.escape(str(result["page"]))}</title>'
            '<style>*{box-sizing:border-box}body{margin:0;background:#f4f6f8;color:#202832;font:15px/1.5 system-ui,sans-serif}'
            'main{max-width:1600px;margin:auto;padding:24px}.grid{display:grid;gap:18px}.card{background:#fff;border:1px solid #dce2e8;border-radius:8px;padding:16px}'
            '.pair{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.pair section{min-width:0}.pair img{display:block;width:100%;height:auto;border:1px solid #dce2e8;background:#eef1f4}'
            'h1{margin-top:0}h2{font-size:18px}h3{font-size:15px}@media(max-width:760px){.pair{grid-template-columns:1fr}}'
            '</style><main>'
            f'<h1>Before / after browser comparison · {html.escape(str(result["page"]))}</h1>'
            f'<p>Status: {html.escape(overall)} · Geometry changes requiring review: {geometry_review} · Pixel comparisons: {pixel_compared} viewport(s), changed: {pixel_changed}</p>'
            f'<div class="grid">{"".join(cards)}</div>'
            '<p>DOM geometry and sampled pixel differences are diagnostic evidence, not a semantic visual judgement. Human review remains required.</p>'
            '</main></html>'
        )
        gallery_path.write_text(gallery, encoding="utf-8")
        result["json_path"] = str(json_path)
        result["markdown_path"] = str(md_path)
        result["gallery_path"] = str(gallery_path)
        json_path.write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    return result
