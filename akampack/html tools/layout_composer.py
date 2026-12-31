"""Deterministic, non-destructive layout composition recommendations for page specs."""
from __future__ import annotations
import json
from pathlib import Path

VARIANTS = {
    "hero": {"centered", "split", "minimal"},
    "split": {"balanced", "image-dominant", "copy-dominant"},
    "cards": {"standard", "editorial", "compact"},
    "stats": {"boxed", "inline", "featured"},
    "testimonials": {"cards", "featured", "minimal"},
    "product-showcase": {"grid", "horizontal"},
    "media-showcase": {"balanced", "image-dominant", "overlap", "stacked"},
    "technical-showcase": {"grid", "table", "split"},
    "factory-story": {"timeline", "editorial", "process"},
    "editorial-showcase": {"asymmetric", "diptych", "essay"},
}
ITEM_LIST_TYPES = {"cards", "stats", "testimonials", "product-showcase", "gallery", "steps", "accordion", "logo-cloud"}

def _items(section):
    value = section.get("items")
    return value if isinstance(value, list) else []

def recommend_variant(section, index, previous_kind=None):
    """Return a conservative variant recommendation and an evidence-based reason."""
    kind = section.get("type")
    if kind not in VARIANTS:
        return None
    explicit = section.get("variant")
    if explicit:
        return {"variant": explicit, "basis": "preserved-explicit-choice", "confidence": "high",
                "reason": "The page specification already chooses this variant; it is not overwritten."}
    count = len(_items(section))
    if kind == "hero":
        if section.get("image"):
            choice, reason = "split", "A supplied hero image supports a two-part opening composition."
        elif section.get("body"):
            choice, reason = "centered", "Without a hero image, a centered text-led opening creates a clear focal point."
        else:
            choice, reason = "minimal", "A short text-only opening benefits from a restrained treatment."
    elif kind == "cards":
        if previous_kind == "cards":
            choice, reason = "editorial", "A consecutive card section benefits from a visibly different, lighter treatment."
        elif count <= 3:
            choice, reason = "compact", "A small card set can use a compact composition without excessive empty space."
        else:
            choice, reason = "editorial", "A larger card set benefits from editorial separation and clearer scanning."
    elif kind == "stats":
        choice, reason = ("featured", "A small set of key figures can carry stronger visual emphasis.") if count <= 3 else ("inline", "A larger set of figures is easier to scan in a lighter inline treatment.")
    elif kind == "testimonials":
        choice, reason = ("featured", "A single testimonial can act as a focused editorial proof point.") if count == 1 else ("cards", "Multiple testimonials benefit from a repeatable comparison layout.")
    elif kind == "product-showcase":
        choice, reason = ("horizontal", "A single product benefits from a wider image-and-description presentation.") if count == 1 else ("grid", "Multiple products are easier to compare in a consistent grid.")
    elif kind == "technical-showcase":
        if section.get("image"):
            choice, reason = "split", "A supplied technical image can sit alongside the sourced specification list."
        elif count >= 6:
            choice, reason = "table", "A longer specification list is easier to scan in aligned rows."
        else:
            choice, reason = "grid", "A concise specification set is easier to scan as grouped definition cards."
    elif kind == "editorial-showcase":
        image_count = 1 + int(bool(section.get("secondary_image"))) + sum(
            1 for block in section.get("blocks", []) if isinstance(block, dict) and block.get("image")
        )
        if section.get("secondary_image"):
            choice, reason = "diptych", "Two supplied primary images support a paired editorial composition."
        elif image_count >= 3:
            choice, reason = "asymmetric", "Several supplied brand images support an asymmetric magazine-like rhythm."
        elif len(section.get("blocks", [])) >= 4:
            choice, reason = "essay", "A longer editorial narrative benefits from a text-led essay structure."
        else:
            choice, reason = "asymmetric", "A single strong brand image and concise sourced sections suit an asymmetric opening."
    elif kind == "factory-story":
        chapters = section.get("chapters", [])
        image_count = sum(1 for chapter in chapters if isinstance(chapter, dict) and chapter.get("image"))
        if image_count >= 2:
            choice, reason = "editorial", "Multiple supplied chapter images support an editorial story layout."
        elif len(chapters) >= 4:
            choice, reason = "process", "A longer documented chapter sequence benefits from a process overview."
        else:
            choice, reason = "timeline", "A concise documented company story is easiest to follow as a timeline."
    elif kind == "split":
        choice, reason = "balanced", "No reviewed visual evidence justifies making either the image or copy dominant."
    else:
        return None
    return {"variant": choice, "basis": "structural-heuristic", "confidence": "medium", "reason": reason}

def _tokens(value):
    import re
    return {token.lower() for token in re.findall(r"[a-z0-9\u0600-\u06ff]+", str(value or "")) if len(token) > 1}

def _visual_guidance(profile, section):
    if not isinstance(profile, dict):
        return {"available": False, "reason": "No visual profile supplied."}
    vision = profile.get("multimodal_vision_profile", {})
    section_text = " ".join(str(section.get(key, "")) for key in ("type", "heading", "eyebrow", "body"))
    section_tokens = _tokens(section_text)
    assets = []
    for asset in vision.get("brand_visual_assets", []):
        uses = asset.get("possible_page_uses", [])
        observations = asset.get("observations", [])
        evidence_tokens = _tokens(" ".join([*uses, *observations]))
        overlap = sorted(section_tokens & evidence_tokens)
        if overlap:
            assets.append({
                "asset_key": asset.get("key"),
                "matched_terms": overlap,
                "possible_page_uses": uses,
                "observations": observations,
                "uncertainties": asset.get("uncertainties", []),
                "basis": "human-supplied image review notes; keyword overlap only",
            })
    positive_traits = vision.get("reference_traits_from_positive_examples", {})
    traits = {
        key: [item.get("value") for item in values[:5] if isinstance(item, dict) and item.get("value")]
        for key, values in positive_traits.items()
    }
    return {
        "available": True,
        "taste_evidence_level": profile.get("confidence", "unknown"),
        "positive_reference_traits": traits if profile.get("positive_examples_rating_4_or_5", 0) >= 3 else {},
        "brand_image_candidates": assets[:5],
        "brand_image_candidates_note": "Candidates are surfaced only when review-note keywords overlap section wording; they are not semantic image matching or factual verification.",
        "brand_image_vision_count": vision.get("brand_image_count_with_vision", 0),
    }

def load_visual_profile(path):
    if not path:
        return None
    try:
        data = json.loads(Path(path).read_text(encoding="utf-8-sig"))
    except (OSError, json.JSONDecodeError):
        return None
    return data if isinstance(data, dict) else None

def compose_layout(spec, page_name, visual_profile=None):
    if not isinstance(spec, dict) or not isinstance(spec.get("sections"), list) or not spec["sections"]:
        raise ValueError("A page specification with a non-empty sections array is required.")
    sections = spec["sections"]
    if not isinstance(sections[0], dict) or sections[0].get("type") != "hero":
        raise ValueError("The first section must be the page hero.")
    recommendations = []
    previous_kind = None
    for index, section in enumerate(sections, 1):
        if not isinstance(section, dict):
            raise ValueError(f"Section {index} must be an object.")
        kind = section.get("type", "unknown")
        recommendation = recommend_variant(section, index, previous_kind)
        if recommendation:
            recommendations.append({
                "section_index": index,
                "section_type": kind,
                "heading": section.get("heading", ""),
                "current_variant": section.get("variant"),
                **recommendation,
                "apply_automatically": False,
                "visual_guidance": _visual_guidance(visual_profile, section),
            })
        previous_kind = kind
    repeated = []
    for index in range(1, len(sections)):
        left, right = sections[index - 1], sections[index]
        if left.get("type") == right.get("type") and left.get("type") in ITEM_LIST_TYPES:
            repeated.append({
                "before_section": index,
                "after_section": index + 1,
                "section_type": left.get("type"),
                "severity": "review",
                "message": "Two consecutive sections use the same component family; check whether the second adds a distinct user task or whether their order/composition should change.",
            })
    return {
        "page": page_name,
        "planner": "deterministic-structural-heuristics-with-reviewed-visual-context",
        "non_destructive": True,
        "section_order_changed": False,
        "content_changed": False,
        "recommendations": recommendations,
        "rhythm_reviews": repeated,
        "limitations": [
            "This planner does not inspect rendered pixels or actual CSS cascade. It uses only saved human annotations and user-pasted image-review notes; keyword overlap is not semantic image matching.",
            "It does not invent content, claims, image paths, or section order.",
            "Recommendations are not applied automatically; review them against the design brief and real brand imagery.",
        ],
    }

def write_composition_report(spec_path, page_name, output_dir, visual_profile_path=None):
    source = Path(spec_path)
    try:
        spec = json.loads(source.read_text(encoding="utf-8-sig"))
    except (OSError, json.JSONDecodeError) as exc:
        raise ValueError(f"Cannot read page specification: {exc}") from exc
    report = compose_layout(spec, page_name, load_visual_profile(visual_profile_path))
    target = Path(output_dir)
    target.mkdir(parents=True, exist_ok=True)
    stem = Path(page_name).stem
    json_path = target / f"{stem}.layout-composition.json"
    md_path = target / f"{stem}.layout-composition.md"
    json_path.write_text(json.dumps(report, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    lines = [f"# Layout composition review — {page_name}", "",
             "> Non-destructive recommendations. No HTML, CSS, content, or section order was changed.", "",
             "## Variant recommendations", ""]
    if report["recommendations"]:
        for item in report["recommendations"]:
            current = item["current_variant"] or "not specified"
            lines += [f"- Section {item['section_index']} ({item['section_type']} — {item['heading']}): **{current} → {item['variant']}**.",
                      f"  - {item['reason']} (confidence: {item['confidence']})"]
    else:
        lines.append("- No variant-capable sections were found.")
    lines += ["", "## Rhythm review", ""]
    if report["rhythm_reviews"]:
        lines += [f"- Sections {item['before_section']} and {item['after_section']}: {item['message']}" for item in report["rhythm_reviews"]]
    else:
        lines.append("- No consecutive repeated component families detected.")
    lines += ["", "## Limitations", ""] + [f"- {item}" for item in report["limitations"]]
    md_path.write_text("\n".join(lines) + "\n", encoding="utf-8")
    report["json_path"] = str(json_path)
    report["markdown_path"] = str(md_path)
    return report
