"""Create a reviewable page architecture from explicit goals and indexed evidence.

This module proposes structure, not final copy or production code. It never treats
filenames or pixel metrics as semantic evidence and never invents brand facts.
"""
from __future__ import annotations

import json
import re
from datetime import datetime, timezone
from pathlib import Path


def _load(path, default):
    try:
        return json.loads(Path(path).read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return default


def _words(value):
    return [x for x in re.findall(r"[\w\u0600-\u06ff]+", str(value or "").casefold()) if len(x) > 2]


def _vision_assets(profile):
    vision = profile.get("multimodal_vision_profile", {}) if isinstance(profile, dict) else {}
    assets = vision.get("brand_visual_assets", []) if isinstance(vision, dict) else []
    return [x for x in assets if isinstance(x, dict)]


def _asset_matches(section, assets):
    """Match only explicit human/model-reviewed possible_page_uses and observations."""
    terms = set(_words(section["role"] + " " + section["purpose"]))
    matched = []
    for asset in assets:
        uses = asset.get("possible_page_uses", [])
        observations = asset.get("observations", [])
        searchable = " ".join(str(x) for x in uses + observations if isinstance(x, str))
        overlap = sorted(terms.intersection(_words(searchable)))
        if overlap:
            matched.append({
                "key": asset.get("key"),
                "evidence": "user-pasted vision review",
                "matched_terms": overlap,
                "possible_page_uses": uses,
                "observations": observations,
                "status": "candidate_requires_human_confirmation",
            })
    return matched


def _sections(goal, audience, action):
    text = " ".join((goal, audience, action)).casefold()
    sections = [
        {"id": "hero", "role": "opening", "purpose": "State the page's central value proposition and orient the visitor.", "content_inputs": ["Source-backed page promise", "One primary heading", "Primary action"], "priority": "required"},
        {"id": "proof", "role": "credibility", "purpose": "Support important claims with documented evidence, process, or verifiable proof.", "content_inputs": ["Only claims traceable to docs-brand", "Evidence or proof asset where available"], "priority": "conditional"},
        {"id": "offer", "role": "offer_or_solution", "purpose": "Explain the relevant product, service, capability, or solution.", "content_inputs": ["Relevant documented offer", "Audience problem and response"], "priority": "required"},
        {"id": "process", "role": "process", "purpose": "Reduce uncertainty by explaining how the offer works or how engagement proceeds.", "content_inputs": ["Documented steps only", "Clarify unknowns rather than filling gaps"], "priority": "conditional"},
        {"id": "evidence", "role": "evidence", "purpose": "Show relevant examples, applications, outcomes, or supporting material.", "content_inputs": ["Verified examples or actual company imagery", "No invented testimonials or outcomes"], "priority": "conditional"},
        {"id": "faq", "role": "objections", "purpose": "Resolve high-value questions and decision barriers.", "content_inputs": ["Questions grounded in source documents or user-provided research"], "priority": "conditional"},
        {"id": "conversion", "role": "conversion", "purpose": "Make the next step clear and easy.", "content_inputs": ["User-defined primary action", "Real contact or destination details"], "priority": "required"},
    ]
    if any(k in text for k in ("contact", "تماس", "ارتباط", "مشاوره", "quote", "request")):
        sections[3]["priority"] = "optional"
        sections[5]["priority"] = "optional"
    return sections


def build_page_architecture(output_dir, page_name, goal="", audience="", primary_action=""):
    out = Path(output_dir)
    brief_path = out / "pages" / (Path(page_name).stem + ".design-brief.json")
    brief = _load(brief_path, {})
    if not brief:
        raise SystemExit(f"Design brief not found: {brief_path}. Run design-brief first.")
    profile = _load(out / "visual-profile.json", {})
    classes_data = _load(out / "class-library.json", {})
    patterns = _load(out / "html-patterns.json", {})
    assets = _vision_assets(profile)
    page = brief.get("page", {})
    goal = goal.strip() or page.get("goal", "")
    audience = audience.strip() or page.get("audience", "")
    primary_action = primary_action.strip() or page.get("primary_action", "")
    sections = _sections(goal, audience, primary_action)
    for section in sections:
        section["image_candidates"] = _asset_matches(section, assets)
        section["image_status"] = "reviewed_candidates_available" if section["image_candidates"] else "asset_gap_or_no_semantic_match"
        section["responsive_decisions_required"] = [
            "Desktop: define composition, maximum text measure, and image relationship.",
            "Tablet: specify the breakpoint transition and avoid compressed multi-column layouts.",
            "Mobile: define reading order, image crop, touch target size, and CTA visibility.",
        ]
    class_items = classes_data.get("classes", []) if isinstance(classes_data, dict) else []
    reusable = [{"class": x.get("class"), "css_files": x.get("css_files", []), "js_files": x.get("js_files", []), "pages": x.get("pages", [])}
                for x in class_items if isinstance(x, dict) and x.get("class")]
    pattern_summary = patterns if isinstance(patterns, dict) else {}
    plan = {
        "schema_version": 1,
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "page": {"filename": page_name, "goal": goal, "audience": audience, "primary_action": primary_action},
        "status": "proposal_requires_review",
        "architecture_options": [
            {"id": "narrative", "name": "Narrative-led", "sequence": ["hero", "offer", "process", "proof", "evidence", "faq", "conversion"], "design_intent": "Build understanding progressively; use a strong editorial rhythm and reveal proof after explaining the offer.", "tradeoff": "Longer journey; requires clear source material and disciplined section pacing."},
            {"id": "decision", "name": "Decision-led", "sequence": ["hero", "proof", "offer", "evidence", "faq", "process", "conversion"], "design_intent": "Bring trust signals and decision-critical information forward for visitors with strong intent.", "tradeoff": "Can feel dense if evidence and offer are not sharply prioritized."},
        ],
        "section_map": sections,
        "implementation_evidence": {
            "reusable_class_inventory_count": len(reusable),
            "reusable_class_inventory": reusable[:250],
            "html_pattern_index_available": bool(pattern_summary),
            "inspection_required": ["Open CMS_CODE_INTELLIGENCE.md", "Inspect exact CSS definitions for any proposed class", "Inspect JavaScript behavior and dependencies", "Compare published HTML structure before reuse"],
        },
        "design_system_decisions_required": ["Brand palette from brand sources or approved identity assets", "Typography and language/direction rules", "Container and responsive breakpoints from the shared system", "Spacing and type scales", "Image aspect ratios and crop rules", "Interaction and motion preferences", "Accessibility and reduced-motion behavior"],
        "content_rules": ["Draft only from docs-brand and explicitly supplied page research.", "Record source paths beside every factual claim and numeric specification.", "Do not write filler text to occupy a layout.", "If evidence is missing, mark a content gap instead of inventing facts.", "Fit text length to the visual composition; do not distort layout to fit verbose copy."],
        "image_rules": ["Only semantically reviewed brand images can be proposed as section candidates.", "A candidate is not approval; verify the actual image before use.", "Never infer image subject, product, certification, capacity, or company facts from filenames or pixel metrics.", "If no reviewed match exists, record an asset gap; do not substitute generic stock imagery by default."],
        "approval_gates": {"architecture_selected": False, "section_map_reviewed": False, "image_assignments_confirmed": False, "brand_claims_sourced": False, "responsive_design_reviewed": False, "html_generation_authorized": False},
        "readiness": {"can_generate_html": False, "reason": "This is a proposal. Human selection, image confirmation, source-backed content and responsive decisions are still required."},
    }
    stem = Path(page_name).stem
    jp = out / "pages" / (stem + ".page-architecture.json")
    mp = out / "pages" / (stem + ".page-architecture.md")
    jp.parent.mkdir(parents=True, exist_ok=True)
    jp.write_text(json.dumps(plan, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    lines = [f"# Page architecture: {page_name}", "", f"- Goal: {goal or '[not defined]'}", f"- Audience: {audience or '[not defined]'}", f"- Primary action: {primary_action or '[not defined]'}", "", "## Two architecture options"]
    for option in plan["architecture_options"]:
        lines += [f"### {option['name']}", option["design_intent"], f"Trade-off: {option['tradeoff']}", "Sequence: " + " → ".join(option["sequence"]), ""]
    lines += ["## Section map"]
    for section in sections:
        lines += [f"### {section['id']} — {section['role']} ({section['priority']})", section["purpose"], f"Image status: {section['image_status']}"]
        if section["image_candidates"]:
            lines += ["- Candidate: " + str(x.get("key")) + " — confirm visually before use." for x in section["image_candidates"]]
        else:
            lines.append("- No semantically matched reviewed brand image; treat as an asset gap.")
        lines += ["- Responsive: define desktop, tablet, and mobile behavior explicitly."]
    lines += ["", "## Reuse and implementation review", f"- Indexed reusable classes: {len(reusable)}", "- Inspect actual CSS/JS definitions and published patterns; class names alone do not prove component suitability.", "", "## Approval gates"]
    lines += ["- [ ] " + key.replace("_", " ") for key, value in plan["approval_gates"].items()]
    lines += ["", "HTML generation remains disabled until all relevant gates are reviewed."]
    mp.write_text("\n".join(lines) + "\n", encoding="utf-8")
    return {"json": str(jp), "markdown": str(mp), "plan": plan}
