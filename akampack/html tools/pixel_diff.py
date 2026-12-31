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
