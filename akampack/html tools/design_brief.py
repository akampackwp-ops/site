"""Build a traceable page-design brief from prepared project evidence."""
from __future__ import annotations
import json
from datetime import datetime, timezone
from pathlib import Path
def _load(path, default):
    try: return json.loads(Path(path).read_text(encoding="utf-8"))
    except (OSError, ValueError): return default
def build_design_brief(output_dir, page_name, goal="", audience="", primary_action=""):
    out = Path(output_dir)
    docs = _load(out / "brand-docs-index.json", [])
    images = _load(out / "images-index.json", [])
    profile = _load(out / "visual-profile.json", {})
    classes = _load(out / "class-library.json", {})
    code = _load(out / "code-intelligence.json", {})
    docs = [{"path": x.get("path"), "headings": x.get("headings", []), "warning": x.get("warning")} for x in docs if isinstance(x, dict) and x.get("path")] if isinstance(docs, list) else []
    image_items = [{"path": x.get("path"), "format": x.get("format"), "width": x.get("width"), "height": x.get("height"), "visual_analysis_status": "not_semantically_reviewed"} for x in images if isinstance(x, dict) and x.get("path")] if isinstance(images, list) else []
    vision = profile.get("multimodal_vision_profile", {}) if isinstance(profile, dict) else {}
    refs = profile.get("positive_examples", []) if isinstance(profile, dict) else []
    confidence = profile.get("confidence", "insufficient_data") if isinstance(profile, dict) else "insufficient_data"
    brief = {"schema_version": 1, "generated_at": datetime.now(timezone.utc).isoformat(),
      "page": {"filename": page_name, "goal": goal.strip(), "audience": audience.strip(), "primary_action": primary_action.strip()},
      "evidence": {"brand_document_sources": docs, "company_images": image_items, "positive_design_references": refs,
        "visual_evidence_level": confidence, "human_preferred_traits": profile.get("preferred_traits", {}),
        "model_observed_reference_traits": vision.get("reference_traits_from_positive_examples", {}),
        "traits_to_avoid": profile.get("avoid_traits", []), "brand_image_visual_observations": vision.get("brand_visual_assets", []),
        "existing_class_library_entry_count": len(classes) if isinstance(classes, dict) else 0,
        "code_intelligence_sections": sorted(code) if isinstance(code, dict) else []},
      "creative_decisions_required": ["Propose two materially different art directions grounded in reviewed references.",
        "Explain reused recurring traits and incidental details intentionally not copied.",
        "Map each section to a reviewed company image or identify the asset gap.",
        "Derive page narrative, section order, content hierarchy, and conversion path from goal and sourced brand documents.",
        "Define desktop, tablet, and mobile behavior for each major layout.",
        "Inspect existing CSS/JS definitions and published HTML patterns before proposing new classes or behaviors."],
      "hard_constraints": ["Brand facts, official names, specifications, numbers, certifications, and claims must cite docs-brand sources.",
        "Visual model observations are not verified company facts.", "Reference images guide design preference; company images represent actual brand assets.",
        "Never infer image subject or product suitability from filename, dimensions, or pixel statistics.",
        "Keep shared source assets read-only; put justified additions only in *-new files.",
        "No inline CSS, JavaScript, or event handlers in production HTML.",
        "Do not generate final HTML until art direction and section architecture are explicitly selected."],
      "readiness": {"brand_documents_available": bool(docs), "company_images_available": bool(image_items),
        "positive_reference_count": len(refs), "visual_profile_confidence": confidence,
        "semantic_brand_image_reviews": len(vision.get("brand_visual_assets", [])), "ready_for_final_html": False,
        "reason": "Planning brief only; art direction, section map, source-backed copy, and browser review remain."}}
    stem = Path(page_name).stem
    jp, mp = out / "pages" / (stem + ".design-brief.json"), out / "pages" / (stem + ".design-brief.md")
    jp.parent.mkdir(parents=True, exist_ok=True)
    jp.write_text(json.dumps(brief, ensure_ascii=False, indent=2) + "\\n", encoding="utf-8")
    lines = ["# Design brief: " + page_name, "", "- Goal: " + (goal or "[Define page goal]"), "- Audience: " + (audience or "[Define audience]"),
      "- Primary action: " + (primary_action or "[Define action]"), "- Visual evidence: " + confidence, "- Positive references: " + str(len(refs)), "", "## Brand source documents"]
    lines += ["- docs-brand/" + x["path"] for x in docs] or ["- No indexed brand documents; do not write factual claims."]
    lines += ["", "## Positive reference traits"]
    traits = vision.get("reference_traits_from_positive_examples", {})
    for field, values in traits.items(): lines.append("- " + field + ": " + ", ".join(x.get("value", "") for x in values))
    if not traits: lines.append("- No reviewed AI vision traits; do not claim a learned style.")
    lines += ["", "## Company image inventory"]
    lines += ["- images/" + x["path"] + " — semantic review required" for x in image_items] or ["- No company images indexed."]
    lines += ["", "## Existing implementation intelligence", "- Class-library entries: " + str(brief["evidence"]["existing_class_library_entry_count"]),
      "- Inspect CMS_CODE_INTELLIGENCE.md, class-library.json, html-patterns.json, and code-intelligence.json.", "", "## Required decisions",
      "1. Present two different art directions and explain evidence and trade-offs.", "2. Select one direction only after review.",
      "3. Propose page narrative and section architecture from the goal and sourced brand knowledge.",
      "4. Map sections to reviewed company images or identify missing assets.", "5. Define responsive behavior and accessible interaction states.",
      "6. Verify existing shared CSS/JS before adding code.", "", "## Guardrails"]
    lines += ["- " + x for x in brief["hard_constraints"]]
    lines += ["", "Final HTML is not approved by this planning brief."]
    mp.write_text("\\n".join(lines) + "\\n", encoding="utf-8")
    return {"json": str(jp), "markdown": str(mp), "brief": brief}