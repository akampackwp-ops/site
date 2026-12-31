"""Generate reviewable alternative page-spec concepts without changing source content."""
from __future__ import annotations
import copy
import json
from pathlib import Path

CONCEPTS = {
    "narrative": {
        "title": "Narrative-led",
        "purpose": "Lead with the story and supporting explanation, keeping the reading flow calm.",
        "variants": {"hero": "centered", "split": "copy-dominant", "cards": "editorial", "stats": "inline", "testimonials": "minimal", "product-showcase": "grid", "media-showcase": "balanced", "technical-showcase": "grid", "factory-story": "timeline", "editorial-showcase": "essay"},
    },
    "image-led": {
        "title": "Image-led",
        "purpose": "Give supplied imagery more visual weight without assigning new assets.",
        "variants": {"hero": "split", "split": "image-dominant", "cards": "standard", "stats": "boxed", "testimonials": "cards", "product-showcase": "horizontal", "media-showcase": "image-dominant", "technical-showcase": "split", "factory-story": "editorial", "editorial-showcase": "asymmetric"},
    },
    "conversion": {
        "title": "Decision-led",
        "purpose": "Favor compact scanning, clear proof points, and the page's existing action.",
        "variants": {"hero": "minimal", "split": "balanced", "cards": "compact", "stats": "featured", "testimonials": "featured", "product-showcase": "grid", "media-showcase": "overlap", "technical-showcase": "table", "factory-story": "process", "editorial-showcase": "diptych"},
    },
}

def _variant_compatible(section, variant):
    from layout_composer import VARIANTS
    return section.get("type") in VARIANTS and variant in VARIANTS[section["type"]]

def generate_concepts(spec, page_name):
    if not isinstance(spec, dict) or not isinstance(spec.get("sections"), list) or not spec["sections"]:
        raise ValueError("A page specification with a non-empty sections array is required.")
    if not isinstance(spec["sections"][0], dict) or spec["sections"][0].get("type") != "hero":
        raise ValueError("The first section must be the page hero.")
    for index, section in enumerate(spec["sections"], 1):
        if not isinstance(section, dict):
            raise ValueError(f"Section {index} must be an object.")
    results = []
    for key, definition in CONCEPTS.items():
        candidate = copy.deepcopy(spec)
        changes = []
        for index, section in enumerate(candidate["sections"], 1):
            kind = section.get("type")
            proposed = definition["variants"].get(kind)
            if not proposed or not _variant_compatible(section, proposed):
                continue
            if section.get("variant"):
                changes.append({"section_index": index, "section_type": kind, "from": section["variant"], "to": section["variant"], "status": "preserved-explicit-choice", "reason": "An explicit source variant is respected in every concept."})
                continue
            if kind == "hero" and proposed == "split" and not section.get("image"):
                continue
            if kind == "technical-showcase" and proposed == "split" and not section.get("image"):
                continue
            section["variant"] = proposed
            changes.append({"section_index": index, "section_type": kind, "from": None, "to": proposed, "status": "proposed", "reason": definition["purpose"]})
        results.append({"id": key, "title": definition["title"], "purpose": definition["purpose"], "page": page_name,
                        "spec": candidate, "variant_changes": changes, "section_order_changed": False,
                        "content_changed": False, "requires_human_review": True, "build_automatically": False})
    return {"page": page_name, "generator": "controlled-variant-concept-generator", "source_spec_unchanged": True,
            "concepts": results,
            "comparison_guidance": [
                "Build each concept to a separate preview filename or workspace before visual comparison.",
                "Compare hierarchy, section rhythm, image balance, text density, mobile behavior, and primary-action visibility.",
                "Confirm the actual brand photo; an image-led concept does not prove image suitability.",
                "Choose one concept explicitly before applying its spec to a working page."],
            "limitations": [
                "Concepts vary supported component variants only; section order and copy are deliberately unchanged.",
                "This generator does not render HTML or inspect screenshots. Use build-page, browser-audit, and visual-compare separately.",
                "Explicit variants in the source spec are preserved in every concept."]}

def write_concepts(spec_path, page_name, output_dir):
    source = Path(spec_path)
    try:
        spec = json.loads(source.read_text(encoding="utf-8-sig"))
    except (OSError, json.JSONDecodeError) as exc:
        raise ValueError(f"Cannot read page specification: {exc}") from exc
    result = generate_concepts(spec, page_name)
    target = Path(output_dir)
    target.mkdir(parents=True, exist_ok=True)
    stem = Path(page_name).stem
    concept_dir = target / f"{stem}.layout-concepts"
    concept_dir.mkdir(parents=True, exist_ok=True)
    for concept in result["concepts"]:
        path = concept_dir / f"{concept['id']}.spec.json"
        path.write_text(json.dumps(concept["spec"], ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        concept["spec_path"] = str(path)
        del concept["spec"]
    report_path = target / f"{stem}.layout-concepts.json"
    report_path.write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    md = [f"# Alternative layout concepts — {page_name}", "", "> Three reviewable specification alternatives. Source spec is never modified.", ""]
    for concept in result["concepts"]:
        md += [f"## {concept['title']}", "", concept["purpose"], "", f"Spec: {concept['spec_path']}", "",
               "| Section | Proposed variant | Status |", "|---:|---|---|"]
        rows = [x for x in concept["variant_changes"] if x["status"] == "proposed"]
        md += [f"| {x['section_index']} · {x['section_type']} | {x['to']} | proposed |" for x in rows] or ["| — | No variant changes | source choices preserved |"]
        md += [""]
    md += ["## How to compare", ""] + [f"- {item}" for item in result["comparison_guidance"]]
    md += ["", "## Limitations", ""] + [f"- {item}" for item in result["limitations"]]
    md_path = target / f"{stem}.layout-concepts.md"
    md_path.write_text("\n".join(md) + "\n", encoding="utf-8")
    result["json_path"] = str(report_path)
    result["markdown_path"] = str(md_path)
    return result
