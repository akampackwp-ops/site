"""Lightweight image metadata extraction using Python standard library only."""
from __future__ import annotations

import re
import struct
from pathlib import Path

def _jpeg_size(data: bytes):
    i = 2
    sof = {0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF}
    while i + 4 <= len(data):
        if data[i] != 0xFF:
            i += 1
            continue
        while i < len(data) and data[i] == 0xFF:
            i += 1
        if i >= len(data):
            break
        marker = data[i]; i += 1
        if marker in {0xD8, 0xD9} or 0xD0 <= marker <= 0xD7:
            continue
        if i + 2 > len(data):
            break
        length = int.from_bytes(data[i:i + 2], "big")
        if length < 2 or i + length > len(data):
            break
        if marker in sof and length >= 7:
            height = int.from_bytes(data[i + 3:i + 5], "big")
            width = int.from_bytes(data[i + 5:i + 7], "big")
            return width, height
        i += length
    return None

def _webp_size(data: bytes):
    if len(data) < 30 or data[:4] != b"RIFF" or data[8:12] != b"WEBP":
        return None
    kind = data[12:16]
    if kind == b"VP8X":
        return (1 + int.from_bytes(data[24:27], "little"),
                1 + int.from_bytes(data[27:30], "little"))
    if kind == b"VP8 " and len(data) >= 30:
        if data[23:26] == b"\x9d\x01\x2a":
            return (int.from_bytes(data[26:28], "little") & 0x3FFF,
                    int.from_bytes(data[28:30], "little") & 0x3FFF)
    if kind == b"VP8L" and len(data) >= 25 and data[20] == 0x2F:
        b1, b2, b3, b4 = data[21:25]
        width = 1 + (((b2 & 0x3F) << 8) | b1)
        height = 1 + (((b4 & 0x0F) << 10) | (b3 << 2) | (b2 >> 6))
        return width, height
    return None

def image_metadata(path: Path):
    path = Path(path)
    ext = path.suffix.lower().lstrip(".")
    try:
        with path.open("rb") as stream:
            head = stream.read(256 * 1024)
    except OSError as exc:
        return {"format": ext, "warning": str(exc)}
    size = None
    fmt = ext
    if ext == "png" and len(head) >= 24 and head[:8] == b"\x89PNG\r\n\x1a\n":
        fmt = "png"; size = struct.unpack(">II", head[16:24])
    elif ext == "gif" and len(head) >= 10 and head[:3] == b"GIF":
        fmt = "gif"; size = struct.unpack("<HH", head[6:10])
    elif ext in {"jpg", "jpeg"} and head[:2] == b"\xff\xd8":
        fmt = "jpeg"; size = _jpeg_size(head)
    elif ext == "webp":
        fmt = "webp"; size = _webp_size(head)
    elif ext == "svg" or head.lstrip().startswith(b"<svg") or b"<svg" in head[:1024]:
        fmt = "svg"
        text = head.decode("utf-8", errors="replace")
        view = re.search(r"""viewBox\s*=\s*["']\s*[-\d.]+[ ,]+[-\d.]+[ ,]+([\d.]+)[ ,]+([\d.]+)""", text, re.I)
        width = re.search(r"""\bwidth\s*=\s*["']([\d.]+)(?:px)?["']""", text, re.I)
        height = re.search(r"""\bheight\s*=\s*["']([\d.]+)(?:px)?["']""", text, re.I)
        if view:
            size = (int(float(view.group(1))), int(float(view.group(2))))
        elif width and height:
            size = (int(float(width.group(1))), int(float(height.group(1))))
    result = {"format": fmt}
    if size and size[0] > 0 and size[1] > 0:
        width, height = int(size[0]), int(size[1])
        result.update({
            "width": width, "height": height,
            "aspect_ratio": round(width / height, 4),
            "orientation": "landscape" if width > height else "portrait" if height > width else "square",
        })
    else:
        result["dimensions_available"] = False
    return result
