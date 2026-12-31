"""Build a local, offline visual review gallery for reference and brand images."""
from __future__ import annotations

import html
import json
import os
from pathlib import Path
from urllib.parse import quote

IMAGE_EXTENSIONS = {".jpg", ".jpeg", ".png", ".webp", ".avif", ".gif", ".svg"}

CSS = """*{box-sizing:border-box}body{margin:0;background:#f4f5f7;color:#20242a;font:15px/1.6 system-ui,sans-serif}main{max-width:1440px;margin:auto;padding:28px}h1{margin:0 0 8px}h2{margin:34px 0 14px}.intro,.muted{color:#68717d}.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:16px}.item{background:#fff;border:1px solid #e1e4e8;border-radius:9px;overflow:hidden;min-width:0}.preview{height:190px;background:#e9edf1;display:flex;align-items:center;justify-content:center}.preview img{width:100%;height:100%;object-fit:contain}.meta{padding:12px}.name{font-weight:650;overflow-wrap:anywhere}.facts{font-size:12px;color:#68717d;margin-top:5px}.empty{padding:18px;background:#fff;border-radius:8px}.tag{display:inline-block;background:#eef1f5;border-radius:4px;padding:2px 6px;margin:3px 3px 0 0;font-size:11px}@media(max-width:600px){main{padding:16px}.grid{grid-template-columns:repeat(2,minmax(0,1fr))}.preview{height:135px}}"""

def _files(root: Path):
    if not root.is_dir():
        return []
    result = []
    for current, dirs, names in os.walk(root, followlinks=False):
        dirs[:] = sorted(d for d in dirs if d not in {".git", "node_modules", "__pycache__"} and not (Path(current) / d).is_symlink())
        for name in sorted(names):
            path = Path(current) / name
            if path.is_file() and not path.is_symlink() and path.suffix.lower() in IMAGE_EXTENSIONS:
                result.append(path)
    return result

def _item(path: Path, root: Path, output_dir: Path, kind: str, metadata_fn):
    relative = path.relative_to(root).as_posix()
    href = os.path.relpath(path, output_dir).replace(os.sep, "/")
    href = "/".join(quote(part) for part in href.split("/"))
    metadata = metadata_fn(path)
    dimensions = "dimensions unavailable"
    if metadata.get("width") and metadata.get("height"):
        dimensions = f'{metadata["width"]} × {metadata["height"]} · {metadata["aspect_ratio"]}:1'
    return {
        "kind": kind, "path": relative, "href": href, "format": metadata.get("format"),
        "width": metadata.get("width"), "height": metadata.get("height"),
        "aspect_ratio": metadata.get("aspect_ratio"), "orientation": metadata.get("orientation"),
        "dimensions_label": dimensions, "warning": metadata.get("warning"),
    }

def build_visual_catalog(tool_dir: Path, metadata_fn):
    tool_dir = Path(tool_dir).resolve()
    output_dir = tool_dir / "output"
    output_dir.mkdir(parents=True, exist_ok=True)
    groups = [
        ("references", tool_dir / "references", "Visual references"),
        ("brand_images", tool_dir / "images", "Actual brand and company images"),
    ]
    records = []
    sections = []
    for key, root, title in groups:
        items = [_item(path, root, output_dir, key, metadata_fn) for path in _files(root)]
        records.extend(items)
        cards = []
        for item in items:
            alt = html.escape(f'{title}: {item["path"]}', quote=True)
            label = html.escape(item["path"])
            tags = [item.get("format", "unknown"), item.get("orientation", "unknown"), item["dimensions_label"]]
            tag_html = "".join(f'<span class="tag">{html.escape(str(tag))}</span>' for tag in tags if tag)
            warning = f'<p class="facts">{html.escape(item["warning"])}</p>' if item.get("warning") else ""
            cards.append(
                '<article class="item"><div class="preview">'
                f'<img src="{html.escape(item["href"], quote=True)}" alt="{alt}" loading="lazy" decoding="async">'
                '</div><div class="meta">'
                f'<div class="name">{label}</div><div>{tag_html}</div>{warning}'
                '</div></article>'
            )
        content = "".join(cards) if cards else '<p class="empty">No image files found in this folder yet.</p>'
        sections.append(f'<section><h2>{html.escape(title)} <span class="muted">({len(items)})</span></h2><div class="grid">{content}</div></section>')
    page = (
        '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        '<meta name="viewport" content="width=device-width,initial-scale=1">'
        '<title>Visual input catalog</title><link rel="stylesheet" href="visual-catalog.css">'
        '</head><body><main><h1>Visual input catalog</h1>'
        '<p class="intro">Offline review gallery. Geometry and filenames are metadata only; '
        'they do not describe image subjects, brand mood, or factual product attributes.</p>'
        + "".join(sections) + '</main></body></html>'
    )
    (output_dir / "visual-catalog.html").write_text(page + "\n", encoding="utf-8")
    (output_dir / "visual-catalog.css").write_text(CSS + "\n", encoding="utf-8")
    index = {
        "purpose": "Visual review aid, not automated semantic or aesthetic image analysis.",
        "reference_count": sum(x["kind"] == "references" for x in records),
        "brand_image_count": sum(x["kind"] == "brand_images" for x in records),
        "items": records,
    }
    (output_dir / "visual-input-index.json").write_text(json.dumps(index, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    return index
