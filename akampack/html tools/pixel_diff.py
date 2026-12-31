"""Dependency-free, bounded PNG pixel sampling for before/after screenshot evidence."""
from __future__ import annotations

import binascii
import math
import struct
import zlib
from pathlib import Path

PNG_SIGNATURE = b"\x89PNG\r\n\x1a\n"
MAX_FILE_BYTES = 100 * 1024 * 1024
MAX_PIXELS = 25_000_000
MAX_SAMPLES = 200_000


class _UnsupportedPNG(Exception):
    pass


def _paeth(a, b, c):
    p = a + b - c
    pa, pb, pc = abs(p - a), abs(p - b), abs(p - c)
    return a if pa <= pb and pa <= pc else b if pb <= pc else c


def _png_samples(path, max_samples=MAX_SAMPLES):
    path = Path(path)
    try:
        if path.stat().st_size > MAX_FILE_BYTES:
            raise _UnsupportedPNG("PNG file exceeds the 100 MiB safety limit.")
        data = path.read_bytes()
    except OSError as exc:
        raise _UnsupportedPNG(f"Screenshot is unavailable: {exc}") from exc
    if not data.startswith(PNG_SIGNATURE):
        raise _UnsupportedPNG("Screenshot is not a PNG file.")

    offset = len(PNG_SIGNATURE)
    width = height = bit_depth = color_type = interlace = None
    compressed = []
    while offset + 12 <= len(data):
        length = struct.unpack(">I", data[offset:offset + 4])[0]
        kind = data[offset + 4:offset + 8]
        start, end = offset + 8, offset + 8 + length
        if end + 4 > len(data):
            raise _UnsupportedPNG("PNG contains a truncated chunk.")
        payload = data[start:end]
        if kind == b"IHDR":
            if len(payload) != 13:
                raise _UnsupportedPNG("PNG IHDR chunk is invalid.")
            width, height, bit_depth, color_type, compression, filter_method, interlace = struct.unpack(">IIBBBBB", payload)
            if compression != 0 or filter_method != 0:
                raise _UnsupportedPNG("PNG uses an unsupported compression or filter method.")
        elif kind == b"IDAT":
            compressed.append(payload)
        elif kind == b"IEND":
            break
        offset = end + 4

    if not width or not height or not compressed:
        raise _UnsupportedPNG("PNG is missing image dimensions or image data.")
    if width * height > MAX_PIXELS:
        raise _UnsupportedPNG("Screenshot exceeds the 25-megapixel safety limit.")
    if bit_depth != 8 or interlace != 0 or color_type not in {0, 2, 4, 6}:
        raise _UnsupportedPNG("Only non-interlaced 8-bit grayscale, RGB and RGBA PNGs are supported.")

    channels = {0: 1, 2: 3, 4: 2, 6: 4}[color_type]
    bpp = channels
    row_bytes = width * channels
    try:
        raw = zlib.decompress(b"".join(compressed))
    except zlib.error as exc:
        raise _UnsupportedPNG(f"PNG image data could not be decompressed: {exc}") from exc
    expected = height * (row_bytes + 1)
    if len(raw) != expected:
        raise _UnsupportedPNG("PNG decompressed data length does not match its dimensions.")

    stride = max(1, math.ceil(math.sqrt((width * height) / max(1, max_samples))))
    samples = []
    previous = bytearray(row_bytes)
    cursor = 0
    for y in range(height):
        filter_type = raw[cursor]
        scan = bytearray(raw[cursor + 1:cursor + 1 + row_bytes])
        cursor += row_bytes + 1
        if filter_type == 1:
            for i in range(row_bytes):
                scan[i] = (scan[i] + (scan[i - bpp] if i >= bpp else 0)) & 255
        elif filter_type == 2:
            for i in range(row_bytes):
                scan[i] = (scan[i] + previous[i]) & 255
        elif filter_type == 3:
            for i in range(row_bytes):
                left = scan[i - bpp] if i >= bpp else 0
                scan[i] = (scan[i] + ((left + previous[i]) // 2)) & 255
        elif filter_type == 4:
            for i in range(row_bytes):
                left = scan[i - bpp] if i >= bpp else 0
                up = previous[i]
                upper_left = previous[i - bpp] if i >= bpp else 0
                scan[i] = (scan[i] + _paeth(left, up, upper_left)) & 255
        elif filter_type != 0:
            raise _UnsupportedPNG(f"PNG uses unknown scanline filter {filter_type}.")

        if y % stride == 0:
            for x in range(0, width, stride):
                i = x * channels
                if color_type == 0:
                    rgb = (scan[i], scan[i], scan[i])
                elif color_type == 2:
                    rgb = (scan[i], scan[i + 1], scan[i + 2])
                elif color_type == 4:
                    gray, alpha = scan[i], scan[i + 1]
                    value = (gray * alpha + 255 * (255 - alpha)) // 255
                    rgb = (value, value, value)
                else:
                    red, green, blue, alpha = scan[i:i + 4]
                    rgb = tuple((v * alpha + 255 * (255 - alpha)) // 255 for v in (red, green, blue))
                samples.append(rgb)
        previous = scan
    return {"width": width, "height": height, "stride": stride, "sample_width": (width + stride - 1) // stride, "sample_height": (height + stride - 1) // stride, "samples": samples}


def _write_heatmap(path, width, height, rows):
    def chunk(kind, payload):
        return (struct.pack(">I", len(payload)) + kind + payload
                + struct.pack(">I", binascii.crc32(kind + payload) & 0xffffffff))
    ihdr = struct.pack(">IIBBBBB", width, height, 8, 2, 0, 0, 0)
    data = (PNG_SIGNATURE + chunk(b"IHDR", ihdr)
            + chunk(b"IDAT", zlib.compress(b"".join(rows), level=6))
            + chunk(b"IEND", b""))
    target = Path(path)
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_bytes(data)
    return str(target)


def _attribute_changed_regions(regions, changed_points, stride, image_width, image_height, limit=12):
    """Attribute sampled changed coordinates to DOM boxes; nested regions may overlap."""
    if not isinstance(regions, list) or not regions or not changed_points:
        return []
    attributed = []
    for region in regions[:200]:
        if not isinstance(region, dict):
            continue
        box = region.get("documentRect") or region.get("rect")
        if not isinstance(box, dict):
            continue
        try:
            left = max(0.0, float(box.get("x", 0)))
            top = max(0.0, float(box.get("y", 0)))
            right = min(float(image_width), left + max(0.0, float(box.get("width", 0))))
            bottom = min(float(image_height), top + max(0.0, float(box.get("height", 0))))
        except (TypeError, ValueError):
            continue
        if right <= left or bottom <= top:
            continue
        points = [
            point for point in changed_points
            if left <= point[0] < right and top <= point[1] < bottom
        ]
        if not points:
            continue
        estimated_samples = max(1, math.ceil((right-left)/stride) * math.ceil((bottom-top)/stride))
        tag = str(region.get("tag") or "element")
        element_id = str(region.get("id") or "")
        classes = [str(x) for x in region.get("classes", [])[:3] if x]
        identity = f"{tag}#{element_id}" if element_id else tag + ("." + ".".join(classes) if classes else "")
        evidence = region.get("cssEvidence") or {}
        rules = []
        for rule in evidence.get("matchedRules", [])[:6]:
            if not isinstance(rule, dict):
                continue
            rules.append({
                "selector": rule.get("selector", ""),
                "source": rule.get("source", ""),
                "stylesheet_index": rule.get("stylesheetIndex"),
                "source_order": rule.get("sourceOrder"),
                "context": rule.get("context", []),
                "declarations": rule.get("declarations", [])[:12],
            })
        attributed.append({
            "element": identity,
            "region_index": region.get("regionIndex"),
            "tag": tag,
            "id": element_id,
            "classes": classes,
            "text": str(region.get("text") or "")[:120],
            "rect": {"x": round(left, 2), "y": round(top, 2),
                     "width": round(right-left, 2), "height": round(bottom-top, 2)},
            "changed_samples": len(points),
            "estimated_region_samples": estimated_samples,
            "changed_sample_percent_of_region": round(len(points) * 100 / estimated_samples, 2),
            "matched_css_rules": rules,
            "inline_declarations": (evidence.get("inlineDeclarations") or [])[:12],
            "computed_style": evidence.get("computedStyle") or {},
            "ancestor_computed_styles": (evidence.get("ancestorComputedStyles") or [])[:4],
            "inaccessible_stylesheets": evidence.get("inaccessibleStylesheets", 0),
            "css_evidence_status": "matched_rules_available" if rules else (
                "inline_declarations_available" if evidence.get("inlineDeclarations") else "no_matched_rules_captured"
            ),
            "interpretation": "Spatial overlap only; nested elements overlap and this does not prove CSS causation.",
        })
    attributed.sort(key=lambda item: (item["changed_samples"], item["changed_sample_percent_of_region"]), reverse=True)
    return attributed[:limit]


def _compare_computed_styles(before_attribution, after_attribution, limit=40):
    """Compare browser-computed CSS values for spatially attributed DOM candidates."""
    def identity(item):
        if item.get("id"):
            return f"id:{item['id']}"
        return f"index:{item.get('region_index', '')}:{item.get('element', '')}"
    before_map = {identity(item): item for item in before_attribution}
    after_map = {identity(item): item for item in after_attribution}
    changes = []
    for key in before_map.keys() & after_map.keys():
        old, new = before_map[key], after_map[key]
        old_style, new_style = old.get("computed_style") or {}, new.get("computed_style") or {}
        changed = [
            {"property": prop, "before": old_style.get(prop), "after": new_style.get(prop)}
            for prop in sorted(old_style.keys() | new_style.keys())
            if old_style.get(prop) != new_style.get(prop)
        ]
        if changed:
            changes.append({
                "element": new.get("element"),
                "id": new.get("id", ""),
                "properties": changed[:30],
                "before_matched_selectors": [rule.get("selector") for rule in old.get("matched_css_rules", [])[:8]],
                "after_matched_selectors": [rule.get("selector") for rule in new.get("matched_css_rules", [])[:8]],
                "before_ancestors": old.get("ancestor_computed_styles", [])[:4],
                "after_ancestors": new.get("ancestor_computed_styles", [])[:4],
                "interpretation": "Computed browser values changed; matched declarations and ancestor values are evidence, not a definitive winning-cascade explanation."
            })
    return changes[:limit]


def _rank_css_cause_candidates(style_changes, before_regions, after_regions, limit=5):
    """Rank explainable CSS hypotheses from measured style deltas; never assert causation."""
    categories = {
        "width_or_max_width": {
            "properties": {"width", "min-width", "max-width", "box-sizing"},
            "label": "Element sizing or width constraint",
            "explanation": "A computed width constraint changed on an element overlapping changed pixels.",
        },
        "height_or_overflow_clipping": {
            "properties": {"height", "min-height", "max-height", "overflow", "overflow-x", "overflow-y", "line-clamp", "-webkit-line-clamp", "text-overflow"},
            "label": "Height or overflow clipping",
            "explanation": "A height, overflow, or line-clamp value changed in a visually changed region.",
        },
        "font_metrics_or_inheritance": {
            "properties": {"font-family", "font-size", "font-weight", "line-height", "letter-spacing", "direction", "writing-mode", "white-space"},
            "label": "Typography or inherited text metrics",
            "explanation": "A text metric or writing-direction value changed and may alter wrapping or visual density.",
        },
        "spacing_or_layout": {
            "properties": {"padding", "padding-top", "padding-right", "padding-bottom", "padding-left", "margin", "margin-top", "margin-right", "margin-bottom", "margin-left", "gap", "row-gap", "column-gap", "display", "flex", "flex-basis", "flex-grow", "flex-shrink", "grid-template-columns", "grid-template-rows", "align-items", "justify-content"},
            "label": "Spacing or layout arrangement",
            "explanation": "A spacing or layout arrangement value changed in a visually changed region.",
        },
        "positioning_or_stacking": {
            "properties": {"position", "z-index", "top", "right", "bottom", "left", "transform"},
            "label": "Positioning or stacking",
            "explanation": "A positioning, transform, or stacking value changed in a visually changed region.",
        },
        "color_or_surface": {
            "properties": {"color", "background", "background-color", "border-color", "opacity", "box-shadow"},
            "label": "Color or surface styling",
            "explanation": "A color, surface, or opacity value changed in a visually changed region.",
        },
    }
    evidence_by_element = {}
    for side, regions in (("before", before_regions or []), ("after", after_regions or [])):
        for region in regions:
            key = "id:" + str(region.get("id")) if region.get("id") else "index:" + str(region.get("region_index", "")) + ":" + str(region.get("element", ""))
            evidence_by_element.setdefault(key, {})[side] = region

    ranked = []
    for change in style_changes or []:
        key = "id:" + str(change.get("id")) if change.get("id") else "index:" + str(change.get("region_index", "")) + ":" + str(change.get("element", ""))
        pair = evidence_by_element.get(key, {})
        old, new = pair.get("before", {}), pair.get("after", {})
        changed_props = {str(item.get("property", "")).lower() for item in change.get("properties", [])}
        if not changed_props:
            continue
        for category, spec in categories.items():
            matched = sorted(changed_props & spec["properties"])
            if not matched:
                continue
            base_scores = {
                "width_or_max_width": 60,
                "height_or_overflow_clipping": 62,
                "font_metrics_or_inheritance": 56,
                "spacing_or_layout": 52,
                "positioning_or_stacking": 48,
                "color_or_surface": 38,
            }
            score = min(90, base_scores[category] + 6 * (len(matched) - 1))
            if old and new:
                score += 5
            selectors = []
            sources = []
            for region in (old, new):
                for rule in region.get("matched_css_rules", [])[:8]:
                    selector = rule.get("selector")
                    if selector and selector not in selectors:
                        selectors.append(selector)
                    source = rule.get("source")
                    if source and source not in sources:
                        sources.append(source)
            ranked.append({
                "element": change.get("element", "element"),
                "category": category,
                "label": spec["label"],
                "score": min(100, score),
                "confidence": "medium" if old and new and (
                    len(matched) >= 2 or (
                        old.get("matched_css_rules") and new.get("matched_css_rules")
                    )
                ) else "low",
                "changed_properties": [
                    item for item in change.get("properties", [])
                    if str(item.get("property", "")).lower() in matched
                ][:8],
                "selectors": selectors[:8],
                "sources": sources[:6],
                "reason": spec["explanation"],
                "interpretation": "Ranked hypothesis only; spatial overlap and computed-value changes do not prove causation.",
            })
    # Competing declarations are a separate weak clue, not proof of a specificity conflict.
    for side, regions in (("before", before_regions or []), ("after", after_regions or [])):
        for region in regions:
            by_property = {}
            for rule in region.get("matched_css_rules", [])[:8]:
                for declaration in rule.get("declarations", [])[:12]:
                    prop = str(declaration.get("property", "")).lower()
                    if prop:
                        by_property.setdefault(prop, []).append({
                            "selector": rule.get("selector", ""),
                            "source": rule.get("source", ""),
                            "important": bool(declaration.get("important")),
                            "value": declaration.get("value"),
                        })
            competing = [
                (prop, entries) for prop, entries in by_property.items()
                if len(entries) > 1 and any(item["important"] for item in entries)
            ]
            for prop, entries in competing[:3]:
                ranked.append({
                    "element": region.get("element", "element"),
                    "category": "competing_important_declarations",
                    "label": "Competing !important declarations",
                    "score": 42,
                    "confidence": "low",
                    "changed_properties": [{"property": prop, "before": None, "after": None}],
                    "selectors": list(dict.fromkeys(item["selector"] for item in entries if item["selector"]))[:8],
                    "sources": list(dict.fromkeys(item["source"] for item in entries if item["source"]))[:6],
                    "reason": "Multiple captured matching declarations include !important; inspect cascade layers, specificity and source order manually.",
                    "interpretation": "This is a conflict clue, not a determination of the winning declaration or proof of the visual change.",
                })
    deduped = {}
    for item in ranked:
        key = (item["element"], item["category"])
        if key not in deduped or item["score"] > deduped[key]["score"]:
            deduped[key] = item
    return sorted(deduped.values(), key=lambda item: (-item["score"], item["element"], item["category"]))[:limit]


def compare_pngs(before_path, after_path, max_samples=MAX_SAMPLES, changed_threshold=24, strong_threshold=64, heatmap_path=None, before_regions=None, after_regions=None):
    """Return sampled RGB differences; differences are review evidence, never an automatic failure."""
    try:
        before = _png_samples(before_path, max_samples)
        after = _png_samples(after_path, max_samples)
    except _UnsupportedPNG as exc:
        return {"status": "unavailable", "reason": str(exc)}
    if (before["width"], before["height"]) != (after["width"], after["height"]):
        return {
            "status": "dimension_mismatch",
            "before_dimensions": [before["width"], before["height"]],
            "after_dimensions": [after["width"], after["height"]],
            "reason": "Screenshots have different pixel dimensions; pixel positions are not directly comparable.",
        }
    if before["stride"] != after["stride"] or len(before["samples"]) != len(after["samples"]):
        return {"status": "unavailable", "reason": "Screenshots could not be sampled on a matching pixel grid."}

    changed = strong = total_delta = channels = 0
    changed_points = []
    heatmap_rows = []
    heatmap_row = bytearray()
    sample_width = before["sample_width"]
    for index, (old, new) in enumerate(zip(before["samples"], after["samples"])):
        deltas = [abs(a - b) for a, b in zip(old, new)]
        total_delta += sum(deltas)
        channels += 3
        maximum = max(deltas)
        if maximum >= changed_threshold:
            changed += 1
            changed_points.append(((index % sample_width) * before["stride"], (index // sample_width) * before["stride"]))
        if maximum >= strong_threshold:
            strong += 1
        heatmap_row.extend((maximum, 0, 0))
        if (index + 1) % sample_width == 0:
            heatmap_rows.append(b"\x00" + bytes(heatmap_row))
            heatmap_row.clear()
    count = len(before["samples"])
    if not count:
        return {"status": "unavailable", "reason": "No screenshot pixels were sampled."}
    result = {
        "status": "compared",
        "width": before["width"], "height": before["height"],
        "sample_width": before["sample_width"], "sample_height": before["sample_height"],
        "sample_stride": before["stride"], "sampled_pixels": count,
        "changed_threshold": changed_threshold, "strong_threshold": strong_threshold,
        "changed_pixels": changed, "changed_percent": round(changed * 100 / count, 3),
        "strong_changed_pixels": strong, "strong_changed_percent": round(strong * 100 / count, 3),
        "mean_absolute_channel_delta": round(total_delta / channels, 3),
        "interpretation": "Red heatmap pixels show sampled color differences; pixel changes are evidence for human review and do not indicate whether the design improved or regressed.",
        "region_attribution": {
            "status": "approximate_spatial_overlap",
            "before": _attribute_changed_regions(before_regions, changed_points, before["stride"], before["width"], before["height"]),
            "after": _attribute_changed_regions(after_regions, changed_points, before["stride"], before["width"], before["height"]),
            "computed_style_changes": _compare_computed_styles(
                _attribute_changed_regions(before_regions, changed_points, before["stride"], before["width"], before["height"]),
                _attribute_changed_regions(after_regions, changed_points, before["stride"], before["width"], before["height"])
            ),
            "likely_css_causes": _rank_css_cause_candidates(
                _compare_computed_styles(
                    _attribute_changed_regions(before_regions, changed_points, before["stride"], before["width"], before["height"]),
                    _attribute_changed_regions(after_regions, changed_points, before["stride"], before["width"], before["height"])
                ),
                _attribute_changed_regions(before_regions, changed_points, before["stride"], before["width"], before["height"]),
                _attribute_changed_regions(after_regions, changed_points, before["stride"], before["width"], before["height"])
            ),
            "limitations": [
                "Attribution uses sampled screenshot coordinates and document-space DOM rectangles; it is approximate.",
                "Nested DOM regions overlap, so the same changed pixel may be attributed to multiple elements.",
                "A spatial match and matched CSS selector do not prove that the selector caused the visual difference.",
            "Computed browser values are authoritative for the final rendered value, but matched rule lists are not a complete cascade trace: layers, specificity, shorthand expansion, animations, transitions and browser internals can affect the winner.",
                "Only captured candidate regions and CSS rules can be attributed; missing or cross-origin stylesheet evidence remains unavailable."
            ]
        }
    }
    if heatmap_path:
        result["heatmap_path"] = _write_heatmap(
            heatmap_path, before["sample_width"], before["sample_height"], heatmap_rows
        )
    return result
