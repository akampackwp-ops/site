"""Explicit, human-authored visual preference capture and aggregation.

This module never infers taste from filenames, dimensions, or image pixels.
Only annotations entered in output/visual-review.json contribute to a profile.
"""
from __future__ import annotations

import json
from collections import Counter
from datetime import datetime, timezone
from pathlib import Path

FIELDS = {
    "composition": "Composition and layout",
    "whitespace": "Whitespace and spacing",
    "density": "Visual density",
    "palette": "Color palette",
    "typography": "Typography",
    "shape": "Corners and geometry",
    "imagery": "Image treatment",
    "mood": "Visual mood",
    "preferred_for": "Suitable page or section types",
}
SCHEMA_VERSION = 1


def _read_json(path: Path, default):
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except FileNotFoundError:
        return default


def ensure_review_template(index_path: Path, review_path: Path):
    index = _read_json(Path(index_path), {"items": []})
    current = _read_json(Path(review_path), {})
    old_entries = current.get("entries", {}) if isinstance(current, dict) else {}
    entries = {}
    for item in index.get("items", []):
        key = item.get("kind", "") + ":" + item.get("path", "")
        previous = old_entries.get(key, {})
        entry = {
            "kind": item.get("kind"),
            "path": item.get("path"),
            "rating": previous.get("rating"),
            "confidence": previous.get("confidence"),
            "notes": previous.get("notes", ""),
            "avoid": previous.get("avoid", []),
            # Keep machine-derived measurements as provenance, not as human taste votes.
            "pixel_analysis": previous.get("pixel_analysis"),
            "spatial_analysis": previous.get("spatial_analysis"),
            "vision_analysis_text": previous.get("vision_analysis_text", ""),
        }
        for field in FIELDS:
            entry[field] = previous.get(field, [])
        entries[key] = entry
    result = {
        "schema_version": SCHEMA_VERSION,
        "instructions": (
            "Human review only. Fill fields based on what you actually like or dislike. "
            "Use short descriptive strings or arrays of strings. Rating: 1-5. "
            "Confidence: low, medium, high. Leave unknown fields empty. "
            "Reference images express design taste; brand images express actual brand material."
        ),
        "field_guide": FIELDS,
        "entries": entries,
    }
    Path(review_path).parent.mkdir(parents=True, exist_ok=True)
    Path(review_path).write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    return result


def _values(value):
    if isinstance(value, str):
        value = [value]
    if not isinstance(value, list):
        return []
    return [str(v).strip() for v in value if isinstance(v, (str, int, float)) and str(v).strip()]


def _vision_payload(entry):
    """Parse explicitly pasted model output; invalid/free-form text stays untrusted text."""
    raw = entry.get("vision_analysis_text", "")
    if not isinstance(raw, str) or not raw.strip():
        return None
    try:
        payload = json.loads(raw)
    except (TypeError, ValueError):
        return None
    return payload if isinstance(payload, dict) else None


def _vision_values(payload, field):
    if not isinstance(payload, dict):
        return []
    return _values(payload.get(field, []))


def build_visual_profile(review_path: Path, json_path: Path, markdown_path: Path):
    review = _read_json(Path(review_path), {"entries": {}})
    entries = review.get("entries", {}) if isinstance(review, dict) else {}
    groups = {"references": [], "brand_images": []}
    for key, entry in entries.items():
        if not isinstance(entry, dict):
            continue
        kind = entry.get("kind")
        group = "references" if kind == "references" else "brand_images" if kind == "brand_images" else None
        if group:
            groups[group].append((key, entry))
    reference_entries = groups["references"]
    annotated = []
    for key, entry in reference_entries:
        fields = {field: _values(entry.get(field)) for field in FIELDS}
        try:
            rating = int(entry.get("rating")) if entry.get("rating") not in (None, "") else None
        except (TypeError, ValueError):
            rating = None
        if any(fields.values()) or rating is not None or entry.get("notes") or entry.get("avoid"):
            annotated.append({"key": key, "rating": rating, "fields": fields,
                              "avoid": _values(entry.get("avoid")), "notes": str(entry.get("notes", "")).strip()})
    positive = [item for item in annotated if item["rating"] is not None and item["rating"] >= 4]
    negative = [item for item in annotated if item["rating"] is not None and item["rating"] <= 2]
    # AI observations are a separate evidence layer. Only positively rated
    # design references may contribute to reusable visual guidance.
    vision_reference_traits = {}
    vision_reference_examples = []
    for key, entry in reference_entries:
        payload = _vision_payload(entry)
        if not payload:
            continue
        try:
            rating = int(entry.get("rating")) if entry.get("rating") not in (None, "") else None
        except (TypeError, ValueError):
            rating = None
        if rating is not None and rating >= 4:
            for field in ("composition", "palette", "lighting", "typography", "mood"):
                vision_reference_traits.setdefault(field, Counter()).update(_vision_values(payload, field))
            vision_reference_examples.append(key)

    brand_visual_assets = []
    for key, entry in groups["brand_images"]:
        payload = _vision_payload(entry)
        if payload:
            brand_visual_assets.append({
                "key": key,
                "observations": _vision_values(payload, "observations"),
                "materials_and_surfaces": _vision_values(payload, "materials_and_surfaces"),
                "possible_page_uses": _vision_values(payload, "possible_page_uses"),
                "uncertainties": _vision_values(payload, "uncertainties"),
            })
    vision_profile = {
        "source": "user-pasted multimodal model output in visual-review.json",
        "trust_boundary": "Visual observations and suggestions only; not verified brand, product, or technical facts.",
        "reference_traits_from_positive_examples": {
            field: [{"value": value, "mentions": count} for value, count in counter.most_common()]
            for field, counter in vision_reference_traits.items()
        },
        "positive_reference_examples_with_vision": vision_reference_examples,
        "brand_visual_assets": brand_visual_assets,
        "brand_image_count_with_vision": len(brand_visual_assets),
    }
    summaries = {}
    for field in FIELDS:
        counts = Counter(value for item in positive for value in item["fields"][field])
        summaries[field] = [{"value": value, "mentions": count} for value, count in counts.most_common()]
    avoid_counts = Counter(value for item in annotated for value in item["avoid"])
    profile = {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "source": "human annotations plus separately labeled, user-pasted multimodal model observations",
        "reference_images_total": len(reference_entries),
        "reference_images_annotated": len(annotated),
        "positive_examples_rating_4_or_5": len(positive),
        "negative_examples_rating_1_or_2": len(negative),
        "confidence": "insufficient_data" if len(positive) < 3 else "early_pattern" if len(positive) < 6 else "pattern_supported",
        "preferred_traits": summaries,
        "multimodal_vision_profile": vision_profile,
        "avoid_traits": [{"value": value, "mentions": count} for value, count in avoid_counts.most_common()],
        "positive_examples": [item["key"] for item in positive],
        "negative_examples": [item["key"] for item in negative],
        "brand_image_annotations": sum(
            1 for _, entry in groups["brand_images"]
            if any(_values(entry.get(field)) for field in FIELDS) or entry.get("notes")
        ),
        "guardrails": [
            "Do not treat an unannotated reference as a preference.",
            "Do not generalize from fewer than three positively rated references.",
            "Do not convert visual observations into product, company, or technical facts.",
            "Brand images are evidence of actual visual assets, not design preference votes.",
            "Use repeated traits as guidance, not as rigid rules for every page.",
        ],
    }
    Path(json_path).parent.mkdir(parents=True, exist_ok=True)
    Path(json_path).write_text(json.dumps(profile, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    lines = [
        "# Visual taste profile", "",
        f"- Annotated references: {len(annotated)} / {len(reference_entries)}",
        f"- Positively rated examples (4–5): {len(positive)}",
        f"- Negatively rated examples (1–2): {len(negative)}",
        f"- Evidence level: {profile['confidence']}", "",
        "> This profile combines explicit human annotations with separately labeled, user-pasted model observations; pixel metrics are not semantic understanding.", "",
        "## Multimodal vision synthesis", "",
        "AI observations are separate from verified company facts. Reference traits below include only references rated 4 or 5.", "",
        f"- Positive references with vision analysis: {len(vision_reference_examples)}",
        f"- Brand images with vision analysis: {len(brand_visual_assets)}", "",
        "### AI-derived reference traits",
    ]
    for field, values in vision_profile["reference_traits_from_positive_examples"].items():
        lines.append(f"- {field}: " + (", ".join(x["value"] for x in values) or "None recorded"))
    lines.extend(["", "### Actual brand image observations"])
    for asset in brand_visual_assets:
        lines.append(f"- {asset['key']}: " + (", ".join(asset["observations"]) or "No direct observations recorded"))
        if asset["possible_page_uses"]:
            lines.append("  - Suggested uses (not facts): " + ", ".join(asset["possible_page_uses"]))
    lines.extend([
        "",
        "## Repeated traits in positively rated references",
    ])
    for field, label in FIELDS.items():
        if field == "preferred_for":
            title = label
        else:
            title = label
        lines.extend(["", f"### {title}"])
        values = summaries[field]
        lines.extend([f"- {item['value']} ({item['mentions']})" for item in values] or ["- Not enough annotated evidence."])
    lines.extend(["", "## Traits marked to avoid"])
    lines.extend([f"- {item['value']} ({item['mentions']})" for item in profile["avoid_traits"]] or ["- None recorded."])
    lines.extend(["", "## Guardrails"] + [f"- {item}" for item in profile["guardrails"]])
    Path(markdown_path).write_text("\n".join(lines) + "\n", encoding="utf-8")
    return profile
