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
    elif kind == "split":
        choice, reason = "balanced", "No reviewed visual evidence justifies making either the image or copy dominant."
    else:
        return None
    return {"variant": choice, "basis": "structural-heuristic", "confidence": "medium", "reason": reason}

def compose_layout(spec, page_name):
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
        "planner": "deterministic-structural-heuristics",
        "non_destructive": True,
        "section_order_changed": False,
        "content_changed": False,
        "recommendations": recommendations,
        "rhythm_reviews": repeated,
        "limitations": [
            "This planner does not inspect rendered pixels, visual reference images, brand-image semantics, or actual CSS cascade.",
            "It does not invent content, claims, image paths, or section order.",
            "Recommendations are not applied automatically; review them against the design brief and real brand imagery.",
        ],
    }

def write_composition_report(spec_path, page_name, output_dir):
    source = Path(spec_path)
    try:
        spec = json.loads(source.read_text(encoding="utf-8-sig"))
    except (OSError, json.JSONDecodeError) as exc:
        raise ValueError(f"Cannot read page specification: {exc}") from exc
    report = compose_layout(spec, page_name)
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
