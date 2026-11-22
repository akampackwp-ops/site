#!/usr/bin/env python3
"""Run the shared UI browser fixture at the project's reference viewport widths.

Requires the Python Playwright package and either installed Google Chrome
(channel="chrome") or a Playwright Chromium browser. This script never installs
browsers or packages and serves the repository locally without external assets.
"""
from __future__ import annotations

import argparse
import json
import re
import sys
import threading
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from functools import partial
from urllib.parse import unquote, urlsplit

ROOT = Path(__file__).resolve().parents[2]
FIXTURE = "/theme/tests/mother-browser-test.html"
VIEWPORTS = (320, 360, 390, 430, 768, 1024, 1280, 1440, 1920, 2560, 3840)


def is_html_whitespace(char: str) -> bool:
    """Match the HTML ASCII whitespace set used to tokenize srcset candidates."""
    return char in " \t\n\r\f"


def srcset_urls(value: str):
    # Preserve commas inside data URLs; delimit candidates after descriptors.
    index = 0
    while index < len(value):
        while index < len(value) and (is_html_whitespace(value[index]) or value[index] == ','):
            index += 1
        if index >= len(value):
            break
        start = index
        while index < len(value) and not is_html_whitespace(value[index]):
            index += 1
        token = value[start:index]
        url = token.rstrip(',')
        if url:
            yield url
        if token.endswith(','):
            continue
        while index < len(value) and is_html_whitespace(value[index]):
            index += 1
        while index < len(value) and value[index] != ',':
            index += 1
        if index < len(value):
            index += 1

def is_css_whitespace(char: str) -> bool:
    """Match CSS whitespace tokens, not Python's broader Unicode whitespace set."""
    return char in " \t\n\r\f"


def decode_css_escapes(raw: str) -> str:
    decoded = []
    position = 0
    while position < len(raw):
        if raw[position] != "\\":
            decoded.append(raw[position])
            position += 1
            continue
        position += 1
        if position >= len(raw):
            break
        if raw[position] in "0123456789abcdefABCDEF":
            start = position
            while position < len(raw) and position - start < 6 and raw[position] in "0123456789abcdefABCDEF":
                position += 1
            codepoint = int(raw[start:position], 16)
            if position < len(raw) and raw[position] in "\r\n\f":
                if raw[position] == "\r" and position + 1 < len(raw) and raw[position + 1] == "\n":
                    position += 2
                else:
                    position += 1
            elif position < len(raw) and is_css_whitespace(raw[position]):
                position += 1
            if codepoint == 0 or codepoint > 0x10FFFF or 0xD800 <= codepoint <= 0xDFFF:
                decoded.append("\uFFFD")
            else:
                decoded.append(chr(codepoint))
        elif raw[position] in "\r\n\f":
            if raw[position] == "\r" and position + 1 < len(raw) and raw[position + 1] == "\n":
                position += 2
            else:
                position += 1
        else:
            decoded.append(raw[position])
            position += 1
    return "".join(decoded)


def css_import_urls(value: str):
    """Extract @import targets outside comments and ordinary CSS strings."""
    imports = []
    index = 0
    length = len(value)

    def skip_escape(position: int) -> int:
        position += 1
        if position >= length:
            return position
        if value[position] in "0123456789abcdefABCDEF":
            digits = 0
            while position < length and digits < 6 and value[position] in "0123456789abcdefABCDEF":
                position += 1
                digits += 1
            if position < length and value[position] == "\r" and position + 1 < length and value[position + 1] == "\n":
                return position + 2
            if position < length and is_css_whitespace(value[position]):
                return position + 1
            return position
        if value[position] == "\r" and position + 1 < length and value[position + 1] == "\n":
            return position + 2
        if value[position] in "\r\n\f":
            return position + 1
        return position + 1

    def skip_comment(position: int) -> int:
        close = value.find("*/", position + 2)
        return length if close < 0 else close + 2

    while index < length:
        if value.startswith("/*", index):
            index = skip_comment(index)
            continue
        if value[index] == "\\":
            index = skip_escape(index)
            continue
        if value[index] in "\"'":
            quote = value[index]
            index += 1
            while index < length:
                if value[index] == "\\":
                    index = skip_escape(index)
                elif value[index] == quote:
                    index += 1
                    break
                else:
                    index += 1
            continue
        if value[index:index + 7].lower() != "@import":
            index += 1
            continue
        after_keyword = index + 7
        if after_keyword < length and (value[after_keyword].isalnum() or value[after_keyword] in "_-\\\\" or ord(value[after_keyword]) >= 0x80):
            index += 7
            continue

        index = after_keyword
        while index < length:
            if is_css_whitespace(value[index]):
                index += 1
            elif value.startswith("/*", index):
                index = skip_comment(index)
            else:
                break
        if index >= length:
            break

        if value[index] in "\"'":
            quote = value[index]
            index += 1
            raw = []
            closed = False
            while index < length:
                char = value[index]
                if char == "\\":
                    next_index = skip_escape(index)
                    raw.append(value[index:next_index])
                    index = next_index
                elif char == quote:
                    index += 1
                    closed = True
                    break
                else:
                    raw.append(char)
                    index += 1
            if closed:
                target = decode_css_escapes("".join(raw))
                if target:
                    imports.append(target)
            continue

        if value[index:index + 4].lower() == "url(":
            end = index + 4
            quote = None
            while end < length:
                char = value[end]
                if char == "\\":
                    end = skip_escape(end)
                    continue
                if quote:
                    if char == quote:
                        quote = None
                elif char in "\"'":
                    quote = char
                elif value.startswith("/*", end):
                    end = skip_comment(end)
                    continue
                elif char == ")":
                    break
                end += 1
            if end < length and value[end] == ")":
                target = next(css_url_urls(value[index:end + 1]), "")
                if target:
                    imports.append(target)
                index = end + 1
            else:
                index = length
            continue

        index += 1

    yield from imports


def css_url_urls(value: str):
    """Read url() functions while respecting CSS comments, strings and escapes."""
    urls = []
    index = 0
    length = len(value)

    def skip_escape(position: int) -> int:
        position += 1
        if position >= length:
            return position
        if value[position] in "0123456789abcdefABCDEF":
            digits = 0
            while position < length and digits < 6 and value[position] in "0123456789abcdefABCDEF":
                position += 1
                digits += 1
            if position < length and value[position] == "\r" and position + 1 < length and value[position + 1] == "\n":
                return position + 2
            if position < length and is_css_whitespace(value[position]):
                return position + 1
            return position
        if value[position] == "\r" and position + 1 < length and value[position + 1] == "\n":
            return position + 2
        if value[position] in "\r\n\f":
            return position + 1
        return position + 1


    def skip_space_comments(position: int) -> int:
        while position < length:
            if is_css_whitespace(value[position]):
                position += 1
            elif value.startswith("/*", position):
                close = value.find("*/", position + 2)
                if close < 0:
                    return length
                position = close + 2
            else:
                break
        return position

    while index < length:
        if value.startswith("/*", index):
            close = value.find("*/", index + 2)
            index = length if close < 0 else close + 2
            continue
        if value[index] == "\\":
            index = skip_escape(index)
            continue
        if value[index] in "\"'":
            quote = value[index]
            index += 1
            while index < length:
                if value[index] == "\\":
                    index = skip_escape(index)
                elif value[index] == quote:
                    index += 1
                    break
                else:
                    index += 1
            continue
        if value[index:index + 4].lower() != "url(":
            index += 1
            continue
        if index and (value[index - 1].isalnum() or value[index - 1] in "_-\\@#"
                      or ord(value[index - 1]) >= 0x80):
            index += 1
            continue

        index = skip_space_comments(index + 4)
        quote = value[index] if index < length and value[index] in "\"'" else None
        if quote:
            index += 1
        raw = []
        closed = False
        while index < length:
            char = value[index]
            if not quote and value.startswith("/*", index):
                close = value.find("*/", index + 2)
                if close < 0:
                    break
                index = close + 2
            elif char == "\\":
                next_index = skip_escape(index)
                raw.append(value[index:next_index])
                index = next_index
            elif quote and char == quote:
                index = skip_space_comments(index + 1)
                if index < length and value[index] == ")":
                    index += 1
                    closed = True
                break
            elif not quote and char == ")":
                index += 1
                closed = True
                break
            elif not quote and char in "\"'":
                break
            else:
                raw.append(char)
                index += 1
        if closed:
            raw_url = "".join(raw)
            # Remove only unescaped trailing CSS whitespace. A whitespace
            # character may be part of a simple escape or a hex escape terminator.
            while raw_url and is_css_whitespace(raw_url[-1]):
                cursor = len(raw_url) - 2
                hex_digits = 0
                while cursor >= 0 and raw_url[cursor] in "0123456789abcdefABCDEF" and hex_digits < 6:
                    cursor -= 1
                    hex_digits += 1
                if cursor >= 0 and raw_url[cursor] == "\\" and hex_digits:
                    break
                slash_count = 0
                cursor = len(raw_url) - 2
                while cursor >= 0 and raw_url[cursor] == "\\":
                    slash_count += 1
                    cursor -= 1
                if slash_count % 2:
                    break
                raw_url = raw_url[:-1]
            url = decode_css_escapes(raw_url)
            if url:
                urls.append(url)
    yield from urls


def audit_shared_assets() -> list[dict[str, object]]:
    """Guard shared CSS/JS conventions without changing page markup."""
    css = (ROOT / "theme/css/mother.css").read_text(encoding="utf-8")
    rtl_css = (ROOT / "theme/css/rtl.css").read_text(encoding="utf-8")
    font_css = css + "\n" + rtl_css
    js = (ROOT / "theme/js/mother.js").read_text(encoding="utf-8")
    fixture_js = (ROOT / "theme/tests/mother-browser-test.js").read_text(encoding="utf-8")
    html = (ROOT / "theme/1-new.html").read_text(encoding="utf-8")
    footer_marker = "<!-- component: site-footer | style: standard -->"
    header_html, footer_html = html.split(footer_marker, 1) if footer_marker in html else (html, "")
    theme_pages = sorted((ROOT / "theme").glob("*.html"))
    theme_css_files = sorted((ROOT / "theme").rglob("*.css"))
    legacy_factory_classes = []
    legacy_factory_selectors = []
    for path in theme_pages:
        source = path.read_text(encoding="utf-8")
        for value in re.findall(r"""class=["']([^"']*)["']""", source):
            legacy_factory_classes.extend(
                f"{path.relative_to(ROOT)}:{token}"
                for token in value.split()
                if re.fullmatch(r"(?:p[0-9]+-)?factory(?:-[\w-]+)?", token)
            )
        legacy_factory_selectors.extend(
            f"{path.relative_to(ROOT)}:{selector}"
            for selector in re.findall(r"\.((?:p[0-9]+-)?factory(?:-[\w-]+)?)\b", source)
        )
    for path in theme_css_files:
        source = path.read_text(encoding="utf-8")
        legacy_factory_selectors.extend(
            f"{path.relative_to(ROOT)}:{selector}"
            for selector in re.findall(r"\.((?:p[0-9]+-)?factory(?:-[\w-]+)?)\b", source)
        )

    class_tokens = sorted(set(re.findall(r"(?<![\w-])\.([A-Za-z_][\w-]*)", css)))
    page_classes = sorted({
        token
        for value in re.findall(r"""class=["']([^"']*)["']""", html)
        for token in value.split()
    })
    fixture_classes = sorted({
        token
        for fixture in (ROOT / "theme/tests").glob("*.html")
        for value in re.findall(r"""class=["']([^"']*)["']""", fixture.read_text(encoding="utf-8"))
        for token in value.split()
    })
    hooks = sorted(set(re.findall(r"data-ui-[a-z0-9-]+", js)))
    container_width_is_class_local = bool(re.search(r"\.container\s*\{[^{}]*inline-size\s*:\s*min\([^;]*1300px", css, re.S))
    css_urls = re.findall(r"""url\(\s*(["']?)(.*?)\1\s*\)""", font_css, re.IGNORECASE)
    font_urls = [value for _, value in css_urls if value.lower().endswith((".woff", ".woff2", ".ttf", ".otf"))]
    font_paths = [ROOT / "theme/css" / value for value in font_urls]
    missing_fonts = [value for value, path in zip(font_urls, font_paths) if not path.is_file()]
    remote_fonts = [value for value in font_urls if re.match(r"^(?:https?:)?//", value)]
    font_face_blocks = re.findall(r"@font-face\s*\{([^}]*)\}", font_css, re.IGNORECASE)
    heading_match = re.search(
        r"h1,\s*h2,\s*h3,\s*h4,\s*\.heading\s*\{([^}]*)\}",
        css,
    )
    heading_base = heading_match.group(1) if heading_match else ""
    css_comments = re.findall(r"/\*([\s\S]*?)\*/", css)
    js_comments = re.findall(r"/\*([\s\S]*?)\*/|//([^\n]*)", js)
    comments = [item.strip() for item in css_comments]
    comments.extend((block or line).strip() for block, line in js_comments)

    from html.parser import HTMLParser

    class PageAuditParser(HTMLParser):
        VOID_TAGS = {
            "area", "base", "br", "col", "embed", "hr", "img", "input",
            "link", "meta", "param", "source", "track", "wbr",
        }

        def __init__(self):
            super().__init__(convert_charrefs=True)
            self.nodes = []
            self.stack = []

        def handle_starttag(self, tag, attrs):
            node = {
                "tag": tag,
                "attrs": dict(attrs),
                "text": "",
                "parent": self.stack[-1] if self.stack else None,
            }
            self.nodes.append(node)
            if tag not in self.VOID_TAGS:
                self.stack.append(node)

        def handle_startendtag(self, tag, attrs):
            self.nodes.append({
                "tag": tag,
                "attrs": dict(attrs),
                "text": "",
                "parent": self.stack[-1] if self.stack else None,
            })

        def handle_endtag(self, tag):
            for index in range(len(self.stack) - 1, -1, -1):
                if self.stack[index]["tag"] == tag:
                    del self.stack[index:]
                    break

        def handle_data(self, data):
            for node in self.stack:
                node["text"] += data

    parser = PageAuditParser()
    parser.feed(html)
    nodes = parser.nodes
    attrs = [node["attrs"] for node in nodes]
    tags = [node["tag"] for node in nodes]
    ids = [item.get("id") for item in attrs if item.get("id")]
    id_set = set(ids)
    anchors = [node for node in nodes if node["tag"] == "a"]
    images = [node for node in nodes if node["tag"] == "img"]
    buttons = [node for node in nodes if node["tag"] == "button"]
    sections = [node["attrs"] for node in nodes if node["tag"] == "section"]
    headings = [node["tag"] for node in nodes if re.fullmatch(r"h[1-6]", node["tag"])]
    heading_levels = [int(tag[1]) for tag in headings]
    link_targets = [node["attrs"].get("href") for node in anchors]
    fragment_targets = [
        target[1:] for target in link_targets
        if isinstance(target, str) and target.startswith("#")
    ]
    invalid_link_targets = [
        target for target in link_targets
        if not isinstance(target, str)
        or not target.strip()
        or target.strip() == "#"
        or target.strip().lower().startswith(("javascript:", "data:"))
    ]
    inert_buttons = [
        node["attrs"] for node in buttons
        if not any(hook in node["attrs"] for hook in (
            "data-ui-menu-toggle", "data-ui-disclosure", "data-ui-password-toggle"
        ))
        and node["attrs"].get("type") not in ("submit", "reset")
    ]

    def has_accessible_name(node):
        item = node["attrs"]
        if any(item.get(key, "").strip() for key in ("aria-label", "aria-labelledby", "title")):
            return True
        if node["text"].strip():
            return True
        return any(
            child["tag"] == "img" and child["attrs"].get("alt", "").strip()
            for child in nodes if child["parent"] is node
        )

    def image_alt_is_valid(node):
        item = node["attrs"]
        if item.get("alt", "").strip():
            return True
        if item.get("aria-hidden") == "true" or item.get("role") == "presentation":
            return True
        parent = node["parent"]
        return bool(
            parent and parent["tag"] == "a" and has_accessible_name(parent)
        )

    image_dimension_report = [
        node["attrs"].get("src", "")
        for node in images
        if not (
            node["attrs"].get("width", "").isdigit()
            and node["attrs"].get("height", "").isdigit()
            and int(node["attrs"].get("width", "0")) > 0
            and int(node["attrs"].get("height", "0")) > 0
        )
    ]
    external_blank_links = [
        node["attrs"] for node in anchors
        if node["attrs"].get("target", "").lower() == "_blank"
    ]
    iframes = [node["attrs"] for node in nodes if node["tag"] == "iframe"]
    navs = [node["attrs"] for node in nodes if node["tag"] == "nav"]
    scripts = [node["attrs"] for node in nodes if node["tag"] == "script"]
    page_checks = [
        ("HTML5 doctype is explicit", html.lstrip().lower().startswith("<!doctype html>")),
        ("document language is Persian", bool(re.search(r"""<html\b[^>]*\blang=["']fa["']""", html, re.I))),
        ("document direction is RTL", bool(re.search(r"""<html\b[^>]*\bdir=["']rtl["']""", html, re.I))),
        ("document title is present", bool(re.search(r"<title>\s*[^<]+\s*</title>", html, re.I))),
        ("meta description is present", bool(re.search(r"""<meta\b[^>]*name=["']description["'][^>]*content=["'][^"']{40,}["']""", html, re.I))),
        ("one main landmark exists", tags.count("main") == 1),
        ("one primary H1 exists", headings.count("h1") == 1),
        ("headings start at level one", bool(headings) and headings[0] == "h1"),
        ("heading levels do not skip", all(
            current <= previous + 1
            for previous, current in zip(heading_levels, heading_levels[1:])
        )),
        ("section IDs are unique", len(
            [item.get("id") for item in sections if item.get("id")]
        ) == len(set(
            item.get("id") for item in sections if item.get("id")
        ))),
        ("all document IDs are unique", len(ids) == len(id_set)),
        ("links have non-empty actionable destinations", not invalid_link_targets),
        ("internal fragment links resolve", all(target in id_set for target in fragment_targets)),
        ("buttons expose a supported action", not inert_buttons),
        ("all images have explicit alt text", all("alt" in item for item in (node["attrs"] for node in images))),
        ("empty image alt is used only decoratively", all(image_alt_is_valid(node) for node in images)),
        ("all links have accessible names", all(has_accessible_name(node) for node in anchors)),
        ("buttons declare an explicit type", all(
            node["attrs"].get("type") in ("button", "submit", "reset")
            for node in buttons
        )),
        ("buttons have accessible names", all(has_accessible_name(node) for node in buttons)),
        ("no inline event-handler attributes", not any(
            name.lower().startswith("on") for item in attrs for name in item
        )),
        ("no inline style attributes", not any("style" in item for item in attrs)),
        ("no positive tabindex values", not any(
            item.get("tabindex", "").lstrip("+").isdigit()
            and int(item.get("tabindex")) > 0
            for item in attrs if item.get("tabindex")
        )),
        ("UTF-8 document encoding is declared", bool(re.search(r"""<meta\b[^>]*charset=["']?utf-8""", html, re.I))),
        ("viewport metadata is present", bool(re.search(r"""<meta\b[^>]*name=["']viewport["']""", html, re.I))),
        ("page title is within a useful length", bool(re.search(r"<title>[^<]{15,60}</title>", html, re.I))),
        ("meta description is within a useful length", bool(re.search(r"""<meta\b[^>]*name=["']description["'][^>]*content=["'][^"']{50,160}["']""", html, re.I))),
        ("stylesheet is linked locally", bool(re.search(r"""<link\b[^>]*rel=["']stylesheet["'][^>]*href=["']css/[^"']+["']""", html, re.I))),
        ("navigation landmarks have accessible names", all(
            item.get("aria-label", "").strip() or item.get("aria-labelledby", "").strip()
            for item in navs
        )),
        ("new-tab links use safe rel values", all(
            {"noopener", "noreferrer"}.issubset(
                set(item.get("rel", "").lower().split())
            ) for item in external_blank_links
        )),
        ("embedded frames have titles", all(item.get("title", "").strip() for item in iframes)),
        ("external scripts defer or load asynchronously", all(
            "defer" in item or "async" in item for item in scripts if item.get("src", "").strip()
        )),
        ("obsolete presentational elements are absent", not any(
            node["tag"] in {"font", "center", "marquee"} for node in nodes
        )),
        ("declared image dimensions are valid; missing sizes are reported", all(
            not item.get("width") and not item.get("height")
            or item.get("width", "").isdigit()
            and item.get("height", "").isdigit()
            and int(item.get("width", "0")) > 0
            and int(item.get("height", "0")) > 0
            for item in attrs if item.get("src") and item in [node["attrs"] for node in images]
        )),
        ("below-fold images use lazy loading", all(
            node["attrs"].get("loading") == "lazy" for node in images[2:]
        )),
        ("viewport does not restrict user zoom", not re.search(
            r"user-scalable\s*=\s*no|maximum-scale\s*=\s*[0-4](?:\D|$)",
            html, re.I
        )),
    ]
    page_checks = [
        {
            "test": name,
            "passed": bool(passed),
            "detail": (
                {"page": "theme/1-new.html", "imagesWithoutIntrinsicSize": image_dimension_report}
                if name == "declared image dimensions are valid; missing sizes are reported"
                else (
                    {
                        "page": "theme/1-new.html",
                        "imagesWithoutLazyLoading": [
                            node["attrs"].get("src", "")
                            for node in images[2:]
                            if node["attrs"].get("loading") != "lazy"
                        ],
                    }
                    if name == "below-fold images use lazy loading"
                    else (
                        {
                            "page": "theme/1-new.html",
                            "invalidLinkTargets": invalid_link_targets,
                        }
                        if name == "links have non-empty actionable destinations"
                        else (
                            {
                                "page": "theme/1-new.html",
                                "unresolvedFragments": [
                                    target for target in fragment_targets if target not in id_set
                                ],
                            }
                            if name == "internal fragment links resolve"
                            else (
                                {
                                    "page": "theme/1-new.html",
                                    "inertButtons": inert_buttons,
                                }
                                if name == "buttons expose a supported action"
                                else "theme/1-new.html"
                            )
                        )
                    )
                )
            ),
        }
        for name, passed in page_checks
    ]

    all_page_navigation_issues = []
    for path in theme_pages:
        source = path.read_text(encoding="utf-8")
        page_parser = PageAuditParser()
        page_parser.feed(source)
        page_nodes = page_parser.nodes
        page_ids = [node["attrs"].get("id") for node in page_nodes if node["attrs"].get("id")]
        page_id_set = set(page_ids)
        page_links = [node for node in page_nodes if node["tag"] == "a"]
        duplicate_ids = sorted({value for value in page_ids if page_ids.count(value) > 1})
        invalid_destinations = []
        unresolved_destinations = []
        navigation_fragments = []
        for node in page_links:
            href = node["attrs"].get("href")
            if not isinstance(href, str) or not href.strip() or href.strip() == "#":
                invalid_destinations.append(href)
            elif href.strip().lower().startswith(("javascript:", "data:")):
                invalid_destinations.append(href)
            elif href.startswith("#") and href[1:] not in page_id_set:
                ancestors = []
                parent = node.get("parent")
                while parent:
                    ancestors.append(parent["tag"])
                    parent = parent.get("parent")
                if "nav" in ancestors or "footer" in ancestors:
                    navigation_fragments.append(href)
                else:
                    unresolved_destinations.append(href)
        if duplicate_ids or invalid_destinations or navigation_fragments:
            all_page_navigation_issues.append({
                "page": str(path.relative_to(ROOT)),
                "duplicateIds": duplicate_ids,
                "invalidDestinations": invalid_destinations,
                "unresolvedNavigationFragments": navigation_fragments,
                "contentFragmentsForReview": sorted(set(unresolved_destinations)),
            })
    all_page_navigation_check = {
        "test": "all theme HTML pages have unique IDs and actionable navigation destinations",
        "passed": not all_page_navigation_issues,
        "detail": {
            "pagesAudited": len(theme_pages),
            "issues": all_page_navigation_issues,
        },
    }

    cross_page_link_issues = []
    page_by_path = {item.resolve(): item for item in theme_pages}
    for source_path in theme_pages:
        source = source_path.read_text(encoding="utf-8")
        page_parser = PageAuditParser()
        page_parser.feed(source)
        for node in page_parser.nodes:
            if node["tag"] != "a":
                continue
            href = node["attrs"].get("href")
            if not isinstance(href, str) or not href.strip():
                continue
            parsed = urlsplit(href.strip())
            if parsed.scheme or parsed.netloc or not parsed.path:
                continue
            raw_path = unquote(parsed.path)
            candidate = (
                (ROOT / raw_path.lstrip("/")).resolve()
                if raw_path.startswith("/")
                else (source_path.parent / raw_path).resolve()
            )
            if not raw_path.lower().endswith(".html") and candidate not in page_by_path:
                continue
            target_page = page_by_path.get(candidate)
            if target_page is None:
                cross_page_link_issues.append({
                    "source": str(source_path.relative_to(ROOT)),
                    "href": href,
                    "issue": "missing local HTML target",
                })
                continue
            if parsed.fragment:
                target_parser = PageAuditParser()
                target_parser.feed(target_page.read_text(encoding="utf-8"))
                target_ids = {
                    item["attrs"].get("id")
                    for item in target_parser.nodes
                    if item["attrs"].get("id")
                }
                fragment = unquote(parsed.fragment)
                if fragment not in target_ids:
                    cross_page_link_issues.append({
                        "source": str(source_path.relative_to(ROOT)),
                        "href": href,
                        "target": str(target_page.relative_to(ROOT)),
                        "issue": "missing target fragment",
                        "fragment": fragment,
                    })
    cross_page_navigation_check = {
        "test": "relative and root-local links to theme HTML pages resolve to real files and fragments",
        "passed": not cross_page_link_issues,
        "detail": {"pagesAudited": len(theme_pages), "issues": cross_page_link_issues},
    }

    local_asset_issues = []
    asset_attributes = {"src", "poster"}
    for source_path in theme_pages:
        source = source_path.read_text(encoding="utf-8")
        page_parser = PageAuditParser()
        page_parser.feed(source)
        for node in page_parser.nodes:
            attrs = node["attrs"]
            candidates = []
            for attribute in asset_attributes:
                value = attrs.get(attribute)
                if isinstance(value, str) and value.strip():
                    candidates.append((attribute, value.strip()))
            srcset = attrs.get("srcset")
            if isinstance(srcset, str):
                for value in srcset_urls(srcset):
                    candidates.append(("srcset", value))
            if node["tag"] == "link":
                href = attrs.get("href")
                if isinstance(href, str) and href.strip():
                    parsed_link = urlsplit(href.strip())
                    if Path(unquote(parsed_link.path)).suffix:
                        candidates.append(("href", href.strip()))
            if node["tag"] == "a":
                href = attrs.get("href")
                if isinstance(href, str) and href.strip():
                    parsed_href = urlsplit(href.strip())
                    if (
                        not parsed_href.scheme
                        and not parsed_href.netloc
                        and Path(unquote(parsed_href.path)).suffix
                        and Path(unquote(parsed_href.path)).suffix.lower() != ".html"
                    ):
                        candidates.append(("href", href.strip()))
            for attribute, value in candidates:
                parsed = urlsplit(value)
                if parsed.scheme or parsed.netloc or not parsed.path:
                    continue
                raw_path = unquote(parsed.path)
                candidate_path = (
                    (ROOT / raw_path.lstrip("/")).resolve()
                    if raw_path.startswith("/")
                    else (source_path.parent / raw_path).resolve()
                )
                try:
                    candidate_path.relative_to(ROOT.resolve())
                except ValueError:
                    local_asset_issues.append({
                        "source": str(source_path.relative_to(ROOT)),
                        "attribute": attribute,
                        "value": value,
                        "issue": "path escapes repository root",
                    })
                    continue
                if not candidate_path.is_file():
                    local_asset_issues.append({
                        "source": str(source_path.relative_to(ROOT)),
                        "attribute": attribute,
                        "value": value,
                        "resolved": str(candidate_path.relative_to(ROOT)),
                        "issue": "missing local file",
                    })
    css_asset_issues = []
    for stylesheet in sorted((ROOT / "theme").rglob("*.css")):
        css_source = stylesheet.read_text(encoding="utf-8")
        for value in css_url_urls(css_source):
            parsed = urlsplit(value)
            if parsed.scheme or parsed.netloc or not parsed.path:
                continue
            raw_path = unquote(parsed.path)
            candidate_path = (
                (ROOT / raw_path.lstrip("/")).resolve()
                if raw_path.startswith("/")
                else (stylesheet.parent / raw_path).resolve()
            )
            try:
                candidate_path.relative_to(ROOT.resolve())
            except ValueError:
                css_asset_issues.append({
                    "source": str(stylesheet.relative_to(ROOT)),
                    "value": value,
                    "issue": "path escapes repository root",
                })
                continue
            if not candidate_path.is_file():
                css_asset_issues.append({
                    "source": str(stylesheet.relative_to(ROOT)),
                    "value": value,
                    "resolved": str(candidate_path.relative_to(ROOT)),
                    "issue": "missing local CSS resource",
                })

    css_import_issues = []
    for stylesheet in sorted((ROOT / "theme").rglob("*.css")):
        css_source = stylesheet.read_text(encoding="utf-8")
        for value in css_import_urls(css_source):
            parsed = urlsplit(value)
            if parsed.scheme or parsed.netloc or not parsed.path:
                continue
            raw_path = unquote(parsed.path)
            candidate_path = (
                (ROOT / raw_path.lstrip("/")).resolve()
                if raw_path.startswith("/")
                else (stylesheet.parent / raw_path).resolve()
            )
            try:
                candidate_path.relative_to(ROOT.resolve())
            except ValueError:
                css_import_issues.append({
                    "source": str(stylesheet.relative_to(ROOT)),
                    "value": value,
                    "issue": "import path escapes repository root",
                })
                continue
            if not candidate_path.is_file():
                css_import_issues.append({
                    "source": str(stylesheet.relative_to(ROOT)),
                    "value": value,
                    "resolved": str(candidate_path.relative_to(ROOT)),
                    "issue": "missing local CSS import",
                })

    css_url_cases = {
        'background: url("images/a.webp")': ["images/a.webp"],
        'background: url("folder\\2F' + "\t" + 'images.webp")': ["folder/images.webp"],
        'background: url("folder\\2F' + "\n" + 'images.webp")': ["folder/images.webp"],
        'background: url("folder\\2F' + "\r" + 'images.webp")': ["folder/images.webp"],
        'background: url("folder\\2F' + "\f" + 'images.webp")': ["folder/images.webp"],
        "src: url('fonts/a.woff2')": ["fonts/a.woff2"],
        "mask: url(../icons/a.svg)": ["../icons/a.svg"],
        '/* background: url("ignored.webp"); */\nbackground: url(real.webp)': ["real.webp"],
        'content: "url(fake.webp)"; background: url(real.webp)': ["real.webp"],
        r'background: url(images\/hero\ banner.webp)': ["images/hero banner.webp"],
        r'background: url(images/hero\000020banner.webp)': ["images/hero banner.webp"],
        'background: url(images/hero%20banner.webp)': ["images/hero%20banner.webp"],
        'mask: url(#local-mask)': ["#local-mask"],
        'background: url("/theme/img/hero.webp?v=3#wide")': ["/theme/img/hero.webp?v=3#wide"],
        'background: url("https://cdn.example.test/a.webp?v=2#top")': ["https://cdn.example.test/a.webp?v=2#top"],
        'background: url("https://cdn.example.test/a.webp")': ["https://cdn.example.test/a.webp"],
        'background: url("data:image/svg+xml,%3Csvg%3E")': ["data:image/svg+xml,%3Csvg%3E"],
        'background: url("line\\\r\ncontinued.webp")': ["linecontinued.webp"],
        'background: url("line\\\ncontinued.webp")': ["linecontinued.webp"],
        'background: url("line\\\fcontinued.webp")': ["linecontinued.webp"],
        r'background: url("folder\\name.webp")': ["folder\\name.webp"],
        r"""background: url('quoted\'name.webp')""": ["quoted'name.webp"],
        r"""background: url('folder\\name.webp')""": ["folder\\name.webp"],
        r'background: url(folder\\name.webp)': ["folder\\name.webp"],
        'background: url("invalid\\0name.webp")': ["invalid�name.webp"],
        r"""background: url('invalid\0name.webp')""": ["invalid�name.webp"],
        r"""background: url('invalid\000000name.webp')""": ["invalid�name.webp"],
        r'background: url(invalid\D800name.webp)': ["invalid�name.webp"],
        r'background: url(invalid\0name.webp)': ["invalid�name.webp"],
        r'background: url(invalid\000000name.webp)': ["invalid�name.webp"],
        r'background: url(invalid\110000name.webp)': ["invalid�name.webp"],
        r'background: url(valid\10FFFF.webp)': ["valid\U0010ffff.webp"],
        r'background: url(folder\0000412.webp)': ["folderA2.webp"],
        r'background: url(assets\2f images\20 hero.webp)': ["assets/images hero.webp"],
        r'background: url(icon\)front.svg)': ["icon)front.svg"],
        r'background: url(folder\;name.webp)': ["folder;name.webp"],
        r'background: url(folder\(name.webp)': ["folder(name.webp"],
        r'background: url(folder\?query\#fragment.webp)': ["folder?query#fragment.webp"],
        r'background: url(folder\]name\{part.webp)': ["folder]name{part.webp"],
        r'background: url(folder\"quoted\'name.webp)': ['folder"quoted\'name.webp'],
        r'background: url(folder\22 name.webp)': ['folder"name.webp'],
        r'background: url(folder\29 )': ["folder)"],
        r'background: url(folder\)part\).webp)': ["folder)part).webp"],
        r'background: url(folder\2F name.webp)': ["folder/name.webp"],
        r'background: url(folder\00002Fname.webp)': ["folder/name.webp"],
        r'background: url(folder\2F' + "\t" + 'images.webp)': ["folder/images.webp"],
        r'background: url(folder\2F' + "\n" + 'images.webp)': ["folder/images.webp"],
        r'background: url(folder\2F' + "\r" + 'images.webp)': ["folder/images.webp"],
        r'background: url(folder\2F' + "\f" + 'images.webp)': ["folder/images.webp"],
        r'background: url(folder\ )': ["folder "],
        r'background: url(folder\20 )': ["folder "],
        r'background: url(folder\ name.webp)': ["folder name.webp"],
        r'background: url(folder\20   )': ["folder "],
        r'background: url(folder   )': ["folder"],
        r'background: url(folder\\ )': ["folder\\"],
        'background: url(unquoted\\\r\ncontinued.webp)': ["unquotedcontinued.webp"],
        'background: url(unquoted\\\rcontinued.webp)': ["unquotedcontinued.webp"],
        'background: url(unquoted\\\fcontinued.webp)': ["unquotedcontinued.webp"],
        'background: noturl(fake.webp); mask: url(real.svg)': ["real.svg"],
        'background: url/**/(fake.webp); mask: url(real.svg)': ["real.svg"],
        'background: url /* separated */ (fake.webp); mask: url(real.svg)': ["real.svg"],
        r'background: foo\url(fake.webp); mask: url(real.svg)': ["real.svg"],
        r'background: \75rl(fake.webp); mask: url(real.svg)': ["real.svg"],
        'background: --url(fake.webp); mask: URL(real.svg)': ["real.svg"],
        'content: @url(fake.webp) #url(other.webp); mask: url(real.svg)': ["real.svg"],
        'background: url(bad"quoted".webp); mask: url(valid.svg)': ["valid.svg"],
        'background: url(/* leading */ "commented.webp" /* trailing */);': ["commented.webp"],
        'background: url(/* unterminated comment "broken.webp"); mask: url(valid.svg)': [],
        "background: url(assets/* joined */hero.webp)": ["assetshero.webp"],
        r"background: url(icon\/\*literal.svg)": ["icon/*literal.svg"],
        r"background: url(icon\2f\2a literal.svg)": ["icon/*literal.svg"],
        "background: url( icon.svg)": [" icon.svg"],
        "background: url(icon name.svg)": ["icon name.svg"],
        "background: icon url(fake.svg); mask: url(real.svg)": ["real.svg"],
        r"background: url(icon\41 name.svg)": ["iconA name.svg"],
        "background: url(assets/* unterminated hero.webp)": [],
        "background: url(assets/* gap */)": ["assets"],
        'background: url("assets/* literal */hero.webp")': ["assets/* literal */hero.webp"],
r'background: url("invalid\000000name.webp")': ["invalid�name.webp"],
        r'background: url("invalid\D800name.webp")': ["invalid�name.webp"],
        r"""background: url('invalid\D800name.webp')""": ["invalid�name.webp"],
        r'background: url("invalid\110000name.webp")': ["invalid�name.webp"],
        r"""background: url('invalid\110000name.webp')""": ["invalid�name.webp"],
        'background: url("line\\\rcontinued.webp")': ["linecontinued.webp"],
        r"""background: url('folder\/name.webp')""": ["folder/name.webp"],
        r"""background: url('folder\2F name.webp')""": ["folder/name.webp"],
        r"""background: url('folder\ name.webp')""": ["folder name.webp"],
        r"""background: url('folder\20 name.webp')""": ["folder name.webp"],
        r"""background: url('folder\)name.webp')""": ["folder)name.webp"],
        r"""background: url('folder\;name.webp')""": ["folder;name.webp"],
        r"""background: url('folder\{part\}name.webp')""": ["folder{part}name.webp"],
        r'background: url("folder\'quoted.webp")': ["folder'quoted.webp"],
        r'background: url("folder\/name.webp")': ["folder/name.webp"],
        r'background: url("folder\;name.webp")': ["folder;name.webp"],
        r'background: url("folder\(part\)name.webp")': ["folder(part)name.webp"],
        r'background: url("folder\{part\}name.webp")': ["folder{part}name.webp"],
        r'background: url("folder\ name.webp")': ["folder name.webp"],
        r'background: url("folder\20 name.webp")': ["folder name.webp"],
        r'background: url("folder\22 name.webp")': ['folder"name.webp'],
        r'background: url("folder\2Fname.webp")': ["folder/name.webp"],
        r'background: url(folder\/part.webp)': ["folder/part.webp"],
        r'background: url(folder\;part.webp)': ["folder;part.webp"],
        r'background: url(folder\)part.webp)': ["folder)part.webp"],
        r'background: url(folder\?query.webp)': ["folder?query.webp"],
        r'background: url(folder\#fragment.webp)': ["folder#fragment.webp"],
        r'background: url(folder\[part\].webp)': ["folder[part].webp"],
        r'background: url(folder\,part.webp)': ["folder,part.webp"],
        r'background: url(folder\=part.webp)': ["folder=part.webp"],
        r'background: url(folder\+part.webp)': ["folder+part.webp"],
        r'background: url(folder\%part.webp)': ["folder%part.webp"],
        r'background: url(folder\&part.webp)': ["folder&part.webp"],
        r'background: url(folder\@part.webp)': ["folder@part.webp"],
        r'background: url(folder\:part.webp)': ["folder:part.webp"],
        r'background: url(folder\.part.webp)': ["folder.part.webp"],
        r'background: url(folder\_part.webp)': ["folder_part.webp"],
        r"""background: url(folder\
continued.webp)""": ["foldercontinued.webp"],
        r"""background: url(folder\continued.webp)""": ["foldercontinued.webp"],
        r"""background: url(folder\
continued.webp)""": ["foldercontinued.webp"],
        'background: url(folder\\' + "\t" + 'name.webp)': ["folder\tname.webp"],
        r'background: url(folder\9 name.webp)': ["folder\tname.webp"],
        r'background: url("folder\9 name.webp")': ["folder\tname.webp"],
        r'background: url(folder\9' + "\r" + 'name.webp)': ["folder\tname.webp"],
        r'background: url(folder\9' + "\n" + 'name.webp)': ["folder\tname.webp"],
        r'background: url(folder\9' + "\f" + 'name.webp)': ["folder\tname.webp"],
        r"""background: url('folder\9""" + "\r" + r"""name.webp')""": ["folder\tname.webp"],
        r'background: url("folder\9' + "\n" + 'name.webp")': ["folder\tname.webp"],
        r'background: url(folder\9' + "\r\n" + 'name.webp)': ["folder\tname.webp"],
        r'background: url("folder\9' + "\r\n" + 'name.webp")': ["folder\tname.webp"],
        r"""background: url('folder\9""" + "\r\n" + r"""name.webp')""": ["folder\tname.webp"],
        r'background: url(folder\000009' + "\r\n" + 'name.webp)': ["folder\tname.webp"],
        r'background: url(folder\9' + "\r\n" + 'sub/name.webp)': ["folder\tsub/name.webp"],
        r'background: url(folder\2F' + "\r\n" + 'name.webp)': ["folder/name.webp"],
        r'background: url("folder\2F' + "\r\n" + 'name.webp")': ["folder/name.webp"],
        r'background: url(folder\20' + "\r\n" + 'name.webp)': ["folder name.webp"],
        r'background: url("folder\20' + "\r\n" + 'name.webp")': ["folder name.webp"],
        "background: url('line" + "\\" + "\r\n" + "continued.webp')": ["linecontinued.webp"],
        "background: url('line" + "\\" + "\n" + "continued.webp')": ["linecontinued.webp"],
        "background: url('line" + "\\" + "\r" + "continued.webp')": ["linecontinued.webp"],
        "background: url('line" + "\\" + "\f" + "continued.webp')": ["linecontinued.webp"],
        "background: url('folder" + "\\" + "2F" + "\t" + "name.webp')": ["folder/name.webp"],
        "background: url('folder" + "\\" + "2F" + "\n" + "name.webp')": ["folder/name.webp"],
        "background: url('folder" + "\\" + "2F" + "\r" + "name.webp')": ["folder/name.webp"],
        "background: url('folder" + "\\" + "2F" + "\f" + "name.webp')": ["folder/name.webp"],
        "background: url('folder" + "\\" + "20" + "\t" + "name.webp')": ["folder name.webp"],
        "background: url('folder" + "\\" + "20" + "\n" + "name.webp')": ["folder name.webp"],
        "background: url('folder" + "\\" + "20" + "\r" + "name.webp')": ["folder name.webp"],
        "background: url('folder" + "\\" + "20" + "\f" + "name.webp')": ["folder name.webp"],
        "background: url('folder" + "\\" + "20" + "\r\n" + "name.webp')": ["folder name.webp"],
        "background: url('folder" + "\\" + "00002F" + "\t" + "name.webp')": ["folder/name.webp"],
        "background: url('folder" + "\\" + "00002F" + "\n" + "name.webp')": ["folder/name.webp"],
        "background: url('folder" + "\\" + "00002F" + "\r" + "name.webp')": ["folder/name.webp"],
        "background: url('folder" + "\\" + "00002F" + "\f" + "name.webp')": ["folder/name.webp"],
        "background: url('folder" + "\\" + "000020" + "\t" + "name.webp')": ["folder name.webp"],
        "background: url('folder" + "\\" + "000020" + "\n" + "name.webp')": ["folder name.webp"],
        "background: url('folder" + "\\" + "000020" + "\r\n" + "name.webp')": ["folder name.webp"],
        "background: url('folder" + "\\00002F" + "\t" + "name.webp')": ["folder/name.webp"],
        "background: url('folder" + "\\00002F" + "\n" + "name.webp')": ["folder/name.webp"],
        "background: url('folder" + "\\00002F" + "\r" + "name.webp')": ["folder/name.webp"],
        "background: url('folder" + "\\00002F" + "\f" + "name.webp')": ["folder/name.webp"],
        "background: url('folder" + "\\00002F" + "\r\n" + "name.webp')": ["folder/name.webp"],
        "background: url('folder" + "\\000020" + "\t" + "name.webp')": ["folder name.webp"],
        "background: url('folder" + "\\000020" + "\n" + "name.webp')": ["folder name.webp"],
        "background: url('folder" + "\\000020" + "\r" + "name.webp')": ["folder name.webp"],
        "background: url('folder" + "\\000020" + "\f" + "name.webp')": ["folder name.webp"],
        "background: url('folder" + "\\000020" + "\r\n" + "name.webp')": ["folder name.webp"],
        "background: url('folder" + "\\000027" + "\t" + "name.webp')": ["folder'name.webp"],
        "background: url('folder" + "\\000022" + "\n" + "name.webp')": ["folder\"name.webp"],
        "background: url('folder" + "\\000028" + "\r" + "name.webp')": ["folder(name.webp"],
        "background: url('folder" + "\\000029" + "\f" + "name.webp')": ["folder)name.webp"],
        "background: url('folder" + "\\00003B" + "\r\n" + "name.webp')": ["folder;name.webp"],
        "background: url('folder" + "\\00005C" + "\t" + "name.webp')": ["folder\\name.webp"],
        "background: url('folder" + "\\00005C" + "\n" + "name.webp')": ["folder\\name.webp"],
        "background: url('folder" + "\\00005C" + "\r" + "name.webp')": ["folder\\name.webp"],
        "background: url('folder" + "\\00005C" + "\f" + "name.webp')": ["folder\\name.webp"],
        "background: url('folder" + "\\00005C" + "\r\n" + "name.webp')": ["folder\\name.webp"],
        "background: url('folder" + "\\0000E9" + "\t" + "name.webp')": ["folderéname.webp"],
        "background: url('folder" + "\\0000E9" + "\n" + "name.webp')": ["folderéname.webp"],
        "background: url('folder" + "\\0000E9" + "\r" + "name.webp')": ["folderéname.webp"],
        "background: url('folder" + "\\0000E9" + "\f" + "name.webp')": ["folderéname.webp"],
        "background: url('folder" + "\\0000E9" + "\r\n" + "name.webp')": ["folderéname.webp"],
        "background: url('folder" + "\\01F600" + "\t" + "name.webp')": ["folder😀name.webp"],
        "background: url('folder" + "\\01F600" + "\n" + "name.webp')": ["folder😀name.webp"],
        "background: url('folder" + "\\01F600" + "\r" + "name.webp')": ["folder😀name.webp"],
        "background: url('folder" + "\\01F600" + "\f" + "name.webp')": ["folder😀name.webp"],
        "background: url('folder" + "\\01F600" + "\r\n" + "name.webp')": ["folder😀name.webp"],
        "background: url('folder" + "\\41\\42" + "name.webp')": ["folderABname.webp"],
        "background: url('folder" + "\\000041\\000042" + "name.webp')": ["folderABname.webp"],
        "background: url('folder" + "\\41\\000042" + "name.webp')": ["folderABname.webp"],
        "background: url('folder" + "\\000042\\41" + "name.webp')": ["folderBAname.webp"],
        "background: url('folder" + "\\2F\\2F" + "name.webp')": ["folder//name.webp"],
        "background: url('folder" + "\\20\\20" + "name.webp')": ["folder  name.webp"],
        "background: url('folder" + "\\2D\\2D" + "name.webp')": ["folder--name.webp"],
        "background: url('folder" + "\\2E\\2E" + "name.webp')": ["folder..name.webp"],
        "background: url('folder" + "\\3F\\23" + "name.webp')": ["folder?#name.webp"],
        "background: url('folder" + "\\5B\\5D" + "name.webp')": ["folder[]name.webp"],
        r"""background: url('folder\"name.webp')""": ["folder\"name.webp"],
        r"""background: url('folder\(name.webp')""": ["folder(name.webp"],
        r"""background: url('folder\?name.webp')""": ["folder?name.webp"],
        r"""background: url('assets/round/folder\)name.webp')""": ["assets/round/folder)name.webp"],
        r"""background: url('assets/list/folder\;name.webp')""": ["assets/list/folder;name.webp"],
        r"""background: url('assets/folder\#name.webp')""": ["assets/folder#name.webp"],
        r"""background: url('assets/folder\[name.webp')""": ["assets/folder[name.webp"],
        r"""background: url('assets/folder\]name.webp')""": ["assets/folder]name.webp"],
        r"""background: url('assets/folder\{name.webp')""": ["assets/folder{name.webp"],
        r"""background: url('assets/folder\}name.webp')""": ["assets/folder}name.webp"],
    }
    css_url_parser_check = {
        "test": "CSS url parser respects comments, strings, escapes, query strings and fragments",
        "passed": all(list(css_url_urls(source)) == expected for source, expected in css_url_cases.items()),
        "detail": {source: list(css_url_urls(source)) for source in css_url_cases},
    }

    css_escape_cases = {
        r"\20 ": " ",
        r"\2f ": "/",
        r"\)": ")",
        r"\0 ": "�",
        r"\110000 ": "�",
        r"\D800 ": "�",
        r"\0000412": "A2",
        r"\41 B": "A B",
        r"plain\41 name": "plainAname",
        "\\" + "\r\n": "",
        "\\" + "\n": "",
        "\\" + "\f": "",
        r'\9' + "\r\n" + 'name': "\tname",
        r'\2f' + "\r\n" + 'name': "/name",
        r'\41' + "\r\n" + 'name': "Aname",
    }
    css_escape_decoder_check = {
        "test": "shared CSS escape decoder handles hex, escaped delimiters, line continuations and invalid code points",
        "passed": all(decode_css_escapes(source) == expected for source, expected in css_escape_cases.items()),
        "detail": {source: decode_css_escapes(source) for source in css_escape_cases},
    }

    css_import_cases = {
        '@import "base.css";': ["base.css"],
        "@import url('layout.css') screen;": ["layout.css"],
        "@import url(../shared.css);": ["../shared.css"],
        '@import url("https://cdn.example.test/site.css");': ["https://cdn.example.test/site.css"],
        '@import url("data:text/css,body%7B%7D");': ["data:text/css,body%7B%7D"],
        '/* @import "ignored.css"; */\n@import "real.css";': ["real.css"],
        "content: \"@import 'fake.css';\"; @import \"real.css\";": ["real.css"],
        '@import /* between tokens */ "theme/*literal*/base.css";': ["theme/*literal*/base.css"],
        '@import url("assets\\20 base.css") screen;': ["assets base.css"],
        '@import "bad\\0path.css";': ["bad�path.css"],
        '@import "bad\\110000path.css";': ["bad�path.css"],
        r'@import "bad\D800path.css";': ["bad�path.css"],
        r'@import "file\0000412.css";': ["fileA2.css"],
        r'@import "max\10FFFF.css";': ["max\U0010ffff.css"],
        r'@import url("max\10FFFF.css");': ["max\U0010ffff.css"],
        r'@import url("bad\D800path.css");': ["bad�path.css"],
        r'@import "icon\41 name.css";': ["iconA name.css"],
        '@import "line\\\ncontinued.css";': ["linecontinued.css"],
        '@import "folder\\2f file.css";': ["folder/file.css"],
        '@import "folder\\2f' + "\f" + 'continued.css";': ["folder/continued.css"],
        '@import url("folder\\2f' + "\r" + 'continued.css");': ["folder/continued.css"],
        '@import "folder\\2f' + "\t" + 'continued.css";': ["folder/continued.css"],
        '@import url("folder\\2f' + "\n" + 'continued.css");': ["folder/continued.css"],
        '@import "escaped\\)name.css";': ["escaped)name.css"],
        '@import "line\\\r\ncontinued.css";': ["linecontinued.css"],
        '@import "line\\\fcontinued.css";': ["linecontinued.css"],
        '@import url("first.css"); background: url("later.css");': ["first.css"],
        '@import url("file)name.css"); @import "next.css";': ["file)name.css", "next.css"],
        '@import url("one.css"); @import url("two.css");': ["one.css", "two.css"],
        '@import url("assets\\20 base.css");': ["assets base.css"],
        '@import url("folder\\2f file.css");': ["folder/file.css"],
        '@import url("escaped\\)name.css");': ["escaped)name.css"],
        '@import url("quoted\\\"name.css");': ['quoted"name.css'],
        '@import "quoted\\\"name.css";': ['quoted"name.css'],
        '@import url("line\\\r\ncontinued.css");': ["linecontinued.css"],
        r"""@import 'quoted\'name.css';""": ["quoted'name.css"],
        r"""@import url('quoted\'name.css');""": ["quoted'name.css"],
        r'@import "folder\\name.css";': ["folder\\name.css"],
        r'@import url("folder\\name.css");': ["folder\\name.css"],
        r'@import url(folder\\name.css);': ["folder\\name.css"],
        '@import url("line\\\rcontinued.css");': ["linecontinued.css"],
        '@import url("line\\\ncontinued.css");': ["linecontinued.css"],
        '@import url(folder\\\ncontinued.css);': ["foldercontinued.css"],
        '@import url(folder\\\rcontinued.css);': ["foldercontinued.css"],
        '@import url(folder\\\r\ncontinued.css);': ["foldercontinued.css"],
        '@import url("line\\\fcontinued.css");': ["linecontinued.css"],
        '@import url( ; background: url("later.css");': [],
        '@imported "not-an-import.css"; @import "real.css";': ["real.css"],
        '@import\\41 "fake.css"; @import "real.css";': ["real.css"],
        r'content: foo\@import "fake.css"; @import "real.css"': ["real.css"],
        '@import "fake.css"; @import "real.css";': ["real.css"],
        '@import ed "fake.css"; @import "real.css";': ["real.css"],
        r'@import "folder\;part.css";': ["folder;part.css"],
        r'@import "folder\/part.css";': ["folder/part.css"],
        r'@import "folder\)part.css";': ["folder)part.css"],
        r'@import "folder\\part.css";': ["folder\\part.css"],
        r'@import "folder\20 part.css";': ["folder part.css"],
        r'@import "folder\41 part.css";': ["folderApart.css"],
        r'@import "folder\9 name.css";': ["folder\tname.css"],
        r'@import "folder\9' + "\r" + 'name.css";': ["folder\tname.css"],
        r'@import "folder\9' + "\n" + 'name.css";': ["folder\tname.css"],
        r'@import url("folder\9' + "\f" + 'name.css");': ["folder\tname.css"],
        r'@import url("folder\9' + "\r" + 'name.css");': ["folder\tname.css"],
        r'@import "folder\9' + "\r\n" + 'name.css";': ["folder\tname.css"],
        r'@import url("folder\9' + "\r\n" + 'name.css");': ["folder\tname.css"],
        r'@import "folder\000009' + "\r\n" + 'name.css";': ["folder\tname.css"],
        r'@import url("folder\000009' + "\r\n" + 'name.css");': ["folder\tname.css"],
        r'@import "folder\2F' + "\r\n" + 'name.css";': ["folder/name.css"],
        r'@import url("folder\2F' + "\r\n" + 'name.css");': ["folder/name.css"],
        r'@import "folder\20' + "\r\n" + 'name.css";': ["folder name.css"],
        r'@import url("folder\20' + "\r\n" + 'name.css");': ["folder name.css"],
        ' @import url(folder\\2F' + "\t" + 'name.css);': ["folder/name.css"],
        '@import url(folder\\2F' + "\n" + 'name.css);': ["folder/name.css"],
        '@import url(folder\\2F' + "\r" + 'name.css);': ["folder/name.css"],
        '@import url(folder\\2F' + "\f" + 'name.css);': ["folder/name.css"],
        "@import 'line\\" + "\r\n" + "continued.css';": ["linecontinued.css"],
        "@import 'line\\" + "\n" + "continued.css';": ["linecontinued.css"],
        "@import 'line\\" + "\r" + "continued.css';": ["linecontinued.css"],
        "@import 'line\\" + "\f" + "continued.css';": ["linecontinued.css"],
        "@import url('line\\" + "\r\n" + "continued.css');": ["linecontinued.css"],
        "@import url('line\\" + "\f" + "continued.css');": ["linecontinued.css"],
        "@import 'folder" + "\\2F" + "\t" + "name.css';": ["folder/name.css"],
        "@import 'folder" + "\\2F" + "\n" + "name.css';": ["folder/name.css"],
        "@import 'folder" + "\\2F" + "\r" + "name.css';": ["folder/name.css"],
        "@import 'folder" + "\\2F" + "\f" + "name.css';": ["folder/name.css"],
        "@import 'folder" + "\\2F" + "\r\n" + "name.css';": ["folder/name.css"],
        "@import 'folder" + "\\20" + "\t" + "name.css';": ["folder name.css"],
        "@import 'folder" + "\\20" + "\n" + "name.css';": ["folder name.css"],
        "@import 'folder" + "\\20" + "\r" + "name.css';": ["folder name.css"],
        "@import 'folder" + "\\20" + "\f" + "name.css';": ["folder name.css"],
        "@import 'folder" + "\\20" + "\r\n" + "name.css';": ["folder name.css"],
        "@import 'folder" + "\\00002F" + "\t" + "name.css';": ["folder/name.css"],
        "@import 'folder" + "\\00002F" + "\n" + "name.css';": ["folder/name.css"],
        "@import 'folder" + "\\00002F" + "\r" + "name.css';": ["folder/name.css"],
        "@import 'folder" + "\\00002F" + "\f" + "name.css';": ["folder/name.css"],
        "@import 'folder" + "\\00002F" + "\r\n" + "name.css';": ["folder/name.css"],
        "@import 'folder" + "\\000020" + "\t" + "name.css';": ["folder name.css"],
        "@import 'folder" + "\\000020" + "\n" + "name.css';": ["folder name.css"],
        "@import 'folder" + "\\000020" + "\r" + "name.css';": ["folder name.css"],
        "@import 'folder" + "\\000020" + "\f" + "name.css';": ["folder name.css"],
        "@import 'folder" + "\\000020" + "\r\n" + "name.css';": ["folder name.css"],
        "@import url('folder" + "\\00002F" + "\t" + "name.css');": ["folder/name.css"],
        "@import url('folder" + "\\00002F" + "\n" + "name.css');": ["folder/name.css"],
        "@import url('folder" + "\\00002F" + "\r" + "name.css');": ["folder/name.css"],
        "@import url('folder" + "\\00002F" + "\f" + "name.css');": ["folder/name.css"],
        "@import url('folder" + "\\00002F" + "\r\n" + "name.css');": ["folder/name.css"],
        "@import url('folder" + "\\000020" + "\t" + "name.css');": ["folder name.css"],
        "@import url('folder" + "\\000020" + "\n" + "name.css');": ["folder name.css"],
        "@import url('folder" + "\\000020" + "\r" + "name.css');": ["folder name.css"],
        "@import url('folder" + "\\000020" + "\f" + "name.css');": ["folder name.css"],
        "@import url('folder" + "\\000020" + "\r\n" + "name.css');": ["folder name.css"],
    }
    css_import_parser_check = {
        "test": "CSS import parser ignores strings and comments and decodes escaped paths",
        "passed": all(list(css_import_urls(source)) == expected for source, expected in css_import_cases.items()),
        "detail": {source: list(css_import_urls(source)) for source in css_import_cases},
    }
    css_import_check = {
        "test": "local CSS imports resolve inside the repository",
        "passed": not css_import_issues,
        "detail": {"stylesheetsAudited": len(list((ROOT / "theme").rglob("*.css"))), "issues": css_import_issues},
    }

    srcset_cases = {
        "img/a.webp 1x, img/b.webp 2x": ["img/a.webp", "img/b.webp"],
        "data:image/svg+xml,%3Csvg%3E 1x, img/b.webp 2x": ["data:image/svg+xml,%3Csvg%3E", "img/b.webp"],
        "data:text/plain,alpha,beta 1x, img/b.webp 2x": ["data:text/plain,alpha,beta", "img/b.webp"],
        "data:image/svg+xml,%3Csvg%3E, img/b.webp": ["data:image/svg+xml,%3Csvg%3E", "img/b.webp"],
        "img/a.webp, img/b.webp": ["img/a.webp", "img/b.webp"],
        "img/a.webp,, img/b.webp": ["img/a.webp", "img/b.webp"],
        ",,img/a.webp 1x,,, img/b.webp 2x,": ["img/a.webp", "img/b.webp"],
        ",,,": [],
        " \t\n, ,": [],
        "img/a name.webp 1x, img/b.webp 2x": ["img/a name.webp", "img/b.webp"],
        " img/a.webp 1x, img/b.webp 2x": [" img/a.webp", "img/b.webp"],
        "img/a\u2028name.webp 1x, img/b.webp 2x": ["img/a\u2028name.webp", "img/b.webp"],
        "img/a\u0085name.webp 1x, img/b.webp 2x": ["img/a\u0085name.webp", "img/b.webp"],
        "img/a\u2003name.webp 1x, img/b.webp 2x": ["img/a\u2003name.webp", "img/b.webp"],
        "img/a\u200bname.webp 1x, img/b.webp 2x": ["img/a\u200bname.webp", "img/b.webp"],
        "img/a\ufeffname.webp 1x, img/b.webp 2x": ["img/a\ufeffname.webp", "img/b.webp"],
        "img/a\vname.webp 1x, img/b.webp 2x": ["img/a\vname.webp", "img/b.webp"],
        "img/a\fname.webp 1x, img/b.webp 2x": ["img/a", "img/b.webp"],
        "img/a\tname.webp 1x, img/b.webp 2x": ["img/a", "img/b.webp"],
        "img/a\nname.webp 1x, img/b.webp 2x": ["img/a", "img/b.webp"],
        "img/a\rname.webp 1x, img/b.webp 2x": ["img/a", "img/b.webp"],
    }
    srcset_parser_check = {
        "test": "srcset parser preserves data URL commas and candidate boundaries",
        "passed": all(list(srcset_urls(source)) == expected for source, expected in srcset_cases.items()),
        "detail": {source: list(srcset_urls(source)) for source in srcset_cases},
    }

    local_asset_check = {
        "test": "local HTML media, poster, srcset and file links resolve inside the repository",
        "passed": not local_asset_issues and not css_asset_issues,
        "detail": {"pagesAudited": len(theme_pages), "issues": local_asset_issues, "cssIssues": css_asset_issues},
    }

    aria_reference_issues = []
    aria_reference_attributes = (
        "aria-controls", "aria-labelledby", "aria-describedby",
        "aria-owns", "aria-flowto", "aria-activedescendant",
    )
    for path in theme_pages:
        source = path.read_text(encoding="utf-8")
        page_parser = PageAuditParser()
        page_parser.feed(source)
        page_nodes = page_parser.nodes
        page_ids = [node["attrs"].get("id") for node in page_nodes if node["attrs"].get("id")]
        page_id_counts = {value: page_ids.count(value) for value in set(page_ids)}
        page_id_set = set(page_ids)
        missing_references = []
        ambiguous_references = []
        for node in page_nodes:
            for attribute in aria_reference_attributes:
                value = node["attrs"].get(attribute)
                if value is None:
                    continue
                tokens = value.split()
                missing = [token for token in tokens if token not in page_id_set]
                ambiguous = [token for token in tokens if page_id_counts.get(token, 0) > 1]
                if missing:
                    missing_references.append({"attribute": attribute, "value": value, "missing": missing})
                if ambiguous:
                    ambiguous_references.append({"attribute": attribute, "value": value, "duplicateTargets": ambiguous})
        if missing_references or ambiguous_references:
            aria_reference_issues.append({
                "page": str(path.relative_to(ROOT)),
                "missingReferences": missing_references,
                "ambiguousReferences": ambiguous_references,
            })
    aria_reference_check = {
        "test": "ARIA ID references resolve to one unique target across theme pages",
        "passed": not aria_reference_issues,
        "detail": {"pagesAudited": len(theme_pages), "issues": aria_reference_issues},
    }

    disclosure_state_issues = []
    for path in theme_pages:
        source = path.read_text(encoding="utf-8")
        page_parser = PageAuditParser()
        page_parser.feed(source)
        page_nodes = page_parser.nodes
        page_ids = [node["attrs"].get("id") for node in page_nodes if node["attrs"].get("id")]
        id_counts = {value: page_ids.count(value) for value in set(page_ids)}
        id_lookup = {
            node["attrs"].get("id"): node
            for node in page_nodes
            if node["attrs"].get("id") and id_counts.get(node["attrs"].get("id")) == 1
        }
        issues = []
        for node in page_nodes:
            attrs = node["attrs"]
            kind = (
                ("menu", "data-ui-menu-toggle", "data-ui-menu-panel")
                if "data-ui-menu-toggle" in attrs
                else (
                    ("disclosure", "data-ui-disclosure", "data-ui-disclosure-panel")
                    if "data-ui-disclosure" in attrs else None
                )
            )
            if not kind:
                continue
            name, hook, panel_hook = kind
            control_id = attrs.get("id") or "(missing id)"
            expanded = attrs.get("aria-expanded")
            target_id = attrs.get("aria-controls", "").strip()
            target = id_lookup.get(target_id)
            expected = "true" if expanded == "true" else "false"
            if node["tag"] != "button":
                issues.append({"control": control_id, "issue": "toggle must be a button"})
            if expanded not in ("true", "false"):
                issues.append({"control": control_id, "issue": "aria-expanded must be true or false"})
            if not target or panel_hook not in target["attrs"]:
                issues.append({"control": control_id, "issue": "aria-controls must resolve to one matching panel"})
                continue
            if name == "disclosure":
                hidden = "hidden" in target["attrs"]
                if hidden == (expected == "true"):
                    issues.append({"control": control_id, "issue": "hidden state conflicts with aria-expanded"})
            else:
                panel_open = target["attrs"].get("data-ui-open")
                if panel_open is not None and panel_open != expected:
                    issues.append({"control": control_id, "issue": "data-ui-open conflicts with aria-expanded"})
        if issues:
            disclosure_state_issues.append({"page": str(path.relative_to(ROOT)), "issues": issues})
    disclosure_state_check = {
        "test": "menu and disclosure controls expose consistent initial expanded states",
        "passed": not disclosure_state_issues,
        "detail": {"pagesAudited": len(theme_pages), "issues": disclosure_state_issues},
    }

    return [
        {
            "test": "global heading typography uses language-aware font tokens",
            "passed": bool(heading_base)
                and re.search(r"font-family:\s*var\(--font-family-ltr-heading\)", heading_base) is not None
                and re.search(r'html\[dir="rtl"\][^{]*\{[^}]*font-family:\s*var\(--font-family-rtl-heading\)', css) is not None
                and re.search(r"font-weight:\s*700", heading_base) is not None
                and re.search(r"line-height:\s*1\.5", heading_base) is not None
                and all(re.search(pattern, css) for pattern in (
                    r"h1\s*\{[^}]*font-size:\s*var\(--font-size-heading-1\)",
                    r"h2\s*\{[^}]*font-size:\s*var\(--font-size-heading-2\)",
                    r"h3\s*\{[^}]*font-size:\s*var\(--font-size-heading-3\)",
                    r"h4\s*\{[^}]*font-size:\s*var\(--font-size-heading-4\)",
                )),
            "detail": {"baselineFound": bool(heading_base)},
        },
        {
            "test": "shared CSS and JS comments stay short and English",
            "passed": all(len(comment) <= 100 and not re.search(r"[آ-ی]", comment) for comment in comments),
            "detail": {
                "count": len(comments),
                "long": [comment for comment in comments if len(comment) > 100],
                "nonEnglish": [comment for comment in comments if re.search(r"[آ-ی]", comment)],
            },
        },
        {
            "test": "shared CSS class selectors use neutral names",
            "passed": not any(("-" in token or "_" in token) and not re.fullmatch(r"(?:img|map|card|hero|split)-style[0-9]+|surface-(?:page|default|subtle|brand|accent|inverse)|back-(?:page|white|soft|brand|accent|dark)|box-(?:soft|brand|accent|dark)|anim_visible|anim_on|anim_up|anim_left|anim_right|anim_fade|start_animation|animate_when_almost_visible|bottom-t-top|top-t-bottom|left-t-right|right-t-left|fade-in|site-header", token) for token in class_tokens),
            "detail": [token for token in class_tokens if ("-" in token or "_" in token) and not re.fullmatch(r"(?:img|map|card|hero|split)-style[0-9]+|surface-(?:page|default|subtle|brand|accent|inverse)|back-(?:page|white|soft|brand|accent|dark)|box-(?:soft|brand|accent|dark)|anim_visible|anim_on|anim_up|anim_left|anim_right|anim_fade|start_animation|animate_when_almost_visible|bottom-t-top|top-t-bottom|left-t-right|right-t-left|fade-in", token)],
        },
        {
            "test": "new page class tokens use neutral names except documented style presets",
            "passed": not any(("-" in token or "_" in token) and not re.fullmatch(r"(?:img|map|card|hero|split)-style[0-9]+|surface-(?:page|default|subtle|brand|accent|inverse)|back-(?:page|white|soft|brand|accent|dark)|box-(?:soft|brand|accent|dark)|anim_visible|anim_on|anim_up|anim_left|anim_right|anim_fade|start_animation|animate_when_almost_visible|bottom-t-top|top-t-bottom|left-t-right|right-t-left|fade-in", token) for token in page_classes),
            "detail": [token for token in page_classes if ("-" in token or "_" in token) and not re.fullmatch(r"(?:img|map|card|hero|split)-style[0-9]+|surface-(?:page|default|subtle|brand|accent|inverse)|back-(?:page|white|soft|brand|accent|dark)|box-(?:soft|brand|accent|dark)|anim_visible|anim_on|anim_up|anim_left|anim_right|anim_fade|start_animation|animate_when_almost_visible|bottom-t-top|top-t-bottom|left-t-right|right-t-left|fade-in", token)],
        },
        {
            "test": "shared browser fixtures use neutral class names",
            "passed": not any("-" in token or "_" in token for token in fixture_classes),
            "detail": [token for token in fixture_classes if "-" in token or "_" in token],
        },
        {
            "test": "shared JavaScript avoids presentation-class APIs",
            "passed": 'querySelectorAll(".reveal")' in js and 'classList.add("visible")' in js and 'root.setAttribute("data-reveal-ready", "true")' in js and not re.search(r"\bclassName\b", js)
                and not re.search(r"""(?:querySelector|closest)\(\s*["'][^"']*\.[A-Za-z_]""", js),
            "detail": {
                "classList": len(re.findall(r"\bclassList\b", js)),
                "className": len(re.findall(r"\bclassName\b", js)),
                "hooks": hooks,
            },
        },
        {
            "test": "container max width is defined directly on its class",
            "passed": container_width_is_class_local and not re.search(r"\bvar\s*\(|(?:^|\n)\s*:root\s*\{", css),
            "detail": {"classLocalWidth": container_width_is_class_local},
        },
        {
            "test": "shared CSS font assets exist locally and use swap",
            "passed": bool(font_urls) and not missing_fonts and not remote_fonts
                and len(font_face_blocks) > 0
                and all(re.search(r"font-display:\s*swap", block, re.IGNORECASE) for block in font_face_blocks),
            "detail": {
                "fontAssets": len(font_urls),
                "missing": missing_fonts,
                "remote": remote_fonts,
                "fontFaces": len(font_face_blocks),
                "withoutSwap": sum(
                    re.search(r"font-display:\s*swap", block, re.IGNORECASE) is None
                    for block in font_face_blocks
                ),
            },
        },
        {
            "test": "shared reveal animation is progressive and triggers once on viewport entry",
            "passed": ".reveal {" in css
                and "html[data-reveal-ready] .reveal:not(.visible)" in css
                and ".reveal.visible" in css
                and 'querySelectorAll(".reveal")' in js
                and 'entry.target.classList.add("visible")' in js
                and "observer.unobserve(entry.target)" in js
                and 'root.setAttribute("data-reveal-ready", "true")' in js
                and "prefers-reduced-motion: reduce" in js
                and all(
                    (lambda page_source: "reveal" in page_source
                        and "anim_visible" not in page_source
                    )((ROOT / "theme" / page).read_text(encoding="utf-8"))
                    for page in ("1-new.html", "2-new.html", "3-new.html", "50.html")
                if (ROOT / "theme" / page).is_file()
                ),
            "detail": {"viewportObserver": "IntersectionObserver" in js, "oneShotReveal": "observer.unobserve(entry.target)" in js},
        },
                {
            "test": "page components do not depend on body or main selectors",
            "passed": ".theme " not in css
                and not any(line.lstrip().startswith("main ") for line in css.splitlines())
                and bool(re.search(r"(?m)^body\s*\{[^{}]*background:\s*#(?:fff|ffffff)\s*;", css, re.I))
                and not re.search(r"\bvar\s*\(|(?:^|\n)\s*:root\s*\{", css)
                and all(f".box-{name}" in css for name in ("soft", "brand", "accent", "dark"))
                and all("back-white" not in (ROOT / "theme" / page).read_text(encoding="utf-8")
                    for page in ("1-new.html", "2-new.html", "3-new.html", "50.html")
                    if (ROOT / "theme" / page).is_file()),
            "detail": {"bodyIndependent": ".theme " not in css, "boundedPanels": all(f".box-{name}" in css for name in ("soft", "brand", "accent", "dark"))},
        },
        {
            "test": "header, navigation and footer components have explicit identifiers",
            "passed": "<!-- component: header | style: overlay -->" in html
                and '<header class="header overlay">' in html
                and "<!-- component: primary-nav -->" in html
                and "<!-- component: site-footer | style: standard -->" in html
                and '<footer class="footer">' in html,
            "detail": {
                "header": "<!-- component: header | style: overlay -->" in html,
                "navigation": "<!-- component: primary-nav -->" in html,
                "footer": "<!-- component: site-footer | style: standard -->" in html,
            },
        },
        {
            "test": "primary navigation has an accessible responsive menu control",
            "passed": '<button class="button outline menutoggle" type="button" data-ui-menu-toggle aria-controls="primary-nav" aria-expanded="false">فهرست</button>' in html
                and '<nav class="nav" id="primary-nav" data-ui-menu-panel aria-label="ناوبری اصلی">' in html
                and '.nav[data-ui-open="true"] { display: flex; }' in css
                and '.menutoggle { display: inline-flex; }' in css
                and 'aria-controls="primary-nav"' in html,
            "detail": {
                "menuButton": "data-ui-menu-toggle",
                "panel": "primary-nav",
                "mobileOpenState": '.nav[data-ui-open="true"] { display: flex; }' in css,
            },
        },
        {
            "test": "tablet navigation restores the desktop layout above the menu breakpoint",
            "passed": "@media (min-width: 768px) and (max-width: 850px)" in css
                and ".menutoggle { display: none; }" in css
                and ".nav {\n    position: static;\n    display: flex;" in css,
            "detail": {
                "tabletRange": "768px–850px",
                "menuButtonHidden": "@media (min-width: 768px) and (max-width: 850px)" in css
                    and ".menutoggle { display: none; }" in css,
                "navVisible": ".nav {\n    position: static;\n    display: flex;" in css,
            },
        },
        {
            "test": "footer navigation remains visible and wraps on narrow screens",
            "passed": '<nav class="footernav" aria-label="ناوبری پایین صفحه">' in html
                and ".footernav { display: flex; flex-wrap: wrap;" in css
                and ".footernav { gap: 10px 16px;" in css,
            "detail": {
                "footerNavClass": "footernav",
                "mobileWrap": "flex-wrap" in css,
            },
        },
        {
            "test": "header brand stays eager and footer brand is deferred",
            "passed": '<img src="img/logo.webp" alt="">' in header_html
                and '<img src="img/logo.webp" alt="" loading="lazy">' in footer_html,
            "detail": {
                "headerBrandEager": '<img src="img/logo.webp" alt="">' in header_html,
                "footerBrandLazy": '<img src="img/logo.webp" alt="" loading="lazy">' in footer_html,
            },
        },
        {
            "test": "legacy factory classes and selectors are absent from theme pages and styles",
            "passed": not legacy_factory_classes and not legacy_factory_selectors,
            "detail": {
                "classes": legacy_factory_classes,
                "selectors": legacy_factory_selectors,
            },
        },
        {
            "test": "splitbox uses a generic type and an explicit layout preset",
            "passed": '<!-- section: splitbox | style: split-style1 | layout: lead-cardgrid -->' in html
                and bool(re.search(r'<section class="section splitbox split-style1 [^"]+" id="story"', html))
                and bool(re.search(r'<div class="splitboxlead(?:\s|")', html))
                and ".splitbox.split-style1 > .container.grid" in css
                and ".splitboxlead h2" in css
                and ".intro" not in css
                and 'class="section intro"' not in html,
            "detail": {
                "type": "splitbox",
                "preset": "split-style1",
                "lead": bool(re.search(r'<div class="splitboxlead(?:\s|")', html)),
                "legacyIntroSelectors": ".intro" in css,
            },
        },
        {
            "test": "hero uses a reusable type with an explicit visual preset",
            "passed": re.search(r'<section\b(?=[^>]*\bclass="[^"]*\bhero\b[^"]*\bhero-style1\b[^"]*\bheader1\b[^"]*")', html) is not None
                and "<!-- component: header1 | type: hero | style: hero-style1 -->" in html
                and ".hero.hero-style1::after" in css
                and ".hero::after" not in css,
            "detail": {
                "heroInstances": len(re.findall(r'<section\b(?=[^>]*\bclass="[^"]*\bhero-style1\b[^"]*\bheader1\b[^"]*")', html)),
                "presetRule": ".hero.hero-style1::after" in css,
            },
        },
        {
            "test": "feature cards use a reusable cardgrid component and named preset",
            "passed": 'class="cardgrid card-style1"' in html
                and len(re.findall(r'<article\b(?=[^>]*\bclass="card(?:\s|"))[^>]*>', html)) == 3
                and ".cardgrid {" in css
                and ".cardgrid.card-style1" in css
                and ".intro .grid.cards" not in css,
            "detail": {
                "cardgridInstances": html.count('class="cardgrid card-style1"'),
                "cardItems": len(re.findall(r'<article\b(?=[^>]*\bclass="card(?:\s|"))[^>]*>', html)),
                "genericGridRule": ".cardgrid {" in css,
            },
        },
        {
            "test": "new page uses a reusable imagebox type with presentation-only variants",
            "passed": len(re.findall(r'class="(?=[^"]*imagebox)(?=[^"]*img-style[1-3])[^"]*"', html)) == 3
                and all(f'id="imagebox-0{index}"' in html for index in (1, 2, 3))
                and re.search(r'class="imagebox(?:media|content)[^"]*\breveal\b', html)
                and not re.search(r"class=['\"][^'\"]*\b(?:about|factory|production|gallery)\b", html),
            "detail": {
                "imageboxCount": len(re.findall(r'class="(?=[^"]*imagebox)(?=[^"]*img-style[1-3])[^"]*"', html)),
                "stylePresets": re.findall(r'class="(?=[^"]*imagebox)[^"]*(img-style[1-3])[^"]*"', html),
                "legacySubjectClasses": re.findall(r"class=['\"][^'\"]*\b(?:about|factory|production|gallery)\b", html),
            },
        },
        {
            "test": "imagebox section styles are removed from legacy subject selectors",
            "passed": not any(re.search(pattern, css) for pattern in (
                r"\.about\b", r"\.factory\b", r"\.production\b", r"\.gallery\b"
            )) and all(selector in css for selector in (
                ".imagebox {", ".imageboxmedia {", ".imageboxcontent {", ".imageboxspecs {"
            )),
            "detail": {
                "legacySelectors": [
                    selector for selector in (".about", ".factory", ".production", ".gallery")
                    if re.search(re.escape(selector) + r"\b", css)
                ],
                "imageboxRules": sum(css.count(selector) for selector in (
                    ".imagebox", ".imageboxmedia", ".imageboxcontent", ".imageboxspecs"
                )),
            },
        },
        {
            "test": "map section uses a reusable mapbox type and style preset",
            "passed": bool(re.search(r'<section\b(?=[^>]*\bclass="[^"]*\bmapbox\b[^"]*\bmap-style1\b[^"]*")', html))
                and 'id="mapbox-01"' in html
                and bool(re.search(r'<div\b(?=[^>]*\bclass="mapboxmap(?:\s|"))', html))
                and 'class="mapboxtags"' in html
                and html.count('class="mapboxtags"') == 1
                and not re.search(r'class=["\'][^"\']*\bexport\b', html)
                and not re.search(r'<[^>]+\sstyle=', html)
                and all(f'.mappin[data-country="{country}"]' in css for country in ("turkey", "iraq", "georgia", "armenia", "turkmenistan", "afghanistan", "russia")),
            "detail": {
                "mapbox": len(re.findall(r'class="[^"]*\bmapbox\b[^"]*\bmap-style1\b[^"]*"', html)),
                "markers": html.count('class="mappin"'),
                "countryFlags": html.count('class="mapboxtags"'),
                "legacyExportClass": bool(re.search(r'class=["\'][^"\']*\bexport\b', html)),
            },
        },
        {
            "test": "mapbox and imagebox use generic CSS component selectors",
            "passed": all(selector in css for selector in (
                ".mapbox {", ".mapbox.map-style1", ".mapboxmap {", ".mappin {", ".imagebox.img-style1",
                ".imagebox.img-style2", ".imagebox.img-style3"
            )) and not re.search(r"\.export\b|\.map \.pin|\.map \.dot|\.map \.label", css),
            "detail": {
                "mapboxRules": css.count(".mapbox"),
                "imageboxPresets": [style for style in ("img-style1", "img-style2", "img-style3") if f".imagebox.{style}" in css],
            },
        },
        {
            "test": "imagebox remains presentation-only and does not add page-specific JavaScript",
            "passed": "imagebox" not in js and not re.search(r"\b(?:about|factory|production|gallery)\b", js),
            "detail": {"imageboxHooks": re.findall(r"data-ui-[a-z0-9-]*imagebox[a-z0-9-]*", js)},
        },
        {
            "test": "shared JavaScript uses stable data-ui hooks",
            "passed": bool(hooks) and all(hook.startswith("data-ui-") for hook in hooks),
            "detail": hooks,
        },
        {
            "test": "shared JavaScript avoids unsafe HTML and dynamic code sinks",
            "passed": not any(re.search(pattern, js) for pattern in (
                r"\binnerHTML\b",
                r"\bouterHTML\b",
                r"\bdocument\.write\s*\(",
                r"\beval\s*\(",
                r"\bnew\s+Function\s*\(",
            )),
            "detail": {
                "innerHTML": len(re.findall(r"\binnerHTML\b", js)),
                "outerHTML": len(re.findall(r"\bouterHTML\b", js)),
                "documentWrite": len(re.findall(r"\bdocument\.write\s*\(", js)),
                "eval": len(re.findall(r"\beval\s*\(", js)),
                "functionConstructor": len(re.findall(r"\bnew\s+Function\s*\(", js)),
            },
        },
        {
            "test": "browser fixture avoids legacy BEM class selectors",
            "passed": "[class*=" not in fixture_js and "__" not in fixture_js,
            "detail": {
                "classAttributeSelectors": fixture_js.count("[class*="),
                "bemSeparators": fixture_js.count("__"),
            },
        },
    ] + page_checks + [all_page_navigation_check, cross_page_navigation_check, srcset_parser_check, css_url_parser_check, css_escape_decoder_check, css_import_parser_check, css_import_check, local_asset_check, aria_reference_check, disclosure_state_check]


class QuietHandler(SimpleHTTPRequestHandler):
    def do_GET(self) -> None:
        if self.path == "/favicon.ico":
            self.send_response(204)
            self.end_headers()
            return
        super().do_GET()

    def log_message(self, _format: str, *_args: object) -> None:
        pass


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--browser",
        choices=("auto", "chrome", "chromium"),
        default="auto",
        help="Browser choice; auto tries installed Chrome, then Playwright Chromium.",
    )
    parser.add_argument(
        "--widths",
        default=",".join(map(str, VIEWPORTS)),
        help="Comma-separated CSS viewport widths to test.",
    )
    args = parser.parse_args()

    try:
        widths = tuple(dict.fromkeys(int(value.strip()) for value in args.widths.split(",") if value.strip()))
        if not widths or any(width < 240 or width > 7680 for width in widths):
            raise ValueError("Viewport widths must be between 240 and 7680 CSS pixels.")
    except ValueError as exc:
        parser.error(str(exc))

    try:
        from playwright.sync_api import sync_playwright
    except ImportError:
        print(
            "Playwright Python package is missing. Install it in this environment; "
            "this runner intentionally does not install dependencies.",
            file=sys.stderr,
        )
        return 2

    handler = partial(QuietHandler, directory=str(ROOT))
    server = ThreadingHTTPServer(("127.0.0.1", 0), handler)
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    base_url = f"http://127.0.0.1:{server.server_port}"

    browser = None
    launch_errors: list[str] = []
    console_errors: list[str] = []
    page_errors: list[str] = []
    results: list[dict[str, object]] = []

    try:
        with sync_playwright() as playwright:
            engines = []
            if args.browser in ("auto", "chrome"):
                engines.append(("Chrome", {"channel": "chrome"}))
            if args.browser in ("auto", "chromium"):
                engines.append(("Playwright Chromium", {}))

            for label, options in engines:
                try:
                    browser = playwright.chromium.launch(headless=True, **options)
                    print(f"Browser: {label}")
                    break
                except Exception as exc:  # Browser availability differs by machine.
                    launch_errors.append(f"{label}: {exc}")

            if browser is None:
                print("Could not launch a browser:\n" + "\n".join(launch_errors), file=sys.stderr)
                print(
                    "On Windows with Chrome installed, retry with --browser chrome. "
                    "Otherwise install the Playwright Chromium browser in this environment.",
                    file=sys.stderr,
                )
                return 2

            page = browser.new_page(viewport={"width": widths[0], "height": 900}, device_scale_factor=1)
            page.on("pageerror", lambda error: page_errors.append(str(error)))
            page.add_init_script("""(() => {
                window.__uiPerfMetrics = { lcp: 0, cls: 0 };
                try {
                    new PerformanceObserver((list) => {
                        for (const entry of list.getEntries()) {
                            window.__uiPerfMetrics.lcp = Math.max(
                                window.__uiPerfMetrics.lcp,
                                entry.renderTime || entry.loadTime || entry.startTime || 0
                            );
                        }
                    }).observe({ type: "largest-contentful-paint", buffered: true });
                } catch (_) {}
                try {
                    new PerformanceObserver((list) => {
                        for (const entry of list.getEntries()) {
                            if (!entry.hadRecentInput) window.__uiPerfMetrics.cls += entry.value;
                        }
                    }).observe({ type: "layout-shift", buffered: true });
                } catch (_) {}
            })()""")
            page.on(
                "console",
                lambda message: console_errors.append(message.text) if message.type == "error" else None,
            )
            request_urls: list[str] = []
            failed_responses: list[str] = []
            page.on("request", lambda request: request_urls.append(request.url))
            page.on(
                "response",
                lambda response: failed_responses.append(
                    f"{response.status} {response.url}"
                ) if response.status >= 400 else None,
            )

            response = page.goto(base_url + FIXTURE, wait_until="load", timeout=30000)
            if response is None or not response.ok:
                print(f"Fixture request failed: HTTP {response.status if response else 'no response'}", file=sys.stderr)
                return 1

            page.wait_for_function(
                """() => {
                    const node = document.getElementById('test-summary');
                    return node &&
                        node.getAttribute('data-test-complete') === 'true' &&
                        ['passed', 'failed', 'error'].includes(node.getAttribute('data-test-status'));
                }""",
                timeout=30000,
            )

            for width in widths:
                page.set_viewport_size({"width": width, "height": 900})
                page.wait_for_function(
                    "(width) => document.getElementById('test-summary')?.getAttribute('data-viewport-width') === String(width)",
                    arg=width,
                    timeout=10000,
                )
                result = page.evaluate(
                    """() => {
                        const summary = document.getElementById('test-summary');
                        const failures = [...document.querySelectorAll('#test-results [data-test-status="failed"]')]
                            .map(node => node.textContent.trim());
                        return {
                            status: summary?.getAttribute('data-test-status') || 'missing',
                            responsiveStatus: summary?.getAttribute('data-responsive-status') || 'missing',
                            viewport: summary?.getAttribute('data-viewport-width') || 'missing',
                            responsivePassed: summary?.getAttribute('data-responsive-passed') || '0',
                            responsiveFailed: summary?.getAttribute('data-responsive-failed') || '0',
                            responsiveFailures: summary?.getAttribute('data-responsive-failures') || '',
                            reusableUiGridDetail: summary?.getAttribute('data-reusable-ui-grid-detail') || '',
                            overflow: summary?.getAttribute('data-overflow') || 'unknown',
                            summary: summary?.textContent.trim() || '',
                            failures
                        };
                    }"""
                )
                results.append(result)

            # Exercise the UI with real browser input, not only synthetic fixture events.
            interaction_results: list[dict[str, object]] = []
            response = page.goto(base_url + FIXTURE, wait_until="load", timeout=30000)
            page.wait_for_function(
                "() => document.getElementById('test-summary')?.getAttribute('data-test-complete') === 'true'",
                timeout=30000,
            )
            page.set_viewport_size({"width": 390, "height": 900})

            disclosure_outer = page.locator("#disclosure-toggle")
            disclosure_inner = page.locator("#nested-disclosure-toggle")
            outer_panel = page.locator("#disclosure-panel")
            inner_panel = page.locator("#nested-disclosure-panel")
            disclosure_real = {"opensBothLevels": False, "escapeClosesInnerFirst": False, "escapeClosesOuterSecond": False}
            disclosure_outer.click()
            disclosure_inner.click()
            page.wait_for_function("""() => {
                const outer = document.getElementById("disclosure-toggle");
                const inner = document.getElementById("nested-disclosure-toggle");
                return outer?.getAttribute("aria-expanded") === "true"
                    && inner?.getAttribute("aria-expanded") === "true"
                    && !document.getElementById("disclosure-panel")?.hidden
                    && !document.getElementById("nested-disclosure-panel")?.hidden;
            }""", timeout=3000)
            disclosure_real["opensBothLevels"] = page.evaluate("""() => {
                const outer = document.getElementById("disclosure-toggle");
                const inner = document.getElementById("nested-disclosure-toggle");
                return outer?.getAttribute("aria-expanded") === "true"
                    && inner?.getAttribute("aria-expanded") === "true"
                    && !document.getElementById("disclosure-panel")?.hidden
                    && !document.getElementById("nested-disclosure-panel")?.hidden;
            }""")
            disclosure_inner.focus()
            page.keyboard.press("Escape")
            page.wait_for_function("""() => document.getElementById("nested-disclosure-toggle")
                ?.getAttribute("aria-expanded") === "false" """, timeout=3000)
            disclosure_real["escapeClosesInnerFirst"] = page.evaluate("""() => {
                const outer = document.getElementById("disclosure-toggle");
                const inner = document.getElementById("nested-disclosure-toggle");
                return outer?.getAttribute("aria-expanded") === "true"
                    && inner?.getAttribute("aria-expanded") === "false"
                    && !document.getElementById("disclosure-panel")?.hidden
                    && document.getElementById("nested-disclosure-panel")?.hidden
                    && document.activeElement === inner;
            }""")
            page.keyboard.press("Escape")
            page.wait_for_function("""() => document.getElementById("disclosure-toggle")
                ?.getAttribute("aria-expanded") === "false" """, timeout=3000)
            disclosure_real["escapeClosesOuterSecond"] = page.evaluate("""() => {
                const outer = document.getElementById("disclosure-toggle");
                const inner = document.getElementById("nested-disclosure-toggle");
                return outer?.getAttribute("aria-expanded") === "false"
                    && inner?.getAttribute("aria-expanded") === "false"
                    && document.getElementById("disclosure-panel")?.hidden
                    && document.getElementById("nested-disclosure-panel")?.hidden
                    && document.activeElement === outer;
            }""")
            for key, description in (
                ("opensBothLevels", "nested disclosures open with synchronized ARIA and hidden states"),
                ("escapeClosesInnerFirst", "Escape closes the innermost disclosure and restores focus"),
                ("escapeClosesOuterSecond", "second Escape closes the outer disclosure and restores focus"),
            ):
                interaction_results.append({"test": description, "passed": bool(disclosure_real[key])})
            interaction_results.append({"test": "nested disclosure interaction report", "passed": all(disclosure_real.values()), "detail": disclosure_real})

            disclosure_outer.click()
            disclosure_inner.click()
            page.locator("#form-name").click()
            page.wait_for_function("""() => {
                const outer = document.getElementById("disclosure-toggle");
                const inner = document.getElementById("nested-disclosure-toggle");
                return outer?.getAttribute("aria-expanded") === "false"
                    && inner?.getAttribute("aria-expanded") === "false"
                    && document.getElementById("disclosure-panel")?.hidden
                    && document.getElementById("nested-disclosure-panel")?.hidden;
            }""", timeout=3000)
            disclosure_real["outsideClickClosesBoth"] = page.evaluate("""() => {
                const outer = document.getElementById("disclosure-toggle");
                const inner = document.getElementById("nested-disclosure-toggle");
                return outer?.getAttribute("aria-expanded") === "false"
                    && inner?.getAttribute("aria-expanded") === "false"
                    && document.getElementById("disclosure-panel")?.hidden
                    && document.getElementById("nested-disclosure-panel")?.hidden
                    && document.activeElement === document.getElementById("form-name");
            }""")
            menu_parent = page.locator("#menu-one-toggle")
            menu_child = page.locator("#menu-child-toggle")
            menu_parent.click()
            menu_child.click()
            page.locator("#form-name").click()
            page.wait_for_function("""() => {
                const parent = document.getElementById("menu-one-toggle");
                const child = document.getElementById("menu-child-toggle");
                return parent?.getAttribute("aria-expanded") === "false"
                    && child?.getAttribute("aria-expanded") === "false"
                    && document.getElementById("menu-one")?.getAttribute("data-ui-open") === "false"
                    && document.getElementById("menu-child-panel")?.getAttribute("data-ui-open") === "false";
            }""", timeout=3000)
            disclosure_real["outsideClickClosesNestedMenus"] = page.evaluate("""() => {
                const parent = document.getElementById("menu-one-toggle");
                const child = document.getElementById("menu-child-toggle");
                return parent?.getAttribute("aria-expanded") === "false"
                    && child?.getAttribute("aria-expanded") === "false"
                    && document.getElementById("menu-one")?.getAttribute("data-ui-open") === "false"
                    && document.getElementById("menu-child-panel")?.getAttribute("data-ui-open") === "false"
                    && document.activeElement === document.getElementById("form-name");
            }""")
            for key, description in (
                ("outsideClickClosesBoth", "outside click closes nested disclosures without stealing focus"),
                ("outsideClickClosesNestedMenus", "outside click closes parent and child menus without stealing focus"),
            ):
                interaction_results.append({"test": description, "passed": bool(disclosure_real[key])})
            interaction_results.append({"test": "outside interaction state report", "passed": disclosure_real["outsideClickClosesBoth"] and disclosure_real["outsideClickClosesNestedMenus"], "detail": disclosure_real})

            disclosure_outer.click()
            disclosure_inner.click()
            page.locator("#nested-disclosure-inner").focus()
            page.keyboard.press("Shift+Tab")
            disclosure_real["shiftTabReturnsToNestedToggle"] = page.evaluate("""() => {
                const inner = document.getElementById("nested-disclosure-toggle");
                return document.activeElement === inner
                    && inner?.getAttribute("aria-expanded") === "true"
                    && !document.getElementById("nested-disclosure-panel")?.hidden
                    && document.getElementById("disclosure-toggle")?.getAttribute("aria-expanded") === "true";
            }""")
            page.keyboard.press("Tab")
            disclosure_real["tabMovesIntoNestedPanel"] = page.evaluate("""() => {
                return document.activeElement === document.getElementById("nested-disclosure-inner")
                    && document.getElementById("nested-disclosure-toggle")?.getAttribute("aria-expanded") === "true"
                    && !document.getElementById("nested-disclosure-panel")?.hidden;
            }""")
            for key, description in (
                ("shiftTabReturnsToNestedToggle", "Shift+Tab returns from nested disclosure content to its toggle"),
                ("tabMovesIntoNestedPanel", "Tab re-enters nested disclosure content without collapsing it"),
            ):
                interaction_results.append({"test": description, "passed": bool(disclosure_real[key])})

            menu_parent.click()
            menu_child.click()
            page.locator("#menu-child-link").focus()
            page.keyboard.press("Shift+Tab")
            disclosure_real["shiftTabReturnsToChildMenuToggle"] = page.evaluate("""() => {
                const parent = document.getElementById("menu-one-toggle");
                const child = document.getElementById("menu-child-toggle");
                return document.activeElement === child
                    && parent?.getAttribute("aria-expanded") === "true"
                    && child?.getAttribute("aria-expanded") === "true"
                    && document.getElementById("menu-one")?.getAttribute("data-ui-open") === "true"
                    && document.getElementById("menu-child-panel")?.getAttribute("data-ui-open") === "true";
            }""")
            page.keyboard.press("Tab")
            disclosure_real["tabReturnsToChildMenuLink"] = page.evaluate("""() => {
                const parent = document.getElementById("menu-one-toggle");
                const child = document.getElementById("menu-child-toggle");
                return document.activeElement === document.getElementById("menu-child-link")
                    && parent?.getAttribute("aria-expanded") === "true"
                    && child?.getAttribute("aria-expanded") === "true";
            }""")
            page.keyboard.press("Tab")
            page.wait_for_function("""() => document.getElementById("menu-one-toggle")
                ?.getAttribute("aria-expanded") === "false" """, timeout=3000)
            disclosure_real["tabLeavingMenusClosesBoth"] = page.evaluate("""() => {
                const parent = document.getElementById("menu-one-toggle");
                const child = document.getElementById("menu-child-toggle");
                return parent?.getAttribute("aria-expanded") === "false"
                    && child?.getAttribute("aria-expanded") === "false"
                    && document.getElementById("menu-one")?.getAttribute("data-ui-open") === "false"
                    && document.getElementById("menu-child-panel")?.getAttribute("data-ui-open") === "false"
                    && !document.getElementById("menu-one")?.contains(document.activeElement);
            }""")
            for key, description in (
                ("shiftTabReturnsToChildMenuToggle", "Shift+Tab returns from child menu link to its toggle"),
                ("tabReturnsToChildMenuLink", "Tab moves from child menu toggle to its link while menus stay open"),
                ("tabLeavingMenusClosesBoth", "Tab leaving nested menu closes parent and child menus"),
            ):
                interaction_results.append({"test": description, "passed": bool(disclosure_real[key])})
            interaction_results.append({"test": "keyboard focus traversal report", "passed": all(disclosure_real[key] for key in ("shiftTabReturnsToNestedToggle", "tabMovesIntoNestedPanel", "shiftTabReturnsToChildMenuToggle", "tabReturnsToChildMenuLink", "tabLeavingMenusClosesBoth")), "detail": disclosure_real})

            menu_parent.click()
            page.locator("#menu-nested-toggle").click()
            page.locator("#menu-nested-inner").focus()
            page.keyboard.press("Escape")
            page.wait_for_function("""() => document.getElementById("menu-nested-toggle")
                ?.getAttribute("aria-expanded") === "false" """, timeout=3000)
            disclosure_real["escapeClosesDisclosureBeforeParentMenu"] = page.evaluate("""() => {
                const menu = document.getElementById("menu-one-toggle");
                const disclosure = document.getElementById("menu-nested-toggle");
                return menu?.getAttribute("aria-expanded") === "true"
                    && disclosure?.getAttribute("aria-expanded") === "false"
                    && document.getElementById("menu-one")?.getAttribute("data-ui-open") === "true"
                    && document.getElementById("menu-nested-panel")?.hidden
                    && document.activeElement === disclosure;
            }""")
            page.keyboard.press("Escape")
            page.wait_for_function("""() => document.getElementById("menu-one-toggle")
                ?.getAttribute("aria-expanded") === "false" """, timeout=3000)
            disclosure_real["escapeThenClosesParentMenu"] = page.evaluate("""() => {
                const menu = document.getElementById("menu-one-toggle");
                const disclosure = document.getElementById("menu-nested-toggle");
                return menu?.getAttribute("aria-expanded") === "false"
                    && disclosure?.getAttribute("aria-expanded") === "false"
                    && document.getElementById("menu-one")?.getAttribute("data-ui-open") === "false"
                    && document.activeElement === menu;
            }""")

            menu_parent.click()
            menu_child.click()
            page.locator("#menu-child-link").focus()
            page.keyboard.press("Escape")
            page.wait_for_function("""() => document.getElementById("menu-child-toggle")
                ?.getAttribute("aria-expanded") === "false" """, timeout=3000)
            disclosure_real["escapeClosesOnlyChildMenu"] = page.evaluate("""() => {
                const parent = document.getElementById("menu-one-toggle");
                const child = document.getElementById("menu-child-toggle");
                return parent?.getAttribute("aria-expanded") === "true"
                    && child?.getAttribute("aria-expanded") === "false"
                    && document.getElementById("menu-one")?.getAttribute("data-ui-open") === "true"
                    && document.getElementById("menu-child-panel")?.getAttribute("data-ui-open") === "false"
                    && document.activeElement === child;
            }""")
            page.keyboard.press("Escape")
            page.wait_for_function("""() => document.getElementById("menu-one-toggle")
                ?.getAttribute("aria-expanded") === "false" """, timeout=3000)
            disclosure_real["escapeThenClosesParentAfterChild"] = page.evaluate("""() => {
                const parent = document.getElementById("menu-one-toggle");
                const child = document.getElementById("menu-child-toggle");
                return parent?.getAttribute("aria-expanded") === "false"
                    && child?.getAttribute("aria-expanded") === "false"
                    && document.getElementById("menu-one")?.getAttribute("data-ui-open") === "false"
                    && document.activeElement === parent;
            }""")
            for key, description in (
                ("escapeClosesDisclosureBeforeParentMenu", "Escape closes an active disclosure before its containing menu"),
                ("escapeThenClosesParentMenu", "a second Escape closes the containing menu"),
                ("escapeClosesOnlyChildMenu", "Escape closes only the focused child menu"),
                ("escapeThenClosesParentAfterChild", "a second Escape closes the parent after the child"),
            ):
                interaction_results.append({"test": description, "passed": bool(disclosure_real[key])})
            interaction_results.append({"test": "Escape scope and focus report", "passed": all(disclosure_real[key] for key in ("escapeClosesDisclosureBeforeParentMenu", "escapeThenClosesParentMenu", "escapeClosesOnlyChildMenu", "escapeThenClosesParentAfterChild")), "detail": disclosure_real})

            touch_target_sizes = page.evaluate("""() => {
                const selectors = {
                    mobileMenu: '#menu-one-toggle',
                    nameField: '#form-name',
                    emailField: '#form-email',
                    submitButton: '#form-a11y-fixture button[type="submit"]'
                };
                return Object.entries(selectors).map(([name, selector]) => {
                    const node = document.querySelector(selector);
                    const rect = node?.getBoundingClientRect();
                    return {
                        name,
                        width: rect ? Math.round(rect.width * 100) / 100 : 0,
                        height: rect ? Math.round(rect.height * 100) / 100 : 0,
                        meets44px: !!rect && rect.width >= 44 && rect.height >= 44
                    };
                });
            }""")
            for target in touch_target_sizes:
                interaction_results.append({
                    "test": "mobile target size at least 44px: " + target["name"],
                    "passed": bool(target["meets44px"]),
                    "detail": target,
                })

            text_resize = page.evaluate("""() => {
                const body = document.body;
                const textControl = document.getElementById('menu-one-toggle');
                const before = textControl ? parseFloat(getComputedStyle(textControl).fontSize) : 0;
                body.style.fontSize = '200%';
                const after = textControl ? parseFloat(getComputedStyle(textControl).fontSize) : 0;
                const result = {
                    textScaled: after >= before * 1.9,
                    noHorizontalOverflow: document.documentElement.scrollWidth <= window.innerWidth + 1,
                    mainPresent: !!document.querySelector('main') && document.querySelector('main').getBoundingClientRect().height > 0
                };
                body.style.removeProperty('font-size');
                return result;
            }""")
            for key, description in (
                ("textScaled", "200 percent text resize scales body typography"),
                ("noHorizontalOverflow", "200 percent text resize has no horizontal overflow"),
                ("mainPresent", "main content remains present after text resize"),
            ):
                interaction_results.append({
                    "test": description,
                    "passed": bool(text_resize[key]),
                })

            text_resize_400 = page.evaluate("""() => {
                const body = document.body;
                const textControl = document.getElementById('menu-one-toggle');
                const before = textControl ? parseFloat(getComputedStyle(textControl).fontSize) : 0;
                body.style.fontSize = '400%';
                const after = textControl ? parseFloat(getComputedStyle(textControl).fontSize) : 0;
                const form = document.querySelector('#form-a11y-fixture');
                const formRect = form?.getBoundingClientRect();
                const result = {
                    textScaled: after >= before * 3.9,
                    paragraphReflows: (() => {
                        const paragraph = document.querySelector('#long-content-test');
                        return !!paragraph && paragraph.scrollWidth <= paragraph.clientWidth + 1;
                    })(),
                    formRemainsInViewport: !!formRect && formRect.width > 0
                        && formRect.left >= -1 && formRect.right <= window.innerWidth + 1,
                    mainRemainsAvailable: !!document.querySelector('main')
                        && document.querySelector('main').getBoundingClientRect().height > 0
                };
                body.style.removeProperty('font-size');
                return result;
            }""")
            for key, description in (
                ("textScaled", "400 percent text resize scales body typography"),
                ("paragraphReflows", "paragraph text reflows within the narrow viewport at 400 percent"),
                ("formRemainsInViewport", "form remains within the narrow viewport at 400 percent text"),
                ("mainRemainsAvailable", "main content remains available at 400 percent text"),
            ):
                interaction_results.append({
                    "test": description,
                    "passed": bool(text_resize_400[key]),
                    "detail": None,
                })

            form_visual_states = page.evaluate("""() => {
                const lightError = document.querySelector('#form-a11y-fixture .error');
                const darkError = document.querySelector('#contrast-dark-fixture .error');
                const footerError = document.querySelector('#contrast-footer-fixture .error');
                const darkInvalid = document.getElementById('dark-invalid-field-fixture');
                return {
                    lightErrorVisible: !!lightError && getComputedStyle(lightError).color !== 'rgba(0, 0, 0, 0)',
                    darkErrorReadable: !!darkError && getComputedStyle(darkError).color === 'rgb(255, 180, 169)',
                    footerErrorReadable: !!footerError && getComputedStyle(footerError).color === 'rgb(255, 180, 169)',
                    darkInvalidBorder: !!darkInvalid && getComputedStyle(darkInvalid).borderTopColor === 'rgb(255, 180, 169)'
                };
            }""")
            for key, description in (
                ("lightErrorVisible", "light form error has a visible text color"),
                ("darkErrorReadable", "dark surface error uses its contrast color"),
                ("footerErrorReadable", "footer error uses its contrast color"),
                ("darkInvalidBorder", "dark invalid field border uses its contrast color"),
            ):
                interaction_results.append({
                    "test": description,
                    "passed": bool(form_visual_states[key]),
                })

            form_a11y = page.evaluate("""() => {
                const name = document.getElementById('form-name');
                const email = document.getElementById('form-email');
                const idsResolve = (node) => (node.getAttribute('aria-describedby') || '')
                    .trim().split(/\\s+/).filter(Boolean)
                    .every((id) => !!document.getElementById(id));
                return {
                    nameLabel: name.labels?.length === 1 && name.labels[0].htmlFor === name.id,
                    emailLabel: email.labels?.length === 1 && email.labels[0].htmlFor === email.id,
                    nameHintAndError: name.getAttribute('aria-describedby') === 'form-name-hint form-name-error'
                        && idsResolve(name),
                    emailError: email.getAttribute('aria-invalid') === 'true'
                        && email.getAttribute('aria-describedby') === 'form-email-error'
                        && idsResolve(email),
                    requiredValidation: name.required && !name.checkValidity()
                        && name.validationMessage.length > 0,
                    emailValidation: email.type === 'email' && !email.checkValidity()
                        && email.validationMessage.length > 0
                };
            }""")
            for key, description in (
                ("nameLabel", "label association for required name field"),
                ("emailLabel", "label association for email field"),
                ("nameHintAndError", "hint and error references resolve for name field"),
                ("emailError", "invalid state and error reference resolve for email field"),
                ("requiredValidation", "native required-field validation is available"),
                ("emailValidation", "native email-format validation is available"),
            ):
                interaction_results.append({
                    "test": description,
                    "passed": bool(form_a11y[key]),
                })

            name_field = page.locator("#form-name")
            email_field = page.locator("#form-email")
            name_field.focus()
            page.keyboard.press("Tab")
            interaction_results.append({
                "test": "form keyboard order moves from name to email",
                "passed": page.evaluate("document.activeElement?.id") == "form-email",
            })

            submit_validation = page.evaluate("""() => {
                const form = document.getElementById('form-a11y-fixture');
                const name = document.getElementById('form-name');
                const email = document.getElementById('form-email');
                let submitCount = 0;
                let invalidCount = 0;
                form.addEventListener('submit', (event) => {
                    submitCount += 1;
                    event.preventDefault();
                });
                form.addEventListener('invalid', () => { invalidCount += 1; }, true);
                form.requestSubmit();
                const invalidAttempt = {
                    blocked: submitCount === 0,
                    invalidEvents: invalidCount,
                    focusOnFirstInvalid: document.activeElement === name
                };
                name.value = 'Test User';
                email.value = 'test@example.com';
                form.requestSubmit();
                return {
                    invalidBlocked: invalidAttempt.blocked && invalidAttempt.invalidEvents >= 1
                        && invalidAttempt.focusOnFirstInvalid,
                    validSubmitted: submitCount === 1 && form.checkValidity()
                };
            }""")
            interaction_results.extend([
                {
                    "test": "native form validation blocks invalid submission and focuses first invalid field",
                    "passed": bool(submit_validation["invalidBlocked"]),
                },
                {
                    "test": "valid form dispatches submit event",
                    "passed": bool(submit_validation["validSubmitted"]),
                },
            ])

            menu_one = page.locator("#menu-one-toggle")
            menu_two = page.locator("#menu-two-toggle")
            outside = page.locator("#outside-control")

            # Duplicate ID fixtures must be present and rejected by the real browser boot.
            duplicate_target_state = page.evaluate("""() => {
                const count = (id) => document.querySelectorAll('[id="' + id + '"]').length;
                const menu = document.getElementById('duplicate-toggle');
                const disclosure = document.getElementById('duplicate-disclosure-toggle');
                const disclosurePanel = document.getElementById('duplicate-disclosure-panel');
                const passwordToggle = document.getElementById('duplicate-password-toggle');
                const passwordInput = document.getElementById('duplicate-password-input');
                return {
                    menuTargets: count('duplicate-panel'),
                    disclosureTargets: count('duplicate-disclosure-panel'),
                    passwordTargets: count('duplicate-password-input'),
                    menuRejected: !!menu && menu.getAttribute('data-ui-menu-ready') !== 'true',
                    disclosureRejected: !!disclosure && disclosure.getAttribute('aria-expanded') === 'false'
                        && !!disclosurePanel && disclosurePanel.hidden,
                    passwordRejected: !!passwordToggle && !passwordToggle.hasAttribute('aria-pressed')
                        && !!passwordInput && passwordInput.type === 'password'
                };
            }""")
            interaction_results.append({
                "test": "real browser rejects duplicate ID targets for menu, disclosure and password",
                "passed": duplicate_target_state["menuTargets"] == 2
                and duplicate_target_state["disclosureTargets"] == 2
                and duplicate_target_state["passwordTargets"] == 2
                and duplicate_target_state["menuRejected"]
                and duplicate_target_state["disclosureRejected"]
                and duplicate_target_state["passwordRejected"],
            })
            menu_one.click()
            interaction_results.append({
                "test": "real click opens first menu",
                "passed": menu_one.get_attribute("aria-expanded") == "true",
            })
            menu_two.click()
            interaction_results.append({
                "test": "real click keeps independent menus open",
                "passed": menu_one.get_attribute("aria-expanded") == "true"
                and menu_two.get_attribute("aria-expanded") == "true",
            })
            outside.click()
            interaction_results.append({
                "test": "real outside click closes both menus",
                "passed": menu_one.get_attribute("aria-expanded") == "false"
                and menu_two.get_attribute("aria-expanded") == "false",
            })

            # Exercise menu and disclosure activation through a touch-enabled
            # Chromium context rather than relying only on mouse-generated clicks.
            touch_page = browser.new_page(viewport={"width": 390, "height": 844}, has_touch=True)
            touch_page.on("pageerror", lambda error: page_errors.append(str(error)))
            touch_page.on(
                "console",
                lambda message: console_errors.append(message.text) if message.type == "error" else None,
            )
            touch_page.goto(base_url + FIXTURE, wait_until="load", timeout=30000)
            touch_menu = touch_page.locator("#menu-one-toggle")
            touch_outside = touch_page.locator("#outside-control")
            touch_disclosure = touch_page.locator("#disclosure-toggle")
            touch_menu.tap()
            touch_menu_opened = touch_menu.get_attribute("aria-expanded") == "true"
            touch_outside.tap()
            interaction_results.append({
                "test": "touch tap opens menu and outside tap closes it",
                "passed": touch_menu_opened and touch_menu.get_attribute("aria-expanded") == "false",
            })
            touch_disclosure.tap()
            touch_disclosure_opened = touch_disclosure.get_attribute("aria-expanded") == "true"
            touch_outside.tap()
            interaction_results.append({
                "test": "touch tap opens disclosure and outside tap closes it",
                "passed": touch_disclosure_opened and touch_disclosure.get_attribute("aria-expanded") == "false",
            })
            touch_page.close()

            menu_one.click()
            page.keyboard.press("Escape")
            interaction_results.append({
                "test": "real Escape closes menu and restores focus",
                "passed": menu_one.get_attribute("aria-expanded") == "false"
                and page.evaluate("document.activeElement?.id") == "menu-one-toggle",
            })

            # Keyboard activation of a menu link must navigate and close its menu.
            keyboard_link_page = browser.new_page(viewport={"width": 390, "height": 844})
            keyboard_link_page.goto(base_url + FIXTURE, wait_until="load", timeout=30000)
            keyboard_link_toggle = keyboard_link_page.locator("#menu-one-toggle")
            keyboard_link_toggle.click()
            keyboard_link_page.wait_for_function(
                "() => document.querySelector('#menu-one')?.getAttribute('data-ui-open') === 'true'",
                timeout=3000,
            )
            keyboard_link_page.locator("#menu-one a").first.focus()
            keyboard_link_focus = keyboard_link_page.evaluate("""() => ({
                tag: document.activeElement?.tagName || "",
                href: document.activeElement?.getAttribute("href") || "",
                expanded: document.getElementById("menu-one-toggle")?.getAttribute("aria-expanded")
            })""")
            if keyboard_link_focus["href"] == "#test-target":
                keyboard_link_page.keyboard.press("Enter")
                keyboard_link_page.wait_for_function(
                    "() => location.hash === '#test-target'",
                    timeout=5000,
                )
                keyboard_link_page.evaluate("() => document.fonts.ready")
                keyboard_link_page.wait_for_function(
                    "() => { const target = document.getElementById('test-target'); const rect = target?.getBoundingClientRect(); return !!rect && rect.bottom > 0 && rect.top < innerHeight; }",
                    timeout=5000,
                )
            keyboard_link_state = keyboard_link_page.evaluate("""() => {
                const target = document.getElementById("test-target");
                const rect = target?.getBoundingClientRect();
                return {
                    hash: location.hash,
                    menuClosed: document.getElementById("menu-one-toggle")?.getAttribute("aria-expanded") === "false",
                    targetExists: !!target,
                    targetVisible: !!rect && rect.bottom > 0 && rect.top < innerHeight
                };
            }""")
            interaction_results.append({
                "test": "Enter on a focused menu link navigates to its fragment and closes the menu",
                "passed": keyboard_link_focus["href"] == "#test-target"
                and keyboard_link_state["hash"] == "#test-target"
                and keyboard_link_state["menuClosed"]
                and keyboard_link_state["targetExists"]
                and keyboard_link_state["targetVisible"],
                "detail": {"focus": keyboard_link_focus, **keyboard_link_state},
            })
            keyboard_link_page.close()

            disclosure = page.locator("#disclosure-toggle")
            disclosure_panel = page.locator("#disclosure-panel")
            disclosure.click()
            opened_disclosure = (
                disclosure.get_attribute("aria-expanded") == "true"
                and not disclosure_panel.evaluate("(node) => node.hidden")
            )
            page.keyboard.press("Escape")
            interaction_results.append({
                "test": "real Escape closes disclosure and restores focus",
                "passed": opened_disclosure
                and disclosure.get_attribute("aria-expanded") == "false"
                and disclosure_panel.evaluate("(node) => node.hidden")
                and page.evaluate("document.activeElement?.id") == "disclosure-toggle",
            })

            password_toggle = page.locator("#password-toggle")
            password_input = page.locator("#test-password")
            password_toggle.click()
            visible_password = (
                password_input.get_attribute("type") == "text"
                and password_toggle.get_attribute("aria-pressed") == "true"
                and password_toggle.get_attribute("aria-label") == "پنهان کردن رمز عبور"
            )
            password_toggle.click()
            interaction_results.append({
                "test": "real clicks toggle password visibility and accessible label both ways",
                "passed": visible_password
                and password_input.get_attribute("type") == "password"
                and password_toggle.get_attribute("aria-pressed") == "false"
                and password_toggle.get_attribute("aria-label") == "نمایش رمز عبور",
            })

            page.set_viewport_size({"width": 390, "height": 900})
            menu_one.click()
            page.set_viewport_size({"width": 1280, "height": 900})
            page.wait_for_function(
                "() => document.getElementById('menu-one-toggle')?.getAttribute('aria-expanded') === 'false'",
                timeout=5000,
            )
            interaction_results.append({
                "test": "real mobile-to-desktop transition resets open menu",
                "passed": menu_one.get_attribute("aria-expanded") == "false",
            })

            page.set_viewport_size({"width": 767, "height": 900})
            menu_one.click()
            breakpoint_opened = menu_one.get_attribute("aria-expanded") == "true"
            page.set_viewport_size({"width": 768, "height": 900})
            page.wait_for_function(
                "() => document.getElementById('menu-one-toggle')?.getAttribute('aria-expanded') === 'false'",
                timeout=5000,
            )
            interaction_results.append({
                "test": "menu closes when crossing the 767px mobile breakpoint",
                "passed": breakpoint_opened and menu_one.get_attribute("aria-expanded") == "false",
            })
            page.set_viewport_size({"width": 767, "height": 900})
            interaction_results.append({
                "test": "closed menu stays closed when returning below breakpoint",
                "passed": menu_one.get_attribute("aria-expanded") == "false",
            })

            # Check direction changes and both viewport orientations in a real browser.
            page.set_viewport_size({"width": 390, "height": 844})
            page.evaluate("document.documentElement.dir = 'rtl'")
            rtl_layout = page.evaluate("""() => ({
                direction: getComputedStyle(document.documentElement).direction,
                viewport: document.documentElement.clientWidth,
                document: document.documentElement.scrollWidth
            })""")
            page.evaluate("document.documentElement.dir = 'ltr'")
            ltr_layout = page.evaluate("""() => ({
                direction: getComputedStyle(document.documentElement).direction,
                viewport: document.documentElement.clientWidth,
                document: document.documentElement.scrollWidth
            })""")
            page.evaluate("document.documentElement.dir = 'rtl'")
            interaction_results.append({
                "test": "RTL and LTR direction changes preserve viewport width",
                "passed": rtl_layout["direction"] == "rtl"
                and ltr_layout["direction"] == "ltr"
                and rtl_layout["document"] <= rtl_layout["viewport"] + 1
                and ltr_layout["document"] <= ltr_layout["viewport"] + 1,
            })

            page.set_viewport_size({"width": 390, "height": 844})
            portrait_layout = page.evaluate("""() => ({
                viewport: document.documentElement.clientWidth,
                document: document.documentElement.scrollWidth,
                height: innerHeight
            })""")
            page.set_viewport_size({"width": 844, "height": 390})
            landscape_layout = page.evaluate("""() => ({
                viewport: document.documentElement.clientWidth,
                document: document.documentElement.scrollWidth,
                height: innerHeight
            })""")
            interaction_results.append({
                "test": "portrait and landscape viewport changes preserve width",
                "passed": portrait_layout["viewport"] == 390
                and landscape_layout["viewport"] == 844
                and portrait_layout["document"] <= portrait_layout["viewport"] + 1
                and landscape_layout["document"] <= landscape_layout["viewport"] + 1,
            })

            # A long mobile menu must scroll inside its panel in landscape.
            page.set_viewport_size({"width": 740, "height": 360})
            page.evaluate("""() => {
                const panel = document.querySelector("#menu-one");
                for (let index = 0; index < 16; index += 1) {
                    const link = document.createElement("a");
                    link.href = "#test-target";
                    link.textContent = "پیوند پیمایش آزمایشی " + (index + 1);
                    panel.append(link);
                }
            }""")
            menu_one.click()
            landscape_menu = page.locator("#menu-one").evaluate("""node => {
                const style = getComputedStyle(node);
                return {
                    open: node.dataset.uiOpen === "true",
                    maxHeight: parseFloat(style.maxHeight),
                    viewportLimit: innerHeight * 0.7,
                    overflowY: style.overflowY,
                    overscrollBehavior: style.overscrollBehavior,
                    scrollHeight: node.scrollHeight,
                    clientHeight: node.clientHeight
                };
            }""")
            page.evaluate("window.scrollTo(0, 0)")
            page.locator("#menu-one").hover()
            page.mouse.wheel(0, 240)
            page.wait_for_timeout(80)
            landscape_menu["scrollTop"] = page.locator("#menu-one").evaluate("node => node.scrollTop")
            landscape_menu["pageScrollY"] = page.evaluate("window.scrollY")
            interaction_results.append({
                "test": "long mobile menu scrolls internally in landscape without moving the page",
                "passed": landscape_menu["open"]
                and landscape_menu["maxHeight"] <= landscape_menu["viewportLimit"] + 1
                and landscape_menu["overflowY"] == "auto"
                and landscape_menu["overscrollBehavior"] == "contain"
                and landscape_menu["scrollHeight"] > landscape_menu["clientHeight"]
                and landscape_menu["scrollTop"] > 0
                and landscape_menu["pageScrollY"] == 0,
                "detail": landscape_menu,
            })
            menu_one.click()

            # Keyboard focus must scroll a long landscape menu internally.
            keyboard_menu_page = browser.new_page(viewport={"width": 740, "height": 360})
            keyboard_menu_page.goto(base_url + FIXTURE, wait_until="load", timeout=30000)
            keyboard_menu_page.evaluate("""() => {
                const panel = document.querySelector("#menu-one");
                for (let index = 0; index < 16; index += 1) {
                    const link = document.createElement("a");
                    link.id = "keyboard-menu-link-" + (index + 1);
                    link.href = "#test-target";
                    link.textContent = "پیوند صفحه‌کلید " + (index + 1);
                    panel.append(link);
                }
            }""")
            keyboard_menu_toggle = keyboard_menu_page.locator("#menu-one-toggle")
            keyboard_menu_toggle.focus()
            keyboard_menu_page.keyboard.press("Enter")
            for _ in range(20):
                keyboard_menu_page.keyboard.press("Tab")
            keyboard_menu_state = keyboard_menu_page.evaluate("""() => {
                const panel = document.querySelector("#menu-one");
                const active = document.activeElement;
                const panelRect = panel.getBoundingClientRect();
                const activeRect = active.getBoundingClientRect();
                return {
                    open: document.querySelector("#menu-one-toggle").getAttribute("aria-expanded") === "true",
                    activeId: active.id,
                    panelScrollTop: panel.scrollTop,
                    activeInsidePanel: panel.contains(active),
                    activeVisibleInPanel: activeRect.top >= panelRect.top
                        && activeRect.bottom <= panelRect.bottom,
                    pageScrollY: window.scrollY
                };
            }""")
            interaction_results.append({
                "test": "keyboard focus reaches the last long-menu link without excessive page movement",
                "passed": keyboard_menu_state["open"]
                and keyboard_menu_state["activeId"] == "keyboard-menu-link-16"
                and keyboard_menu_state["activeInsidePanel"]
                and keyboard_menu_state["activeVisibleInPanel"]
                and keyboard_menu_state["panelScrollTop"] > 0
                # Browsers may scroll the document slightly to reveal a focused
                # control even when the menu itself handles the long-list scroll.
                and keyboard_menu_state["pageScrollY"] <= 128,
                "detail": keyboard_menu_state,
            })
            keyboard_menu_page.close()

            # Nested menu focus transfer: leaving a child for its parent's
            # content must close only the child; leaving the parent closes both.
            page.set_viewport_size({"width": 390, "height": 900})
            menu_one.click()
            child_toggle = page.locator("#menu-child-toggle")
            child_panel = page.locator("#menu-child-panel")
            parent_disclosure = page.locator("#menu-nested-toggle")
            child_toggle.click()
            child_opened = (
                menu_one.get_attribute("aria-expanded") == "true"
                and child_toggle.get_attribute("aria-expanded") == "true"
            )
            parent_disclosure.focus()
            interaction_results.append({
                "test": "focus transfer from nested menu to parent content closes only child",
                "passed": child_opened
                and menu_one.get_attribute("aria-expanded") == "true"
                and child_toggle.get_attribute("aria-expanded") == "false"
                and child_panel.get_attribute("data-ui-open") == "false",
            })

            child_toggle.click()
            child_reopened = child_toggle.get_attribute("aria-expanded") == "true"
            outside.focus()
            interaction_results.append({
                "test": "focus transfer outside nested menu closes child and parent",
                "passed": child_reopened
                and child_toggle.get_attribute("aria-expanded") == "false"
                and menu_one.get_attribute("aria-expanded") == "false",
            })

            menu_one.click()
            menu_one.evaluate("(element) => element.blur()")
            interaction_results.append({
                "test": "null relatedTarget on real blur closes menu",
                "passed": menu_one.get_attribute("aria-expanded") == "false",
            })

            menu_one.click()
            page.locator("#menu-one a").first.click()
            interaction_results.append({
                "test": "real menu link click closes its menu",
                "passed": menu_one.get_attribute("aria-expanded") == "false",
            })


            # Native button keyboard activation must work without custom key handlers.
            menu_one.focus()
            page.keyboard.press("Enter")
            enter_opened = menu_one.get_attribute("aria-expanded") == "true"
            page.keyboard.press("Enter")
            enter_closed = menu_one.get_attribute("aria-expanded") == "false"
            menu_one.focus()
            page.keyboard.press("Space")
            space_opened = menu_one.get_attribute("aria-expanded") == "true"
            page.keyboard.press("Space")
            interaction_results.append({
                "test": "real Enter and Space activate menu toggle",
                "passed": enter_opened and enter_closed and space_opened
                and menu_one.get_attribute("aria-expanded") == "false",
            })

            disclosure.focus()
            page.keyboard.press("Space")
            keyboard_disclosure_opened = disclosure.get_attribute("aria-expanded") == "true"
            outside.click()
            interaction_results.append({
                "test": "real outside click closes disclosure",
                "passed": keyboard_disclosure_opened
                and disclosure.get_attribute("aria-expanded") == "false"
                and disclosure_panel.evaluate("(node) => node.hidden"),
            })

            disclosure.click()
            nested_disclosure = page.locator("#nested-disclosure-toggle")
            nested_panel = page.locator("#nested-disclosure-panel")
            nested_disclosure.click()
            both_disclosures_open = (
                disclosure.get_attribute("aria-expanded") == "true"
                and nested_disclosure.get_attribute("aria-expanded") == "true"
            )
            page.keyboard.press("Escape")
            interaction_results.append({
                "test": "Escape closes only the innermost disclosure",
                "passed": both_disclosures_open
                and nested_disclosure.get_attribute("aria-expanded") == "false"
                and nested_panel.evaluate("(node) => node.hidden")
                and disclosure.get_attribute("aria-expanded") == "true"
                and not disclosure_panel.evaluate("(node) => node.hidden")
                and page.evaluate("document.activeElement?.id") == "nested-disclosure-toggle",
            })

            visible_password = page.locator("#initially-visible-password")
            visible_password_toggle = page.locator("#initially-visible-password-toggle")
            initially_visible_synced = (
                visible_password_toggle.get_attribute("aria-pressed") == "true"
                and visible_password_toggle.get_attribute("aria-label") == "پنهان کردن رمز عبور"
            )
            interaction_results.append({
                "test": "initially visible password synchronizes its accessible state",
                "passed": initially_visible_synced
                and visible_password.get_attribute("type") == "text",
            })

            # Isolate the skip-link keyboard-order check from the large fixture's
            # unrelated focusable controls and scripts.
            keyboard_page = browser.new_page(viewport={"width": 240, "height": 640})
            keyboard_page.on("pageerror", lambda error: page_errors.append(str(error)))
            keyboard_page.on(
                "console",
                lambda message: console_errors.append(message.text) if message.type == "error" else None,
            )
            keyboard_page.goto(
                base_url + "/theme/tests/mother-skip-link-test.html",
                wait_until="load",
                timeout=30000,
            )
            skip_link_initial = keyboard_page.locator(".skiplink").evaluate(
                "(node) => ({ top: node.getBoundingClientRect().top, bottom: node.getBoundingClientRect().bottom, insetBlockStart: getComputedStyle(node).insetBlockStart })"
            )
            keyboard_page.keyboard.press("Tab")
            keyboard_page.wait_for_function("""() => {
                const node = document.querySelector(".skiplink");
                return !!node && document.activeElement === node
                    && getComputedStyle(node).insetBlockStart === "8px";
            }""", timeout=3000)
            skip_link_focused = keyboard_page.evaluate(
                "() => document.activeElement?.classList.contains('skiplink')"
            )
            skip_link_visible = keyboard_page.locator(".skiplink").evaluate(
                "(node) => node.getBoundingClientRect().top >= 0 && getComputedStyle(node).insetBlockStart === '8px'"
            )
            interaction_results.append({
                "test": "skip link stays visually hidden until keyboard focus",
                "passed": skip_link_initial["bottom"] <= 0
                and float(skip_link_initial["insetBlockStart"].replace("px", "")) < 0
                and skip_link_focused
                and skip_link_visible,
            })
            keyboard_page.keyboard.press("Enter")
            skip_activation = keyboard_page.evaluate("""() => ({
                hash: location.hash,
                activeId: document.activeElement?.id || "",
                targetExists: !!document.getElementById("main-content")
            })""")
            interaction_results.append({
                "test": "keyboard activation of skip link navigates to and focuses main content",
                "passed": skip_activation["hash"] == "#main-content"
                and skip_activation["activeId"] == "main-content"
                and skip_activation["targetExists"],
                "detail": skip_activation,
            })
            keyboard_page.goto(
                base_url + "/theme/tests/mother-skip-link-test.html",
                wait_until="load",
                timeout=30000,
            )
            keyboard_page.keyboard.press("Tab")
            keyboard_page.wait_for_function("""() => {
                const node = document.querySelector(".skiplink");
                const rect = node?.getBoundingClientRect();
                return !!node && !!rect && rect.top >= 0
                    && getComputedStyle(node).insetBlockStart === "8px";
            }""", timeout=3000)
            keyboard_page.locator(".skiplink").evaluate(
                "(node) => { if (document.activeElement !== node) throw new Error('Skip link did not receive keyboard focus'); }"
            )
            compact_rtl_geometry = keyboard_page.locator(".skiplink").evaluate(
                "(node) => { const rect = node.getBoundingClientRect(); const style = getComputedStyle(node); const root = document.documentElement; const outline = parseFloat(style.outlineWidth) + parseFloat(style.outlineOffset); return { left: rect.left, right: rect.right, top: rect.top, bottom: rect.bottom, viewportWidth: root.clientWidth, viewportHeight: root.clientHeight, scrollWidth: root.scrollWidth, direction: style.direction, outline }; }"
            )
            interaction_results.append({
                "test": "RTL skip link remains inside a 240px viewport and honors logical inline-start",
                "passed": compact_rtl_geometry["direction"] == "rtl"
                and compact_rtl_geometry["left"] >= 0
                and compact_rtl_geometry["right"] <= compact_rtl_geometry["viewportWidth"]
                and abs((compact_rtl_geometry["viewportWidth"] - compact_rtl_geometry["right"]) - 8) < 1
                and compact_rtl_geometry["top"] >= compact_rtl_geometry["outline"]
                and compact_rtl_geometry["bottom"] <= compact_rtl_geometry["viewportHeight"] - compact_rtl_geometry["outline"]
                and compact_rtl_geometry["left"] >= compact_rtl_geometry["outline"]
                and compact_rtl_geometry["right"] <= compact_rtl_geometry["viewportWidth"] - compact_rtl_geometry["outline"]
                and compact_rtl_geometry["scrollWidth"] == compact_rtl_geometry["viewportWidth"],
            })
            skip_link_base_font_size = keyboard_page.locator(".skiplink").evaluate(
                "(node) => parseFloat(getComputedStyle(node).fontSize)"
            )
            keyboard_page.locator(".skiplink").evaluate("(node) => { node.style.fontSize = '200%'; }")
            zoom_geometry = keyboard_page.locator(".skiplink").evaluate(
                "(node) => { const rect = node.getBoundingClientRect(); const style = getComputedStyle(node); const root = document.documentElement; const outline = parseFloat(style.outlineWidth) + parseFloat(style.outlineOffset); return { left: rect.left, right: rect.right, top: rect.top, bottom: rect.bottom, width: rect.width, height: rect.height, viewportWidth: root.clientWidth, viewportHeight: root.clientHeight, scrollWidth: root.scrollWidth, fontSize: style.fontSize, outline }; }"
            )
            interaction_results.append({
                "test": "focused RTL skip link stays within viewport at 200 percent text size",
                "passed": float(zoom_geometry["fontSize"].replace("px", "")) >= skip_link_base_font_size * 1.99
                and zoom_geometry["left"] >= zoom_geometry["outline"]
                and zoom_geometry["right"] <= zoom_geometry["viewportWidth"] - zoom_geometry["outline"]
                and zoom_geometry["top"] >= zoom_geometry["outline"]
                and zoom_geometry["bottom"] <= zoom_geometry["viewportHeight"] - zoom_geometry["outline"]
                and zoom_geometry["scrollWidth"] == zoom_geometry["viewportWidth"],
                "detail": zoom_geometry,
            })
            keyboard_page.locator(".skiplink").evaluate("""(node) => {
                node.style.fontSize = "200%";
                node.style.lineHeight = "1.5";
                node.style.letterSpacing = "0.12em";
                node.style.wordSpacing = "0.16em";
            }""")
            spacing_geometry = keyboard_page.locator(".skiplink").evaluate("""(node) => {
                const rect = node.getBoundingClientRect();
                const style = getComputedStyle(node);
                const root = document.documentElement;
                const outline = parseFloat(style.outlineWidth) + parseFloat(style.outlineOffset);
                const range = document.createRange();
                range.selectNodeContents(node);
                return {
                    left: rect.left, right: rect.right, top: rect.top, bottom: rect.bottom,
                    viewportWidth: root.clientWidth, viewportHeight: root.clientHeight,
                    scrollWidth: root.scrollWidth, outline,
                    fontSize: parseFloat(style.fontSize),
                    lineHeight: parseFloat(style.lineHeight),
                    letterSpacing: style.letterSpacing,
                    wordSpacing: style.wordSpacing,
                    textLineBoxes: range.getClientRects().length,
                    maxInlineSize: style.maxInlineSize,
                    boxSizing: style.boxSizing
                };
            }""")
            interaction_results.append({
                "test": "skip link remains readable with WCAG text-spacing overrides at 200 percent",
                "passed": spacing_geometry["fontSize"] >= skip_link_base_font_size * 1.99
                and abs(spacing_geometry["lineHeight"] / spacing_geometry["fontSize"] - 1.5) < 0.02
                and abs(float(spacing_geometry["letterSpacing"].replace("px", "")) / spacing_geometry["fontSize"] - 0.12) < 0.01
                and abs(float(spacing_geometry["wordSpacing"].replace("px", "")) / spacing_geometry["fontSize"] - 0.16) < 0.01
                and spacing_geometry["textLineBoxes"] >= 2,
                "detail": spacing_geometry,
            })
            interaction_results.append({
                "test": "skip link and focus outline stay inside 240px viewport with enlarged text spacing",
                "passed": spacing_geometry["left"] >= spacing_geometry["outline"]
                and spacing_geometry["right"] <= spacing_geometry["viewportWidth"] - spacing_geometry["outline"]
                and spacing_geometry["top"] >= spacing_geometry["outline"]
                and spacing_geometry["bottom"] <= spacing_geometry["viewportHeight"] - spacing_geometry["outline"]
                and spacing_geometry["scrollWidth"] == spacing_geometry["viewportWidth"],
                "detail": spacing_geometry,
            })
            keyboard_page.set_viewport_size({"width": 320, "height": 640})
            keyboard_page.locator(".skiplink").evaluate("(node) => { node.style.fontSize = '400%'; }")
            zoom_400_geometry = keyboard_page.locator(".skiplink").evaluate("""(node) => {
                const rect = node.getBoundingClientRect();
                const style = getComputedStyle(node);
                const root = document.documentElement;
                const range = document.createRange();
                range.selectNodeContents(node);
                const outline = parseFloat(style.outlineWidth) + parseFloat(style.outlineOffset);
                return {
                    left: rect.left, right: rect.right, top: rect.top, bottom: rect.bottom,
                    viewportWidth: root.clientWidth, viewportHeight: root.clientHeight,
                    scrollWidth: root.scrollWidth, fontSize: parseFloat(style.fontSize),
                    textLineBoxes: range.getClientRects().length, outline
                };
            }""")
            interaction_results.append({
                "test": "focused RTL skip link remains usable at 400 percent text size in 320px viewport",
                "passed": zoom_400_geometry["fontSize"] >= skip_link_base_font_size * 3.99
                and zoom_400_geometry["textLineBoxes"] >= 3
                and zoom_400_geometry["left"] >= zoom_400_geometry["outline"]
                and zoom_400_geometry["right"] <= zoom_400_geometry["viewportWidth"] - zoom_400_geometry["outline"]
                and zoom_400_geometry["top"] >= zoom_400_geometry["outline"]
                and zoom_400_geometry["bottom"] <= zoom_400_geometry["viewportHeight"] - zoom_400_geometry["outline"]
                and zoom_400_geometry["scrollWidth"] == zoom_400_geometry["viewportWidth"],
                "detail": zoom_400_geometry,
            })
            keyboard_page.locator(".skiplink").evaluate("(node) => { node.style.fontSize = ''; node.style.lineHeight = ''; node.style.letterSpacing = ''; node.style.wordSpacing = ''; }")
            keyboard_page.keyboard.press("Enter")
            interaction_results.append({
                "test": "Enter on skip link navigates and moves focus to main",
                "passed": keyboard_page.evaluate(
                    "location.hash === '#main-content' && document.activeElement?.id === 'main-content'"
                ),
            })
            keyboard_page.emulate_media(forced_colors="active")
            keyboard_page.reload(wait_until="load")
            keyboard_page.keyboard.press("Tab")
            forced_focus = keyboard_page.locator(".skiplink").evaluate(
                "(node) => ({ focused: document.activeElement === node, outlineStyle: getComputedStyle(node).outlineStyle, outlineWidth: getComputedStyle(node).outlineWidth, outlineColor: getComputedStyle(node).outlineColor })"
            )
            interaction_results.append({
                "test": "skip link focus indicator remains visible in forced-colors mode",
                "passed": forced_focus["focused"]
                and forced_focus["outlineStyle"] == "solid"
                and forced_focus["outlineWidth"] == "3px"
                and forced_focus["outlineColor"] not in ("transparent", "rgba(0, 0, 0, 0)"),
            })
            keyboard_page.emulate_media(forced_colors="none", contrast="more")
            keyboard_page.reload(wait_until="load")
            keyboard_page.keyboard.press("Tab")
            high_contrast_focus = keyboard_page.locator(".skiplink").evaluate(
                "(node) => ({ focused: document.activeElement === node, outlineWidth: getComputedStyle(node).outlineWidth })"
            )
            interaction_results.append({
                "test": "skip link focus indicator widens in increased-contrast mode",
                "passed": high_contrast_focus["focused"]
                and high_contrast_focus["outlineWidth"] == "4px",
            })
            keyboard_page.emulate_media(
                forced_colors="active", contrast="more", reduced_motion="reduce"
            )
            keyboard_page.reload(wait_until="load")
            keyboard_page.keyboard.press("Tab")
            keyboard_page.wait_for_function(
                """() => {
                    const node = document.querySelector(".skiplink");
                    return node && getComputedStyle(node).insetBlockStart === "8px";
                }""",
                timeout=3000,
            )
            combined_accessibility = keyboard_page.evaluate("""() => {
                const node = document.querySelector(".skiplink");
                const style = getComputedStyle(node);
                const rootStyle = getComputedStyle(document.documentElement);
                const rect = node.getBoundingClientRect();
                const root = document.documentElement;
                return {
                    focused: document.activeElement === node,
                    outlineStyle: style.outlineStyle,
                    outlineWidth: parseFloat(style.outlineWidth),
                    outlineColor: style.outlineColor,
                    visible: rect.width > 0 && rect.height > 0 && rect.top >= 0,
                    scrollBehavior: rootStyle.scrollBehavior,
                    transitionDuration: parseFloat(rootStyle.transitionDuration) || 0,
                    animationDuration: parseFloat(rootStyle.animationDuration) || 0,
                    horizontalOverflow: root.scrollWidth > root.clientWidth
                };
            }""")
            interaction_results.append({
                "test": "skip link remains keyboard-visible with forced colors, increased contrast and reduced motion together",
                "passed": combined_accessibility["focused"]
                and combined_accessibility["outlineStyle"] == "solid"
                and combined_accessibility["outlineWidth"] >= 3
                and combined_accessibility["outlineColor"] not in ("transparent", "rgba(0, 0, 0, 0)")
                and combined_accessibility["visible"]
                and combined_accessibility["scrollBehavior"] == "auto"
                and combined_accessibility["transitionDuration"] <= 0.00002
                and combined_accessibility["animationDuration"] <= 0.00002
                and not combined_accessibility["horizontalOverflow"],
                "detail": combined_accessibility,
            })
            keyboard_page.emulate_media(
                forced_colors="none", contrast="no-preference", reduced_motion="no-preference"
            )
            keyboard_page.close()

            # Verify focus-indicator contrast on dark surfaces across control types.
            dark_focus_page = browser.new_page(viewport={"width": 800, "height": 640})
            dark_focus_page.goto(base_url + FIXTURE, wait_until="load")
            dark_focus_page.evaluate("""() => {
                document.body.innerHTML = '<main><section class="section dark" style="background:#111;color:#fff"><a href="#target">پیوند آزمایشی</a><button class="button" type="button">دکمه آزمایشی</button><details open><summary>خلاصه آزمایشی</summary></details><input aria-label="فیلد آزمایشی" value="متن"><input aria-label="فیلد نامعتبر" aria-invalid="true" value="خطا"><select aria-label="انتخاب آزمایشی"><option>گزینه</option></select><textarea aria-label="متن آزمایشی">متن</textarea></section></main>';
            }""")
            dark_focus_results = []
            for expected_tag in ("A", "BUTTON", "SUMMARY", "INPUT", "INPUT", "SELECT", "TEXTAREA"):
                dark_focus_page.keyboard.press("Tab")
                focus_data = dark_focus_page.evaluate("""() => {
                    const node = document.activeElement;
                    const outline = getComputedStyle(node);
                    const background = getComputedStyle(node.parentElement.closest(".dark")).backgroundColor;
                    const parse = value => value.match(/[\\d.]+/g).slice(0, 3).map(Number);
                    const luminance = value => {
                        const channels = parse(value).map(channel => {
                            const normalized = channel / 255;
                            return normalized <= 0.04045 ? normalized / 12.92 : ((normalized + 0.055) / 1.055) ** 2.4;
                        });
                        return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
                    };
                    const values = [luminance(outline.outlineColor), luminance(background)].sort((a,b) => b-a);
                    return {
                        tag: node.tagName,
                        focusVisible: node.matches(":focus-visible"),
                        outlineStyle: outline.outlineStyle,
                        outlineWidth: parseFloat(outline.outlineWidth),
                        outlineColor: outline.outlineColor,
                        background,
                        contrast: (values[0] + 0.05) / (values[1] + 0.05)
                    };
                }""")
                dark_focus_results.append({
                    "test": "dark-surface focus indicator contrast for " + expected_tag.lower() + " #" + str(len(dark_focus_results) + 1),
                    "passed": focus_data["tag"] == expected_tag
                    and focus_data["focusVisible"]
                    and focus_data["outlineStyle"] == "solid"
                    and focus_data["outlineWidth"] >= 2
                    and focus_data["contrast"] >= 3,
                    "detail": focus_data,
                })
            interaction_results.extend(dark_focus_results)
            dark_focus_page.close()

            # Emulate the operating-system reduced-motion preference.
            page.emulate_media(reduced_motion="reduce")
            reduced_motion = page.evaluate("""() => {
                const style = getComputedStyle(document.documentElement);
                return {
                    preference: matchMedia('(prefers-reduced-motion: reduce)').matches,
                    scrollBehavior: style.scrollBehavior,
                    transitionDuration: parseFloat(style.transitionDuration) || 0,
                    animationDuration: parseFloat(style.animationDuration) || 0,
                };
            }""")
            interaction_results.append({
                "test": "reduced-motion preference disables smooth scrolling and minimizes motion",
                "passed": reduced_motion["preference"]
                and reduced_motion["scrollBehavior"] == "auto"
                and reduced_motion["transitionDuration"] <= 0.00002
                and reduced_motion["animationDuration"] <= 0.00002,
            })
            page.emulate_media(reduced_motion="no-preference")
            page.emulate_media(forced_colors="active")
            forced_form_controls = page.evaluate("""() => {
                const field = document.querySelector('#form-name');
                const button = document.querySelector('#form-a11y-fixture button[type="submit"]');
                const fieldStyle = field ? getComputedStyle(field) : null;
                const buttonStyle = button ? getComputedStyle(button) : null;
                return {
                    fieldPresent: !!fieldStyle,
                    fieldBorderVisible: !!fieldStyle && fieldStyle.borderTopStyle !== 'none'
                        && parseFloat(fieldStyle.borderTopWidth) >= 1,
                    fieldTextVisible: !!fieldStyle && fieldStyle.color !== 'rgba(0, 0, 0, 0)',
                    fieldBackgroundVisible: !!fieldStyle && fieldStyle.backgroundColor !== 'rgba(0, 0, 0, 0)',
                    buttonBorderVisible: !!buttonStyle && buttonStyle.borderTopStyle !== 'none'
                        && parseFloat(buttonStyle.borderTopWidth) >= 1
                };
            }""")
            for key, description in (
                ("fieldPresent", "form field remains available in forced-colors mode"),
                ("fieldBorderVisible", "form field border remains visible in forced-colors mode"),
                ("fieldTextVisible", "form field text color remains defined in forced-colors mode"),
                ("fieldBackgroundVisible", "form field background remains defined in forced-colors mode"),
                ("buttonBorderVisible", "submit button border remains visible in forced-colors mode"),
            ):
                interaction_results.append({
                    "test": description,
                    "passed": bool(forced_form_controls[key]),
                })
            forced_form_focus = page.locator('#form-a11y-fixture button[type="submit"]').evaluate("""node => {
                node.focus();
                const style = getComputedStyle(node);
                return {
                    focused: document.activeElement === node,
                    outlineVisible: style.outlineStyle === 'solid'
                        && style.outlineColor !== 'transparent'
                        && parseFloat(style.outlineWidth) >= 3
                };
            }""")
            interaction_results.extend([
                {
                    "test": "submit button receives focus in forced-colors mode",
                    "passed": forced_form_focus["focused"],
                },
                {
                    "test": "submit button focus outline is visible in forced-colors mode",
                    "passed": forced_form_focus["outlineVisible"],
                },
            ])

            page.emulate_media(forced_colors="none", contrast="more")
            increased_form_contrast = page.evaluate("""() => {
                const field = document.querySelector('#form-name');
                const button = document.querySelector('#form-a11y-fixture button[type="submit"]');
                field?.focus();
                const fieldStyle = field ? getComputedStyle(field) : null;
                button?.focus();
                const buttonStyle = button ? getComputedStyle(button) : null;
                return {
                    fieldBorder: fieldStyle ? parseFloat(fieldStyle.borderTopWidth) : 0,
                    buttonOutline: buttonStyle ? parseFloat(buttonStyle.outlineWidth) : 0
                };
            }""")
            interaction_results.extend([
                {
                    "test": "form field border widens in increased-contrast mode",
                    "passed": increased_form_contrast["fieldBorder"] >= 2,
                    "detail": increased_form_contrast,
                },
                {
                    "test": "submit button focus outline widens in increased-contrast mode",
                    "passed": increased_form_contrast["buttonOutline"] >= 4,
                    "detail": increased_form_contrast,
                },
            ])
            page.emulate_media(forced_colors="none", contrast="no-preference")
            interaction_results.append({
                "test": "reduced-motion emulation can be restored",
                "passed": not page.evaluate(
                    "matchMedia('(prefers-reduced-motion: reduce)').matches"
                ),
            })

            history_page = browser.new_page(viewport={"width": 1024, "height": 720})
            history_page.goto(base_url + FIXTURE, wait_until="load")
            history_page.locator('nav[aria-label="منوی اول"] a[href="#test-target"]').first.click()
            history_page.wait_for_function("location.hash === '#test-target'", timeout=5000)
            history_page.wait_for_function("""() => {
                const rect = document.getElementById('test-target')?.getBoundingClientRect();
                return !!rect && rect.bottom > 0 && rect.top < innerHeight;
            }""", timeout=5000)
            fragment_navigation = history_page.evaluate("""() => ({
                hash: location.hash,
                targetExists: !!document.getElementById('test-target'),
                targetVisible: (() => {
                    const rect = document.getElementById('test-target')?.getBoundingClientRect();
                    return !!rect && rect.bottom > 0 && rect.top < innerHeight;
                })()
            })""")
            history_page.go_back(wait_until="commit")
            history_page.wait_for_function("location.hash === ''")
            back_restored = history_page.evaluate("location.hash === ''")
            history_page.go_forward(wait_until="commit")
            history_page.wait_for_function("location.hash === '#test-target'")
            forward_restored = history_page.evaluate("location.hash === '#test-target'")
            history_page.reload(wait_until="load")
            history_page.evaluate("() => document.fonts.ready")
            history_page.wait_for_function("""() => location.hash === '#test-target'
                && !!document.getElementById('test-target')""")
            reload_preserved = history_page.evaluate("""() => ({
                hash: location.hash,
                targetExists: !!document.getElementById('test-target')
            })""")
            interaction_results.extend([
                {
                    "test": "fragment link updates URL and brings its target into view",
                    "passed": fragment_navigation["hash"] == "#test-target"
                    and fragment_navigation["targetExists"]
                    and fragment_navigation["targetVisible"],
                    "detail": fragment_navigation,
                },
                {
                    "test": "browser Back restores the page before fragment navigation",
                    "passed": back_restored,
                },
                {
                    "test": "browser Forward restores fragment navigation",
                    "passed": forward_restored,
                },
                {
                    "test": "reloading a fragment URL preserves its target reference",
                    "passed": reload_preserved["hash"] == "#test-target"
                    and reload_preserved["targetExists"],
                    "detail": reload_preserved,
                },
            ])
            history_page.close()

            repeat_init_page = browser.new_page(viewport={"width": 390, "height": 844})
            repeat_init_page.goto(base_url + FIXTURE, wait_until="load")
            repeat_init_page.evaluate("""() => new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = '../js/mother.js';
                script.onload = resolve;
                script.onerror = reject;
                document.head.append(script);
            })""")
            repeat_init_page.locator("#menu-one-toggle").click()
            first_activation = repeat_init_page.locator("#menu-one-toggle").get_attribute("aria-expanded")
            repeat_init_page.locator("#menu-one-toggle").click()
            second_activation = repeat_init_page.locator("#menu-one-toggle").get_attribute("aria-expanded")
            interaction_results.extend([
                {
                    "test": "loading the shared UI script twice does not duplicate menu activation",
                    "passed": first_activation == "true" and second_activation == "false",
                    "detail": {"firstActivation": first_activation, "secondActivation": second_activation},
                },
            ])
            repeat_init_page.close()

            smoke_results: list[dict[str, object]] = []
            expected_fixtures = (
                (
                    "/theme/tests/mother-css-test.html",
                    "آزمایش هسته عمومی رابط کاربری",
                    2,
                ),
                (
                    "/theme/tests/mother-page-integration.html",
                    "الگوی اتصال صفحه به هسته عمومی",
                    1,
                ),
                (
                    "/theme/1-new.html",
                    "آکام‌پک | تولید فیلم‌های بسته‌بندی",
                    1,
                ),
                (
                    "/theme/50.html",
                    "درباره آکام‌پک | تولید فیلم‌های بسته‌بندی",
                    1,
                ),
            )
            for fixture, expected_title, expected_menus in expected_fixtures:
                response = page.goto(base_url + fixture, wait_until="load", timeout=30000)
                smoke_results.append(page.evaluate(
                    """(expected) => {
                        const stylesheet = [...document.querySelectorAll('link[rel="stylesheet"]')]
                            .some(link => new URL(link.href).pathname.endsWith("/mother.css") &&
                                [...document.styleSheets].some(sheet => sheet.href === link.href));
                        const rtlStylesheet = [...document.querySelectorAll('link[rel="stylesheet"]')]
                            .some(link => new URL(link.href).pathname.endsWith("/rtl.css") &&
                                [...document.styleSheets].some(sheet => sheet.href === link.href));
                        const script = [...document.querySelectorAll("script[src]")]
                            .some(node => new URL(node.src).pathname.endsWith("/mother.js"));
                        const readyMenus = document.querySelectorAll('[data-ui-menu-toggle][data-ui-menu-ready="true"]').length;
                        return {
                            fixture: expected.path,
                            httpStatus: expected.status,
                            title: document.title,
                            expectedTitle: expected.title,
                            titleValid: document.title === expected.title,
                            bodyPresent: document.body !== null,
                            language: document.documentElement.lang,
                            direction: document.documentElement.dir,
                            mainCount: document.querySelectorAll("main").length,
                            headingCount: document.querySelectorAll("main h1").length,
                            stylesheetLoaded: stylesheet,
                            rtlStylesheetLoaded: rtlStylesheet,
                            scriptPresent: script,
                            coreReady: document.documentElement.getAttribute("data-ui-core-ready") === "true",
                            readyMenus,
                            expectedMenus: expected.menus,
                            menusValid: readyMenus === expected.menus,
                            headingFont: document.querySelector("main h1")
                                ? getComputedStyle(document.querySelector("main h1")).fontFamily.toLowerCase()
                                : "",
                            headingSize: document.querySelector("main h1")
                                ? parseFloat(getComputedStyle(document.querySelector("main h1")).fontSize)
                                : 0,
                            bodyFont: getComputedStyle(document.body).fontFamily.toLowerCase(),
                            fontFaces: [...document.fonts].map(face => ({
                                family: face.family.replaceAll('"', "").toLowerCase(),
                                weight: face.weight,
                                status: face.status
                            })),
                            scrollBehavior: getComputedStyle(document.documentElement).scrollBehavior,
                            anchorTargetScrollMargin: parseFloat(getComputedStyle(document.querySelector("main [id]")).scrollMarginBlockStart),
                            cardColumns: document.querySelector(".cardgrid.card-style1")
                                ? getComputedStyle(document.querySelector(".cardgrid.card-style1")).gridTemplateColumns.split(" ").length
                                : 0,
                            countryFlags: document.querySelectorAll(".mapboxtags img").length,
                            featureCards: document.querySelectorAll("main #specifications article.card").length,
                            mapPins: [...document.querySelectorAll(".mappin")].map(node => ({
                                name: node.dataset.country || "",
                                x: Math.round(parseFloat(getComputedStyle(node).left) /
                                    node.parentElement.clientWidth * 100),
                                y: Math.round(parseFloat(getComputedStyle(node).top) /
                                    node.parentElement.clientHeight * 100)
                            }))
                        };
                    }""",
                    {
                        "path": fixture,
                        "status": response.status if response else None,
                        "title": expected_title,
                        "menus": expected_menus,
                    },
                ))

            page.goto(base_url + "/theme/1-new.html", wait_until="load", timeout=30000)
            page.evaluate("""async () => {
                await Promise.allSettled([
                    document.fonts.load('400 16px "Dana"', "بسته‌بندی آکام‌پک"),
                    document.fonts.load('700 29px "Yekan Bakh"', "بسته‌بندی آکام‌پک"),
                    document.fonts.load('400 16px "Dana"', "تغليف المنتجات"),
                    document.fonts.load('700 29px "Yekan Bakh"', "تغليف المنتجات")
                ]);
            }""")
            homepage_typography = []
            for width in (360, 768, 1024, 1440):
                page.set_viewport_size({"width": width, "height": 900})
                homepage_typography.append(page.evaluate("""() => {
                    const h1 = document.querySelector("main h1");
                    const h2 = document.querySelector("main h2");
                    const body = document.body;
                    return {
                        width: document.documentElement.clientWidth,
                        h1: h1 ? parseFloat(getComputedStyle(h1).fontSize) : 0,
                        h2: h2 ? parseFloat(getComputedStyle(h2).fontSize) : 0,
                        body: parseFloat(getComputedStyle(body).fontSize),
                        headingFont: h1 ? getComputedStyle(h1).fontFamily.toLowerCase() : "",
                        bodyFont: getComputedStyle(body).fontFamily.toLowerCase(),
                        horizontalOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1
                    };
                }"""))
            homepage_typography_passed = (
                [item["width"] for item in homepage_typography] == [360, 768, 1024, 1440]
                and all(
                    25 <= item["h1"] <= 29
                    and 21 <= item["h2"] <= 26
                    and 15 <= item["body"] <= 16
                    and "yekan bakh" in item["headingFont"]
                    and "dana" in item["bodyFont"]
                    and not item["horizontalOverflow"]
                    for item in homepage_typography
                )
            )
            homepage_button_consistency = []
            for width in (390, 1440):
                page.set_viewport_size({"width": width, "height": 900})
                homepage_button_consistency.append(page.evaluate("""() => {
                    const buttons = [...document.querySelectorAll("main .button, header .button")];
                    const values = buttons.map(button => {
                        const style = getComputedStyle(button);
                        return {
                            fontSize: style.fontSize,
                            fontWeight: style.fontWeight,
                            minHeight: style.minHeight,
                            paddingTop: style.paddingTop,
                            paddingBottom: style.paddingBottom,
                            paddingLeft: style.paddingLeft,
                            paddingRight: style.paddingRight
                        };
                    });
                    const same = values.length > 0 && values.every(value =>
                        Object.keys(values[0]).every(key => value[key] === values[0][key])
                    );
                    return {
                        width: document.documentElement.clientWidth,
                        count: buttons.length,
                        values,
                        same,
                        typographyValid: values.length > 0 && values.every(value =>
                            value.fontSize === "12px" && value.fontWeight === "600"
                        ),
                        passed: same && values.every(value =>
                            value.fontSize === "12px" && value.fontWeight === "600"
                        )
                    };
                }"""))
            homepage_button_consistency_passed = (
                [item["width"] for item in homepage_button_consistency] == [390, 1440]
                and all(item["passed"] for item in homepage_button_consistency)
            )
            homepage_font_coverage = page.evaluate("""() => {
                const faces = [...document.fonts];
                const loaded = family => faces.some(face =>
                    face.family.replaceAll('"', "").toLowerCase() === family.toLowerCase()
                    && face.status === "loaded"
                );
                return {
                    danaLoaded: loaded("Dana"),
                    yekanLoaded: loaded("Yekan Bakh"),
                    danaCheck: document.fonts.check('400 16px "Dana"', "بسته‌بندی آکام‌پک"),
                    yekanCheck: document.fonts.check('700 29px "Yekan Bakh"', "بسته‌بندی آکام‌پک"),
                    danaArabicCheck: document.fonts.check('400 16px "Dana"', "تغليف المنتجات"),
                    yekanArabicCheck: document.fonts.check('700 29px "Yekan Bakh"', "تغليف المنتجات")
                };
            }""")
            homepage_font_coverage["passed"] = all(homepage_font_coverage.values())
            no_script_page = browser.new_page(
                viewport={"width": 390, "height": 844},
                java_script_enabled=False,
            )
            no_script_page.goto(base_url + "/theme/1-new.html", wait_until="load", timeout=30000)
            no_script_reveal = no_script_page.evaluate("""() => {
                const items = [...document.querySelectorAll(".reveal")];
                return {
                    count: items.length,
                    visible: items.every(item => {
                        const style = getComputedStyle(item);
                        return style.opacity === "1" && style.visibility !== "hidden";
                    }),
                    pending: document.documentElement.hasAttribute("data-reveal-ready") ? 1 : 0
                };
            }""")
            no_script_reveal["passed"] = no_script_reveal["count"] > 0 and no_script_reveal["visible"] and no_script_reveal["pending"] == 0
            no_script_page.close()
            reduced_motion_page = browser.new_page(viewport={"width": 390, "height": 844})
            reduced_motion_page.emulate_media(reduced_motion="reduce")
            reduced_motion_page.goto(base_url + "/theme/1-new.html", wait_until="load", timeout=30000)
            reduced_motion_page.wait_for_function("""() =>
                document.documentElement.hasAttribute("data-reveal-ready") &&
                [...document.querySelectorAll(".reveal")].length > 0 &&
                [...document.querySelectorAll(".reveal")].every(item => item.classList.contains("visible"))
            """, timeout=5000)
            reduced_motion_runtime = reduced_motion_page.evaluate("""() => {
                const items = [...document.querySelectorAll(".reveal")];
                const root = getComputedStyle(document.documentElement);
                return {
                    reduced: matchMedia("(prefers-reduced-motion: reduce)").matches,
                    count: items.length,
                    visible: items.every(item => Number(getComputedStyle(item).opacity) > 0.99),
                    ready: document.documentElement.hasAttribute("data-reveal-ready"),
                    transitions: items.map(item => getComputedStyle(item).transitionDuration),
                    scrollBehavior: root.scrollBehavior
                };
            }""")
            reduced_motion_runtime["passed"] = (
                reduced_motion_runtime["reduced"] and reduced_motion_runtime["count"] > 0
                and reduced_motion_runtime["visible"] and reduced_motion_runtime["ready"]
                and all(all(float(part.strip().removesuffix("s")) <= 0.001
                    for part in value.split(",")) for value in reduced_motion_runtime["transitions"])
                and reduced_motion_runtime["scrollBehavior"] == "auto"
            )
            reduced_motion_page.close()
            reveal_page = browser.new_page(viewport={"width": 390, "height": 844})
            reveal_page.goto(base_url + "/theme/1-new.html", wait_until="load", timeout=30000)
            reveal_page.evaluate("() => document.fonts.ready")
            reveal_items = reveal_page.locator(".reveal")
            reveal_count = reveal_items.count()
            reveal_image_count = reveal_items.evaluate_all("items => items.filter(item => item.querySelector('img')).length")
            for reveal_index in range(reveal_count):
                reveal_item = reveal_items.nth(reveal_index)
                reveal_item.scroll_into_view_if_needed()
                reveal_page.wait_for_function("""index => {
                    const items = [...document.querySelectorAll(".reveal")];
                    return items[index]?.classList.contains("visible") === true;
                }""", arg=reveal_index, timeout=5000)
            reveal_progressive = reveal_page.evaluate("""() => {
                const items = [...document.querySelectorAll(".reveal")];
                return {
                    count: items.length,
                    images: items.filter(item => item.querySelector("img")).length,
                    allVisible: items.every(item => item.classList.contains("visible")
                        && Number(getComputedStyle(item).opacity) > 0.99),
                    ready: document.documentElement.hasAttribute("data-reveal-ready"),
                    transitions: items.map(item => getComputedStyle(item).transitionDuration)
                };
            }""")
            reveal_progressive["passed"] = (
                reveal_count > 0 and reveal_image_count > 0
                and reveal_progressive["count"] == reveal_count
                and reveal_progressive["images"] == reveal_image_count
                and reveal_progressive["allVisible"] and reveal_progressive["ready"]
                and all(value != "0s" for value in reveal_progressive["transitions"])
            )
            reveal_page.close()
            homepage_controls = page.evaluate("""() => {
                const controls = [...document.querySelectorAll(
                    'a[href], button, input:not([type="hidden"]), select, textarea, summary'
                )];
                const visible = controls.filter(node => {
                    const style = getComputedStyle(node);
                    const rect = node.getBoundingClientRect();
                    return style.display !== "none" && style.visibility !== "hidden"
                        && rect.width > 0 && rect.height > 0;
                });
                return visible.map(node => {
                    const labelledBy = (node.getAttribute("aria-labelledby") || "")
                        .split(/\\s+/).filter(Boolean)
                        .map(id => document.getElementById(id)?.innerText || "")
                        .join(" ").trim();
                    const explicitLabels = node.labels
                        ? [...node.labels].map(label => label.innerText || label.textContent || "").join(" ").trim()
                        : "";
                    const imageAlt = [...node.querySelectorAll("img[alt]")]
                        .map(img => img.alt).filter(Boolean).join(" ").trim();
                    const text = (node.innerText || node.textContent || "").trim().replace(/\\s+/g, " ");
                    const accessibleName = (
                        node.getAttribute("aria-label") || labelledBy || explicitLabels
                        || text || imageAlt || node.getAttribute("title") || ""
                    ).trim();
                    return {
                        tag: node.tagName.toLowerCase(),
                        text,
                        label: node.getAttribute("aria-label") || "",
                        title: node.getAttribute("title") || "",
                        imageAlt,
                        accessibleName,
                        hasAccessibleName: !!accessibleName
                    };
                });
            }""")
            homepage_names = {
                "controls": homepage_controls,
                "passed": bool(homepage_controls) and all(
                    item["hasAccessibleName"] for item in homepage_controls
                ),
            }

            homepage_images = page.evaluate("""() => {
                const images = [...document.querySelectorAll("main img")];
                const genericAlt = new Set(["تصویر نمونه محصول", "تصویر مرجع فیلم بسته‌بندی", "تصویر"]);
                return {
                    count: images.length,
                    missingAlt: images.filter(image => !image.hasAttribute("alt") || !image.alt.trim())
                        .map(image => image.getAttribute("src") || ""),
                    genericAlt: images.filter(image => genericAlt.has(image.alt.trim()))
                        .map(image => ({ src: image.getAttribute("src") || "", alt: image.alt })),
                    passed: images.length > 0
                        && images.every(image => image.hasAttribute("alt") && image.alt.trim())
                        && !images.some(image => genericAlt.has(image.alt.trim()))
                };
            }""")
            homepage_image_layout = page.evaluate("""async () => {
                const images = [...document.querySelectorAll("main img")];
                const before = images.map(image => {
                    const rect = image.getBoundingClientRect();
                    return { x: rect.x, y: rect.y, width: rect.width, height: rect.height };
                });
                await Promise.allSettled(images.map(image => image.decode()));
                const after = images.map(image => {
                    const rect = image.getBoundingClientRect();
                    return { x: rect.x, y: rect.y, width: rect.width, height: rect.height };
                });
                const stable = before.every((rect, index) =>
                    ["x", "y", "width", "height"].every(key => Math.abs(rect[key] - after[index][key]) < 1)
                );
                const loaded = images.length > 0 && images.every(image =>
                    image.complete && image.naturalWidth > 0 && image.naturalHeight > 0
                );
                const hero = document.querySelector(".hero");
                const heroImage = document.querySelector(".hero .media");
                const map = document.querySelector(".mapboxmap");
                const media = [...document.querySelectorAll(".imageboxmedia")];
                const heroRect = hero?.getBoundingClientRect();
                const heroImageRect = heroImage?.getBoundingClientRect();
                const mapRect = map?.getBoundingClientRect();
                const reserved = !!heroRect && heroRect.height >= 570
                    && !!heroImageRect && Math.abs(heroRect.width - heroImageRect.width) < 1
                    && Math.abs(heroRect.height - heroImageRect.height) < 1
                    && getComputedStyle(heroImage).objectFit === "cover"
                    && !!mapRect && mapRect.height > 0
                    && Math.abs(mapRect.width / mapRect.height - 1774 / 900) < 0.03
                    && media.length > 0
                    && media.every(box => {
                        const rect = box.getBoundingClientRect();
                        return rect.width > 0 && rect.height > 0
                            && [...box.querySelectorAll("img")].every(image => {
                                const imageRect = image.getBoundingClientRect();
                                return imageRect.width > 0 && imageRect.height > 0
                                    && getComputedStyle(image).objectFit === "cover";
                            });
                    });
                return { count: images.length, loaded, stable, reserved, before, after,
                    passed: loaded && stable && reserved };
            }""")
            homepage_image_priority = page.evaluate("""() => {
                const hero = document.querySelector(".hero .media");
                const contentImages = [...document.querySelectorAll("main img")].filter(image => image !== hero);
                return {
                    hero: hero ? {
                        loading: hero.getAttribute("loading") || "auto",
                        fetchpriority: hero.getAttribute("fetchpriority") || "auto",
                        decoding: hero.getAttribute("decoding") || "auto"
                    } : null,
                    deferredCount: contentImages.length,
                    deferred: contentImages.every(image => image.getAttribute("loading") === "lazy"),
                    passed: !!hero
                        && hero.getAttribute("loading") === "eager"
                        && hero.getAttribute("fetchpriority") === "high"
                        && hero.getAttribute("decoding") === "async"
                        && contentImages.length > 0
                        && contentImages.every(image => image.getAttribute("loading") === "lazy")
                };
            }""")
            homepage_stability = page.evaluate("""() => {
                const images = [...document.querySelectorAll("main img")];
                const metrics = window.__uiPerfMetrics || {};
                const cls = typeof metrics.cls === "number" ? metrics.cls : null;
                return {
                    imageCount: images.length,
                    imageBoxesStable: images.every(image => {
                        const rect = image.getBoundingClientRect();
                        return rect.width > 0 && rect.height > 0;
                    }),
                    cls,
                    clsSupported: typeof cls === "number",
                    passed: images.length > 0
                        && images.every(image => image.complete && image.naturalWidth > 0)
                        && (cls === null || cls < 0.1)
                };
            }""")
            homepage_image_responsive = []
            for width in (390, 768, 1440):
                page.set_viewport_size({"width": width, "height": 900})
                homepage_image_responsive.append(page.evaluate("""() => {
                    const hero = document.querySelector(".hero");
                    const heroImage = document.querySelector(".hero .media");
                    const map = document.querySelector(".mapboxmap");
                    const mapImage = document.querySelector(".mapboximage");
                    const productImages = [...document.querySelectorAll(".imageboxmedia img")];
                    const heroRect = hero?.getBoundingClientRect();
                    const heroImageRect = heroImage?.getBoundingClientRect();
                    const mapRect = map?.getBoundingClientRect();
                    return {
                        width: document.documentElement.clientWidth,
                        heroFit: heroImage ? getComputedStyle(heroImage).objectFit : "",
                        heroBoundsMatch: !!heroRect && !!heroImageRect
                            && Math.abs(heroRect.width - heroImageRect.width) < 1
                            && Math.abs(heroRect.height - heroImageRect.height) < 1,
                        mapFit: mapImage ? getComputedStyle(mapImage).objectFit : "",
                        mapRatio: mapRect ? mapRect.width / mapRect.height : 0,
                        productImagesFit: productImages.length > 0
                            && productImages.every(image => {
                                const rect = image.getBoundingClientRect();
                                return rect.width > 0 && rect.height > 0
                                    && getComputedStyle(image).objectFit === "cover";
                            })
                    };
                }"""))
            homepage_image_responsive_passed = all(
                item["heroFit"] == "cover"
                and item["heroBoundsMatch"]
                and item["mapFit"] == "contain"
                and abs(item["mapRatio"] - 1774 / 900) < 0.03
                and item["productImagesFit"]
                for item in homepage_image_responsive
            )
            homepage_control_states = page.evaluate("""() => {
                const heroButton = document.querySelector(".hero .button");
                const navLink = document.querySelector("#primary-nav a");
                if (!heroButton || !navLink) return { passed: false, reason: "missing hero or navigation control" };
                const read = element => {
                    const style = getComputedStyle(element);
                    return {
                        color: style.color,
                        background: style.backgroundColor,
                        outlineStyle: style.outlineStyle,
                        outlineWidth: style.outlineWidth,
                        outlineColor: style.outlineColor,
                        boxShadow: style.boxShadow
                    };
                };
                const heroNormal = read(heroButton);
                heroButton.focus();
                const heroFocus = read(heroButton);
                const heroFocusVisible = heroButton.matches(":focus-visible");
                heroButton.blur();
                navLink.focus();
                const navFocus = read(navLink);
                const navFocusVisible = navLink.matches(":focus-visible");
                navLink.blur();
                return {
                    heroNormal, heroFocus, heroFocusVisible, navFocus, navFocusVisible,
                    passed: heroNormal.background === "rgb(234, 241, 246)"
                        && heroNormal.color === "rgb(23, 54, 79)"
                        && heroFocusVisible && heroFocus.outlineStyle !== "none"
                        && parseFloat(heroFocus.outlineWidth) >= 3
                        && heroFocus.outlineColor === "rgb(255, 255, 255)"
                        && navFocusVisible && navFocus.outlineStyle !== "none"
                        && parseFloat(navFocus.outlineWidth) >= 3
                        && navFocus.outlineColor === "rgb(7, 86, 165)"
                        && navFocus.boxShadow !== "none"
                };
            }""")
            homepage_disabled_controls = page.evaluate("""() => {
                const host = document.querySelector(".hero .content");
                if (!host) return { passed: false, reason: "missing hero content" };
                const native = document.createElement("button");
                native.className = "button light";
                native.type = "button";
                native.disabled = true;
                native.dataset.testDisabled = "native";
                native.textContent = "Disabled";
                const aria = document.createElement("button");
                aria.className = "button light";
                aria.type = "button";
                aria.dataset.testDisabled = "aria";
                aria.setAttribute("aria-disabled", "true");
                aria.textContent = "Unavailable";
                host.append(native, aria);
                const read = element => {
                    const style = getComputedStyle(element);
                    return {
                        background: style.backgroundColor,
                        color: style.color,
                        opacity: style.opacity,
                        cursor: style.cursor,
                        transitionDuration: style.transitionDuration,
                        transform: style.transform
                    };
                };
                return {
                    native: read(native),
                    aria: read(aria),
                    nativeDisabled: native.disabled,
                    ariaDisabled: aria.getAttribute("aria-disabled")
                };
            }""")
            page.locator('[data-test-disabled="native"]').hover(force=True)
            page.locator('[data-test-disabled="aria"]').hover()
            page.mouse.down()
            homepage_disabled_hover = page.evaluate("""() => {
                const aria = document.querySelector('[data-test-disabled="aria"]');
                if (!aria) return { passed: false, reason: "missing aria-disabled test control" };
                const style = getComputedStyle(aria);
                const result = {
                    background: style.backgroundColor,
                    color: style.color,
                    opacity: style.opacity,
                    cursor: style.cursor,
                    transform: style.transform,
                    hovered: aria.matches(":hover"),
                    active: aria.matches(":active")
                };
                document.querySelectorAll("[data-test-disabled]").forEach(element => element.remove());
                return result;
            }""")
            page.mouse.up()
            homepage_disabled_controls["passed"] = (
                homepage_disabled_controls.get("nativeDisabled") is True
                and homepage_disabled_controls.get("ariaDisabled") == "true"
                and all(
                    item["background"] == "rgb(234, 241, 246)"
                    and item["color"] == "rgb(23, 54, 79)"
                    and item["opacity"] == "0.58"
                    and item["cursor"] == "not-allowed"
                    and item["transitionDuration"] == "0s"
                    and item["transform"] == "none"
                    for item in [homepage_disabled_controls["native"], homepage_disabled_controls["aria"]]
                )
                and homepage_disabled_hover["background"] == "rgb(234, 241, 246)"
                and homepage_disabled_hover["color"] == "rgb(23, 54, 79)"
                and homepage_disabled_hover["opacity"] == "0.58"
                and homepage_disabled_hover["cursor"] == "not-allowed"
                and homepage_disabled_hover["transform"] == "none"
                and homepage_disabled_hover["hovered"]
                and homepage_disabled_hover["active"]
            )
            hero_button_box = page.locator(".hero .button").bounding_box()
            if hero_button_box:
                page.mouse.move(
                    hero_button_box["x"] + hero_button_box["width"] / 2,
                    hero_button_box["y"] + hero_button_box["height"] / 2,
                )
            page.wait_for_function("""() => {
                const button = document.querySelector(".hero .button");
                if (!button || !button.matches(":hover")) return false;
                const style = getComputedStyle(button);
                return style.backgroundColor === "rgb(141, 187, 98)"
                    && style.color === "rgb(23, 54, 79)";
            }""", timeout=1500)
            homepage_hero_hover = page.evaluate("""() => {
                const button = document.querySelector(".hero .button");
                const style = getComputedStyle(button);
                return {
                    background: style.backgroundColor,
                    color: style.color,
                    hovered: button.matches(":hover"),
                    passed: button.matches(":hover")
                        && style.backgroundColor === "rgb(141, 187, 98)"
                        && style.color === "rgb(23, 54, 79)"
                };
            }""")
            homepage_hero_contrast = page.evaluate("""() => {
                const hero = document.querySelector(".hero.hero-style1");
                if (!hero) return { passed: false, reason: "missing hero preset" };
                const overlay = getComputedStyle(hero, "::after").backgroundImage;
                const colors = {
                    title: getComputedStyle(hero.querySelector(".title")).color,
                    text: getComputedStyle(hero.querySelector(".text")).color,
                    eyebrow: getComputedStyle(hero.querySelector(".eyebrow")).color
                };
                const rgb = value => value.match(/[\\d.]+/g)?.slice(0, 3).map(Number) || [];
                const luminance = value => {
                    const channels = rgb(value).map(channel => {
                        const normalized = channel / 255;
                        return normalized <= 0.04045 ? normalized / 12.92 : ((normalized + 0.055) / 1.055) ** 2.4;
                    });
                    return channels.length === 3
                        ? channels[0] * 0.2126 + channels[1] * 0.7152 + channels[2] * 0.0722
                        : 1;
                };
                const background = "rgb(7, 34, 46)";
                const base = luminance(background);
                const ratios = Object.fromEntries(Object.entries(colors).map(([key, value]) => {
                    const foreground = luminance(value);
                    return [key, (Math.max(base, foreground) + 0.05) / (Math.min(base, foreground) + 0.05)];
                }));
                const overlayStrength = overlay.includes("linear-gradient") && /rgba?\([^)]*,\s*0\.9[0-9]\)/.test(overlay) && /rgba?\(0,\s*0,\s*0,\s*0\)\s+9[0-9]%/.test(overlay);
                const readable = Object.values(ratios).every(ratio => ratio >= 4.5);
                return { overlay, colors, ratios, overlayStrength, readable, passed: overlayStrength && readable };
            }""")
            page.set_viewport_size({"width": 390, "height": 844})
            homepage_navigation_real = {
                "mobileOpen": False,
                "escapeClosesAndRestoresFocus": False,
                "fragmentNavigationClosesMenu": False,
                "fragmentOffsetRespected": False,
                "smoothScroll": False,
                "footerFragmentScrolls": False,
                "brandReturnsToTop": False,
                "resizeClosesMenu": False,
            }
            real_menu_toggle = page.locator('[data-ui-menu-toggle][aria-controls="primary-nav"]')
            real_menu_panel = page.locator("#primary-nav")
            real_menu_toggle.click()
            page.wait_for_function(
                """() => document.querySelector('[data-ui-menu-toggle][aria-controls="primary-nav"]')
                    ?.getAttribute("aria-expanded") === "true" """,
                timeout=3000,
            )
            homepage_navigation_real["mobileOpen"] = (
                real_menu_toggle.get_attribute("aria-expanded") == "true"
                and real_menu_panel.get_attribute("data-ui-open") == "true"
            )
            page.keyboard.press("Escape")
            page.wait_for_function(
                """() => document.querySelector('[data-ui-menu-toggle][aria-controls="primary-nav"]')
                    ?.getAttribute("aria-expanded") === "false" """,
                timeout=3000,
            )
            homepage_navigation_real["escapeClosesAndRestoresFocus"] = page.evaluate("""() => {
                const button = document.querySelector('[data-ui-menu-toggle][aria-controls="primary-nav"]');
                const panel = document.getElementById("primary-nav");
                return button?.getAttribute("aria-expanded") === "false"
                    && panel?.getAttribute("data-ui-open") === "false"
                    && document.activeElement === button;
            }""")
            real_menu_toggle.click()
            page.locator('#primary-nav a[href="#story"]').click()
            page.wait_for_function("() => location.hash === '#story'", timeout=3000)
            page.wait_for_function(
                """() => document.querySelector('[data-ui-menu-toggle][aria-controls="primary-nav"]')
                    ?.getAttribute("aria-expanded") === "false" """,
                timeout=3000,
            )
            page.wait_for_function("""() => {
                const rect = document.getElementById("story")?.getBoundingClientRect();
                return !!rect && rect.top >= 14 && rect.top <= 48;
            }""", timeout=5000)
            homepage_navigation_real["fragmentNavigationClosesMenu"] = (
                page.evaluate("""() => {
                    const button = document.querySelector('[data-ui-menu-toggle][aria-controls="primary-nav"]');
                    const panel = document.getElementById("primary-nav");
                    const target = document.getElementById("story");
                    const rect = target?.getBoundingClientRect();
                    return location.hash === "#story"
                        && button?.getAttribute("aria-expanded") === "false"
                        && panel?.getAttribute("data-ui-open") === "false"
                        && !!rect && rect.top < innerHeight && rect.bottom > 0;
                }""")
            )
            homepage_navigation_real["fragmentOffsetRespected"] = page.evaluate("""() => {
                const rect = document.getElementById("story")?.getBoundingClientRect();
                return !!rect && rect.top >= 14 && rect.top <= 48;
            }""")
            homepage_navigation_real["smoothScroll"] = page.evaluate(
                "() => getComputedStyle(document.documentElement).scrollBehavior === 'smooth'"
            )
            footer_product_link = page.locator('.footernav a[href="#imagebox-01"]')
            footer_product_link.scroll_into_view_if_needed()
            footer_product_link.click()
            page.wait_for_function("() => location.hash === '#imagebox-01'", timeout=3000)
            page.wait_for_function("""() => {
                const rect = document.getElementById("imagebox-01")?.getBoundingClientRect();
                return !!rect && rect.top < innerHeight && rect.bottom > 0;
            }""", timeout=5000)
            homepage_navigation_real["footerFragmentScrolls"] = page.evaluate("""() => {
                const target = document.getElementById("imagebox-01");
                const rect = target?.getBoundingClientRect();
                return !!rect && rect.top < innerHeight && rect.bottom > 0;
            }""")
            footer_brand_link = page.locator('footer .brand[href="#top"]')
            footer_brand_link.scroll_into_view_if_needed()
            footer_brand_link.click()
            page.wait_for_function("() => location.hash === '#top'", timeout=3000)
            page.wait_for_function("() => scrollY <= 2", timeout=3000)
            homepage_navigation_real["brandReturnsToTop"] = page.evaluate(
                "() => location.hash === '#top' && scrollY <= 2"
            )
            real_menu_toggle.click()
            page.set_viewport_size({"width": 800, "height": 900})
            page.wait_for_function(
                """() => document.querySelector('[data-ui-menu-toggle][aria-controls="primary-nav"]')
                    ?.getAttribute("aria-expanded") === "false" """,
                timeout=3000,
            )
            homepage_navigation_real["resizeClosesMenu"] = page.evaluate("""() => {
                const button = document.querySelector('[data-ui-menu-toggle][aria-controls="primary-nav"]');
                const panel = document.getElementById("primary-nav");
                return button?.getAttribute("aria-expanded") === "false"
                    && panel?.getAttribute("data-ui-open") === "false"
                    && getComputedStyle(panel).display !== "none";
            }""")
            homepage_navigation_real["passed"] = all(homepage_navigation_real.values())

            homepage_content_audit = page.evaluate("""() => {
                const main = document.querySelector("main");
                const nav = document.querySelector("#primary-nav");
                if (!main || !nav) return { passed: false, reason: "missing main or primary navigation" };
                const visibleCopy = document.body.cloneNode(true);
                visibleCopy.querySelectorAll("script, style, noscript").forEach(node => node.remove());
                const text = (visibleCopy.innerText || "").replace(/\\s+/g, " ").trim();
                const navLinks = [...nav.querySelectorAll("a[href^='#']")].map(link => ({
                    label: link.innerText.trim(),
                    href: link.getAttribute("href"),
                    targetExists: !!document.getElementById(link.getAttribute("href").slice(1))
                }));
                const productCopy = document.querySelector("#imagebox-01")?.innerText || "";
                const checks = {
                    noDecorativeLatin: !/[A-Za-z]/.test(text),
                    officialCompanyName: text.includes("گروه شرکت وطن گسترایرانیان پارسیان"),
                    productionStartYear: text.includes("۱۴۰۰"),
                    exactBrandTagline: text.includes("تجلی کیفیت، قدرت تولید و نگاه آینده‌نگر در صنعت بسته‌بندی"),
                    fourOfficialProductFamilies: ["فیلم استرچ", "فیلم شرینک", "فیلم پلی‌اتیلن", "فیلم استرچ سیلاژ"]
                        .every(name => productCopy.includes(name)),
                    polyethylenePrintabilityIsAnOption: productCopy.includes("قابلیت چاپ‌پذیری فیلم پلی‌اتیلن بر اساس سفارش"),
                    navigationTargetsExist: navLinks.length >= 4 && navLinks.every(link => link.targetExists),
                    productsNavigationPresent: navLinks.some(link => link.href === "#imagebox-01")
                };
                return { checks, navLinks, passed: Object.values(checks).every(Boolean) };
            }""")

            homepage_navigation = page.evaluate("""() => {
                const button = document.querySelector('[data-ui-menu-toggle][aria-controls="primary-nav"]');
                const panel = document.getElementById("primary-nav");
                const footer = document.querySelector(".footernav");
                if (!button || !panel || !footer) return { passed: false, reason: "missing navigation region" };
                const mobileButtonVisible = getComputedStyle(button).display !== "none";
                const footerVisible = getComputedStyle(footer).display !== "none"
                    && footer.getBoundingClientRect().height > 0;
                button.click();
                const opens = button.getAttribute("aria-expanded") === "true"
                    && panel.getAttribute("data-ui-open") === "true"
                    && getComputedStyle(panel).display !== "none";
                button.focus();
                document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true }));
                const escapeCloses = button.getAttribute("aria-expanded") === "false"
                    && panel.getAttribute("data-ui-open") === "false"
                    && document.activeElement === button;
                button.click();
                const link = panel.querySelector('a[href="#story"]');
                link?.click();
                const linkCloses = button.getAttribute("aria-expanded") === "false"
                    && panel.getAttribute("data-ui-open") === "false";
                button.click();
                document.querySelector("main")?.click();
                const outsideCloses = button.getAttribute("aria-expanded") === "false"
                    && panel.getAttribute("data-ui-open") === "false";
                return {
                    passed: footerVisible && opens && linkCloses && outsideCloses,
                    mobileButtonVisible, footerVisible, opens, escapeCloses, linkCloses, outsideCloses
                };
            }""")
            page.set_viewport_size({"width": 800, "height": 900})
            homepage_navigation["tablet"] = page.evaluate("""() => {
                const button = document.querySelector('[data-ui-menu-toggle][aria-controls="primary-nav"]');
                const panel = document.getElementById("primary-nav");
                const footer = document.querySelector(".footernav");
                return {
                    buttonHidden: !!button && getComputedStyle(button).display === "none",
                    navVisible: !!panel && getComputedStyle(panel).display !== "none"
                        && getComputedStyle(panel).position !== "absolute",
                    footerVisible: !!footer && getComputedStyle(footer).display !== "none"
                };
            }""")
            page.set_viewport_size({"width": 1024, "height": 900})
            homepage_navigation["desktop"] = page.evaluate("""() => {
                const button = document.querySelector('[data-ui-menu-toggle][aria-controls="primary-nav"]');
                const panel = document.getElementById("primary-nav");
                return {
                    buttonHidden: !!button && getComputedStyle(button).display === "none",
                    navVisible: !!panel && getComputedStyle(panel).display !== "none"
                        && getComputedStyle(panel).position !== "absolute"
                };
            }""")
            homepage_navigation["passed"] = (
                homepage_navigation["passed"]
                and homepage_navigation["tablet"]["buttonHidden"]
                and homepage_navigation["tablet"]["navVisible"]
                and homepage_navigation["tablet"]["footerVisible"]
                and homepage_navigation["desktop"]["buttonHidden"]
                and homepage_navigation["desktop"]["navVisible"]
            )

            homepage_keyboard_page = browser.new_page(viewport={"width": 1024, "height": 900})
            homepage_keyboard_page.goto(base_url + "/theme/1-new.html", wait_until="load", timeout=30000)
            homepage_keyboard_page.keyboard.press("Tab")
            homepage_keyboard_page.wait_for_function("""() => {
                const node = document.querySelector(".skiplink");
                const rect = node?.getBoundingClientRect();
                return !!node && !!rect && rect.top >= 0
                    && getComputedStyle(node).insetBlockStart === "8px";
            }""", timeout=3000)
            homepage_keyboard = homepage_keyboard_page.evaluate("""() => {
                const active = document.activeElement;
                const style = active ? getComputedStyle(active) : null;
                const rect = active ? active.getBoundingClientRect() : null;
                return {
                    tag: active?.tagName.toLowerCase() || "",
                    className: typeof active?.className === "string" ? active.className : "",
                    isSkipLink: !!active?.matches(".skiplink"),
                    focusVisible: !!active?.matches(":focus-visible"),
                    outlineStyle: style?.outlineStyle || "",
                    outlineWidth: style?.outlineWidth || "",
                    visible: !!rect && rect.width > 0 && rect.height > 0
                        && rect.bottom > 0 && rect.top < innerHeight
                };
            }""")
            homepage_keyboard["passed"] = (
                homepage_keyboard["isSkipLink"]
                and homepage_keyboard["focusVisible"]
                and homepage_keyboard["outlineStyle"] != "none"
                and homepage_keyboard["visible"]
            )
            homepage_keyboard_page.close()

            keyboard_nav_page = browser.new_page(viewport={"width": 390, "height": 844})
            keyboard_nav_page.goto(base_url + "/theme/1-new.html", wait_until="load", timeout=30000)
            keyboard_nav_page.keyboard.press("Tab")
            keyboard_nav_page.keyboard.press("Tab")
            keyboard_nav_page.keyboard.press("Tab")
            keyboard_nav_page.keyboard.press("Enter")
            keyboard_nav_page.wait_for_function("""() =>
                document.querySelector('[data-ui-menu-toggle]')?.getAttribute("aria-expanded") === "true"
            """, timeout=3000)
            keyboard_nav_page.keyboard.press("Tab")
            keyboard_nav = keyboard_nav_page.evaluate("""() => {
                const button = document.querySelector("[data-ui-menu-toggle]");
                const panel = document.getElementById("primary-nav");
                const active = document.activeElement;
                const firstLink = panel?.querySelector("a");
                return {
                    menuExpanded: button?.getAttribute("aria-expanded") === "true",
                    focusInsideMenu: !!active && !!panel?.contains(active),
                    firstLinkFocused: active === firstLink,
                    firstLinkName: firstLink?.textContent.trim() || "",
                    firstLinkVisible: !!firstLink && firstLink.getBoundingClientRect().height > 0
                };
            }""")
            keyboard_nav_page.keyboard.press("Escape")
            keyboard_nav_page.wait_for_function("""() =>
                document.querySelector('[data-ui-menu-toggle]')?.getAttribute("aria-expanded") === "false"
            """, timeout=3000)
            keyboard_nav["escapeRestoresToggleFocus"] = keyboard_nav_page.evaluate(
                "() => document.activeElement === document.querySelector('[data-ui-menu-toggle]')"
            )
            keyboard_nav["passed"] = all([
                keyboard_nav["menuExpanded"], keyboard_nav["focusInsideMenu"],
                keyboard_nav["firstLinkFocused"], keyboard_nav["firstLinkVisible"],
                keyboard_nav["escapeRestoresToggleFocus"]
            ])
            keyboard_nav_page.close()

            page.emulate_media(reduced_motion="reduce")
            homepage_motion = page.evaluate("""() => {
                const rootStyle = getComputedStyle(document.documentElement);
                return {
                    scrollBehavior: rootStyle.scrollBehavior,
                    reducedMotion: matchMedia("(prefers-reduced-motion: reduce)").matches
                };
            }""")
            homepage_motion["passed"] = (
                homepage_motion["reducedMotion"] and homepage_motion["scrollBehavior"] == "auto"
            )
            page.emulate_media(reduced_motion="no-preference")

            wide_response = page.goto(
                base_url + "/theme/1-new.html",
                wait_until="load",
                timeout=30000,
            )
            page.set_viewport_size({"width": 1920, "height": 1080})
            page.evaluate("() => document.fonts.ready")
            wide_homepage = page.evaluate("""() => {
                const heading = document.querySelector("main h1");
                const cards = document.querySelector(".cardgrid.card-style1");
                const map = document.querySelector(".mapboxmap");
                const imagebox = document.querySelector(".imagebox");
                const container = document.querySelector(".container");
                const imageboxStyle = imagebox ? getComputedStyle(imagebox) : null;
                return {
                    status: document.readyState,
                    headingFont: heading ? getComputedStyle(heading).fontFamily.toLowerCase() : "",
                    headingSize: heading ? parseFloat(getComputedStyle(heading).fontSize) : 0,
                    cardColumns: cards
                        ? getComputedStyle(cards).gridTemplateColumns.split(" ").length
                        : 0,
                    cardCount: cards ? cards.querySelectorAll(":scope > .card").length : 0,
                    performance: (() => {
                        const resources = performance.getEntriesByType("resource");
                        const images = [...document.images];
                        const metrics = window.__uiPerfMetrics || { lcp: 0, cls: 0 };
                        const lcpEntries = performance.getEntriesByType("largest-contentful-paint");
                        const shiftEntries = performance.getEntriesByType("layout-shift")
                            .filter(item => !item.hadRecentInput);
                        const supportedTypes = PerformanceObserver.supportedEntryTypes || [];
                        const lcpSupported = supportedTypes.includes("largest-contentful-paint");
                        const clsSupported = supportedTypes.includes("layout-shift");
                        const lcpCandidates = [
                            metrics.lcp,
                            ...lcpEntries.map(item => item.renderTime || item.loadTime || item.startTime || 0)
                        ];
                        const lcpMeasured = lcpCandidates.some(value => value > 0);
                        const lcpValue = lcpMeasured ? Math.max(...lcpCandidates) : null;
                        const clsValue = clsSupported
                            ? shiftEntries.length
                                ? shiftEntries.reduce((sum, item) => sum + item.value, 0)
                                : metrics.cls
                            : null;
                        const byType = {};
                        for (const item of resources) {
                            byType[item.initiatorType] = (byType[item.initiatorType] || 0) + 1;
                        }
                        return {
                            resourceCount: resources.length,
                            resourceTypes: byType,
                            externalResources: resources.filter(item =>
                                new URL(item.name).origin !== location.origin
                            ).map(item => item.name),
                            transferBytes: resources.reduce((sum, item) =>
                                sum + (item.transferSize || 0), 0),
                            imageCount: images.length,
                            imagesWithoutDimensions: images.filter(image =>
                                !image.hasAttribute("width") || !image.hasAttribute("height")
                            ).map(image => image.getAttribute("src") || ""),
                            brokenImages: images.filter(image =>
                                image.complete && image.naturalWidth === 0
                            ).map(image => image.getAttribute("src") || ""),
                            imageStates: images.map(image => ({
                                src: image.getAttribute("src") || "",
                                complete: image.complete,
                                naturalWidth: image.naturalWidth,
                                naturalHeight: image.naturalHeight,
                                loading: image.loading,
                                decoding: image.decoding
                            })),
                            heroImageLoaded: (() => {
                                const hero = document.querySelector(".hero img");
                                return !!hero && hero.complete && hero.naturalWidth > 0 && hero.naturalHeight > 0;
                            })(),
                            largestContentfulPaintMs: lcpValue === null ? null : Math.round(lcpValue),
                            largestContentfulPaintSupported: lcpSupported,
                            largestContentfulPaintEntries: lcpEntries.length,
                            cumulativeLayoutShift: clsValue === null ? null : Number(clsValue.toFixed(4)),
                            layoutShiftSupported: clsSupported,
                            layoutShiftEntries: shiftEntries.length
                        };
                    })(),
                    containerWidth: container ? container.getBoundingClientRect().width : 0,
                    imageboxWidth: imagebox ? imagebox.getBoundingClientRect().width : 0,
                    imageboxPadding: imageboxStyle
                        ? [parseFloat(imageboxStyle.paddingLeft), parseFloat(imageboxStyle.paddingRight)]
                        : [],
                    imageboxLayouts: [...document.querySelectorAll(".imagebox")].map(node => {
                        const media = node.querySelector(".imageboxmedia");
                        const content = node.querySelector(".imageboxcontent");
                        return {
                            variant: [...node.classList].find(name => name.startsWith("img-style")) || "",
                            columns: getComputedStyle(node).gridTemplateColumns.split(" ").length,
                            mediaOrder: media ? getComputedStyle(media).order : "",
                            contentOrder: content ? getComputedStyle(content).order : "",
                            mediaCount: media?.querySelectorAll("img").length || 0
                        };
                    }),
                    mapPins: [...document.querySelectorAll(".mappin")].map(node => ({
                        name: node.dataset.country || "",
                        x: Math.round(parseFloat(getComputedStyle(node).left) /
                            map.clientWidth * 100),
                        y: Math.round(parseFloat(getComputedStyle(node).top) /
                            map.clientHeight * 100)
                    }))
                };
            }""")
            page.set_viewport_size({"width": 2560, "height": 1440})
            ultra_homepage = page.evaluate("""() => {
                const container = document.querySelector(".container");
                const imagebox = document.querySelector(".imagebox");
                return {
                    containerWidth: container ? container.getBoundingClientRect().width : 0,
                    imageboxWidth: imagebox ? imagebox.getBoundingClientRect().width : 0
                };
            }""")
            page.set_viewport_size({"width": 390, "height": 844})
            mobile_homepage = page.evaluate("""() => {
                const imagebox = document.querySelector(".imagebox");
                const style = imagebox ? getComputedStyle(imagebox) : null;
                const cards = document.querySelector(".cardgrid.card-style1");
                return {
                    imageboxWidth: imagebox ? imagebox.getBoundingClientRect().width : 0,
                    imageboxPadding: style
                        ? [parseFloat(style.paddingLeft), parseFloat(style.paddingRight)]
                        : [],
                    imageboxColumns: imagebox ? getComputedStyle(imagebox).gridTemplateColumns.split(" ").length : 0,
                    cardColumns: cards ? getComputedStyle(cards).gridTemplateColumns.split(" ").length : 0
                };
            }""")

            homepage_overflow: list[dict[str, object]] = []
            for width in widths:
                page.set_viewport_size({"width": width, "height": 900})
                overflow = page.evaluate("""() => {
                    const viewport = document.documentElement.clientWidth;
                    const offenders = [...document.querySelectorAll("body *")].filter(node => {
                        const rect = node.getBoundingClientRect();
                        const style = getComputedStyle(node);
                        return style.position !== "fixed" && style.position !== "absolute"
                            && (rect.left < -1 || rect.right > viewport + 1);
                    }).slice(0, 12).map(node => ({
                        tag: node.tagName.toLowerCase(),
                        className: typeof node.className === "string" ? node.className : "",
                        right: Math.round(node.getBoundingClientRect().right),
                        left: Math.round(node.getBoundingClientRect().left)
                    }));
                    return {
                        viewport,
                        documentWidth: document.documentElement.scrollWidth,
                        bodyWidth: document.body.scrollWidth,
                        horizontalOverflow: document.documentElement.scrollWidth > viewport + 1,
                        offenders
                    };
                }""")
                homepage_overflow.append({"width": width, **overflow})

            demo_quality_audits = []
            for demo_path, header_name in (
                ("/theme/1-new.html", "header1"),
            ):
                if not (ROOT / demo_path.lstrip("/")).is_file():
                    continue
                demo_page = browser.new_page(viewport={"width": 390, "height": 844})
                response = demo_page.goto(base_url + demo_path, wait_until="load", timeout=30000)
                demo_page.evaluate("() => document.fonts.ready")
                demo_html = (ROOT / demo_path.lstrip("/")).read_text(encoding="utf-8")
                demo_structure = demo_page.evaluate(r"""() => {
                    const main = document.querySelector("main");
                    const hero = main?.querySelector(".hero");
                    const sections = [...(main?.querySelectorAll("section") || [])];
                    const images = [...(main?.querySelectorAll("img") || [])];
                    const cards = [...(main?.querySelectorAll(".card, .productcard, .product-card") || [])];
                    return {
                        lang: document.documentElement.lang,
                        dir: document.documentElement.dir,
                        mainCount: document.querySelectorAll("main").length,
                        headingCount: main?.querySelectorAll("h1").length || 0,
                        heroPresent: !!hero,
                        heroImageLoaded: !!hero?.querySelector("img")?.naturalWidth,
                        sectionCount: sections.length,
                        sectionsRevealed: sections.length > 0 && sections.every(node =>
                            (node.getAttribute("class") || "").includes("anim_visible")
                        ),
                        cardsCount: cards.length,
                        cardsHaveRevealPath: cards.every(node =>
                            !!node.closest(".reveal")
                        ),
                        imageCount: images.length,
                        missingImageAlt: images.filter(image =>
                            !image.hasAttribute("alt") ||
                            (!image.alt.trim() && !image.closest(".brand"))
                        ).map(image => image.getAttribute("src") || ""),
                        localImageSources: images.every(image =>
                            (image.getAttribute("src") || "").startsWith("img/")
                        ),
                        brokenImages: images.filter(image =>
                            image.complete && image.naturalWidth === 0
                        ).map(image => image.getAttribute("src") || ""),
                        brokenAnchorLinks: [...document.querySelectorAll('a[href^="#"]')].filter(link => {
                            const target = decodeURIComponent(link.getAttribute("href").slice(1));
                            return target && !document.getElementById(target);
                        }).map(link => link.getAttribute("href")),
                        mailtoLinks: [...document.querySelectorAll('a[href^="mailto:"]')].map(link => link.getAttribute("href")),
                        invalidMailtoLinks: [...document.querySelectorAll('a[href^="mailto:"]')].filter(link =>
                            !/^mailto:[^\s@]+@[^\s@]+\.[^\s@?]+(?:\?.*)?$/i.test(link.getAttribute("href") || "")
                        ).map(link => link.getAttribute("href")),
                        visibleHeroTitle: !!hero?.querySelector("h1") &&
                            hero.querySelector("h1").getBoundingClientRect().width > 0 &&
                            getComputedStyle(hero.querySelector("h1")).visibility !== "hidden",
                        visibleHeroContent: !!hero?.querySelector(".content") &&
                            hero.querySelector(".content").getBoundingClientRect().height > 0,
                        visibleSectionCount: sections.filter(section =>
                            section.getBoundingClientRect().height > 0 &&
                            getComputedStyle(section).display !== "none"
                        ).length
                    };
                }""")
                cta_audit = demo_page.evaluate("""() => {
                    const links = [...document.querySelectorAll("main a.button, header a.button, footer a.button")];
                    const invalid = links.filter(link => {
                        const href = (link.getAttribute("href") || "").trim();
                        if (!href || href === "#") return true;
                        if (href.startsWith("#")) {
                            const target = decodeURIComponent(href.slice(1));
                            return !target || !document.getElementById(target);
                        }
                        if (href.startsWith("mailto:")) return !/^mailto:[^\\s@]+@[^\\s@]+\\.[^\\s@?]+(?:\\?.*)?$/i.test(href);
                        if (href.startsWith("tel:")) return !/^tel:\\+?[0-9(). -]{7,}$/i.test(href);
                        return !/^(https?:\\/\\/|\\/)/i.test(href);
                    });
                    return {
                        count: links.length,
                        missingAccessibleName: links.filter(link => !link.innerText.trim() && !link.getAttribute("aria-label")).length,
                        invalidTargets: invalid.map(link => link.getAttribute("href") || ""),
                        passed: links.length > 0 && !invalid.length &&
                            links.every(link => link.innerText.trim() || link.getAttribute("aria-label"))
                    };
                }""")
                responsive = []
                for width in (320, 390, 768, 1024, 1440):
                    demo_page.set_viewport_size({"width": width, "height": 900})
                    responsive.append(demo_page.evaluate("""() => {
                        const layoutNodes = [...document.querySelectorAll("main .container, main .section, main .productgallery, main .split, main .grade")];
                        const clipped = layoutNodes.filter(node => {
                            const bounds = node.getBoundingClientRect();
                            const overflow = getComputedStyle(node).overflowX;
                            if (!["hidden", "clip", "auto", "scroll"].includes(overflow)) return false;
                            return [...node.children].some(child => {
                                const childBounds = child.getBoundingClientRect();
                                return childBounds.left < bounds.left - 1 || childBounds.right > bounds.right + 1;
                            });
                        }).map(node => node.className || node.tagName.toLowerCase());
                        const viewport = document.documentElement.clientWidth;
                        return {
                            width: innerWidth,
                            documentWidth: document.documentElement.scrollWidth,
                            horizontalOverflow: document.documentElement.scrollWidth > viewport + 1,
                            heroWidth: Math.round(document.querySelector("main .hero")?.getBoundingClientRect().width || 0),
                            viewportWidth: viewport,
                            clippedLayoutNodes: clipped
                        };
                    }"""))
                demo_page.emulate_media(reduced_motion="reduce")
                demo_page.wait_for_function("""() => {
                    const nodes = [...document.querySelectorAll(".anim_visible, .animate_when_almost_visible, .start_animation, .reveal")];
                    return !document.querySelector("[data-reveal-pending], [data-animation-pending]") &&
                        nodes.every(node => Number(getComputedStyle(node).opacity) > 0.99);
                }""", timeout=5000)
                reduced_motion_audit = demo_page.evaluate("""() => {
                    const nodes = [...document.querySelectorAll(".anim_visible, [data-reveal], .start_animation")];
                    const durations = nodes.map(node => getComputedStyle(node).transitionDuration
                        .split(",").map(value => parseFloat(value) || 0)).flat();
                    return {
                        preference: matchMedia("(prefers-reduced-motion: reduce)").matches,
                        pendingCount: document.querySelectorAll("[data-reveal-pending], [data-animation-pending]").length,
                        invisibleCount: nodes.filter(node => Number(getComputedStyle(node).opacity) <= 0.99).length,
                        scrollBehavior: getComputedStyle(document.documentElement).scrollBehavior,
                        maxTransitionDuration: Math.max(0, ...durations),
                        passed: matchMedia("(prefers-reduced-motion: reduce)").matches &&
                            document.querySelectorAll("[data-reveal-pending], [data-animation-pending]").length === 0 &&
                            nodes.every(node => Number(getComputedStyle(node).opacity) > 0.99) &&
                            getComputedStyle(document.documentElement).scrollBehavior === "auto" &&
                            Math.max(0, ...durations) <= 0.00002
                    };
                }""")
                demo_page.emulate_media(reduced_motion="no-preference")
                content_audit = demo_page.evaluate("""() => {
                    const visibleText = document.body.innerText || "";
                    const title = document.title || "";
                    const description = document.querySelector('meta[name="description"]')?.content || "";
                    const h1 = document.querySelector("main h1")?.innerText.trim() || "";
                    const headings = [...document.querySelectorAll("main h2")].map(node => node.innerText.trim());
                    return {
                        title,
                        titleRelevant: /آکام‌پک/.test(title) && /فیلم|بسته‌بندی/.test(title),
                        descriptionRelevant: /فیلم استرچ/.test(description) && description.length >= 70 && description.length <= 170,
                        h1Relevant: h1.length >= 12 && !/(نمونه|آزمایشی|تست|دمو)/.test(h1),
                        headingsMeaningful: headings.length >= 3 && headings.every(value => value.length >= 8),
                        noPlaceholderCopy: !/(متن آزمایشی|عنوان آزمایشی|نمونه صفحه|دموی تست)/.test(visibleText),
                        noDecorativeLatin: !/[A-Za-z]/.test(visibleText),
                        headingCount: headings.length
                    };
                }""")
                image_sources = re.findall(r'<img\b[^>]*\bsrc=["\']([^"\']+)', demo_html)
                uses_environment_product_set = any(re.search(r"/[2-5]\.webp$", "/" + src) for src in image_sources)
                uses_gray_product_set = any(re.search(r"/[2-5]-2\.webp$", "/" + src) for src in image_sources)
                checks = {
                    "headerComponentCommentAndClass": (
                        f"<!-- component: {header_name} " in demo_html
                        and bool(re.search(
                            r'<section\b(?=[^>]*\bclass="[^"]*\bhero-style1\b[^"]*\b' + re.escape(header_name) + r'\b[^"]*")',
                            demo_html,
                            re.I,
                        ))
                    ),
                    "sectionsAndCardsHaveReveal": (
                        demo_structure["sectionsRevealed"]
                        and demo_structure["cardsHaveRevealPath"]
                    ),
                    "imagesHaveAlternativesAndLocalSources": (
                        not demo_structure["missingImageAlt"]
                        and demo_structure["localImageSources"]
                        and not demo_structure["brokenImages"]
                    ),
                    "internalLinksResolve": not demo_structure["brokenAnchorLinks"],
                    "contactEmailLinksValid": (
                        bool(demo_structure["mailtoLinks"])
                        and not demo_structure["invalidMailtoLinks"]
                    ),
                    "callToActionTargetsAndNames": cta_audit["passed"],
                    "reducedMotionBehavior": reduced_motion_audit["passed"],
                    "responsiveLayoutHasNoClipping": all(
                        not item["horizontalOverflow"] and not item["clippedLayoutNodes"]
                        for item in responsive
                    ),
                    "finalPersianContentAndMetadata": (
                        (content_audit["titleRelevant"] if demo_path == "/theme/2-new.html"
                         else "آکام‌پک" in content_audit["title"])
                        and all(content_audit[key] for key in (
                            "descriptionRelevant", "h1Relevant", "headingsMeaningful",
                            "noPlaceholderCopy", "noDecorativeLatin"
                        ))
                    ),
                    "renderedVisualHierarchy": (
                        demo_structure["visibleHeroTitle"]
                        and demo_structure["visibleHeroContent"]
                        and demo_structure["visibleSectionCount"] >= 3
                    ),
                    "singleProductImageFamily": not (uses_environment_product_set and uses_gray_product_set),
                    "responsiveAtMobileTabletDesktop": (
                        len(responsive) == 5
                        and all(not item["horizontalOverflow"] for item in responsive)
                        and all(item["heroWidth"] > 0 for item in responsive)
                    ),
                    "documentAndHeroStructure": (
                        response is not None and response.status == 200
                        and demo_structure["lang"] == "fa"
                        and demo_structure["dir"] == "rtl"
                        and demo_structure["mainCount"] == 1
                        and demo_structure["headingCount"] == 1
                        and demo_structure["heroPresent"]
                        and demo_structure["heroImageLoaded"]
                    )
                }
                demo_quality_audits.append({
                    "page": demo_path,
                    "header": header_name,
                    "structure": demo_structure,
                    "responsive": responsive,
                    "callToActionAudit": cta_audit,
                    "reducedMotionAudit": reduced_motion_audit,
                    "contentAudit": content_audit,
                    "checks": checks,
                    "passed": all(checks.values())
                })
                demo_page.close()

            external_requests = [
                url for url in request_urls
                if not url.startswith(base_url + "/")
            ]
            architecture_checks = audit_shared_assets()
            print(json.dumps({
                "demoQualityAudits": demo_quality_audits,
                "architectureChecks": architecture_checks,
                "fixture": FIXTURE,
                "viewports": results,
                "smokeFixtures": smoke_results,
                "realBrowserInteractions": interaction_results,
                "wideHomepage": wide_homepage,
                "ultraHomepage": ultra_homepage,
                "mobileHomepage": mobile_homepage,
                "homepageOverflow": homepage_overflow,
                "homepageKeyboardFocus": homepage_keyboard,
                "homepageResponsiveNavigation": homepage_navigation,
                "homepageNavigationReal": homepage_navigation_real,
                "homepageContentAudit": homepage_content_audit,
                "homepageAccessibleNames": homepage_names,
                "homepageImageAlternatives": homepage_images,
                "homepageImageLayout": homepage_image_layout,
                "homepageImagePriority": homepage_image_priority,
                "homepageStability": homepage_stability,
                "homepageKeyboardNavigation": keyboard_nav,
                "homepageReducedMotionRuntime": reduced_motion_runtime,
                "homepageImageResponsive": {"viewports": homepage_image_responsive, "passed": homepage_image_responsive_passed},
                "homepageHeroContrast": homepage_hero_contrast,
                "homepageControlStates": homepage_control_states,
                "homepageHeroHover": homepage_hero_hover,
                "homepageDisabledControls": homepage_disabled_controls,
                "homepageDisabledHover": homepage_disabled_hover,
                "homepageReducedMotion": homepage_motion,
                "homepageTypography": {"viewports": homepage_typography, "passed": homepage_typography_passed},
                "homepageButtonConsistency": {"viewports": homepage_button_consistency, "passed": homepage_button_consistency_passed},
                "homepageFontCoverage": homepage_font_coverage,
                "homepageNoScriptReveal": no_script_reveal,
                "homepageRevealProgressive": reveal_progressive,
                "homepageDisabledHover": homepage_disabled_hover,
                "requestCount": len(request_urls),
                "externalRequests": external_requests,
                "failedResponses": failed_responses,
                "pageErrors": page_errors,
                "consoleErrors": console_errors,
            }, ensure_ascii=False, indent=2))

            failed = (
                any(not item["passed"] for item in architecture_checks)
                or any(item["status"] != "passed" or item["responsiveStatus"] != "passed" for item in results)
                or any(not item["passed"] for item in interaction_results)
                or not homepage_typography_passed
                or not homepage_button_consistency_passed
                or not homepage_font_coverage["passed"]
                or not no_script_reveal["passed"]
                or not reveal_progressive["passed"]
                or not homepage_image_layout["passed"]
                or not homepage_image_priority["passed"]
                or not homepage_stability["passed"]
                or not reduced_motion_runtime["passed"]
                or not keyboard_nav["passed"]
                or not homepage_image_responsive_passed
                or not homepage_hero_contrast["passed"]
                or not homepage_navigation_real["passed"]
                or not homepage_content_audit["passed"]
                or any(not item["passed"] for item in demo_quality_audits)
                or not homepage_control_states["passed"]
                or not homepage_hero_hover["passed"]
                or not homepage_disabled_controls["passed"]
                or any(
                    item["httpStatus"] != 200
                    or not item["bodyPresent"]
                    or not item["titleValid"]
                    or item["language"] != "fa"
                    or item["direction"] != "rtl"
                    or item["mainCount"] != 1
                    or item["headingCount"] != 1
                    or not item["stylesheetLoaded"]
                    or item["scrollBehavior"] != "smooth"
                    or item["anchorTargetScrollMargin"] < 16
                    or not item["rtlStylesheetLoaded"]
                    or not item["scriptPresent"]
                    or not item["coreReady"]
                    or not item["menusValid"]
                    or (
                        item["fixture"] == "/theme/1-new.html"
                        and (
                            "yekan bakh" not in item["headingFont"]
                            or item["headingSize"] > 29
                            or item["cardColumns"] != 1
                            or item["countryFlags"] != 7
                            or item["mapPins"] != [
                                {"name": "turkey", "x": 16, "y": 42},
                                {"name": "iraq", "x": 32, "y": 73},
                                {"name": "georgia", "x": 36, "y": 27},
                                {"name": "armenia", "x": 49, "y": 50},
                                {"name": "turkmenistan", "x": 74, "y": 52},
                                {"name": "afghanistan", "x": 86, "y": 77},
                                {"name": "russia", "x": 77, "y": 20},
                            ]
                        )
                    )
                    or (
                        item["fixture"] == "/theme/2-new.html"
                        and (
                            "yekan bakh" not in item["headingFont"]
                            or item["headingSize"] > 29
                            or item["featureCards"] != 3
                            or item["mapPins"] != []
                        )
                    )
                    for item in smoke_results
                )
                or not wide_response
                or not wide_homepage["performance"]["heroImageLoaded"]
                or bool(wide_homepage["performance"]["brokenImages"])
                or wide_homepage["performance"]["resourceCount"] > 24
                or bool(wide_homepage["performance"]["externalResources"])
                or wide_homepage["status"] != "complete"
                or "yekan bakh" not in wide_homepage["headingFont"]
                or wide_homepage["headingSize"] > 29
                or wide_homepage["cardColumns"] != 3
                or wide_homepage["cardCount"] != 3
                or abs(wide_homepage["containerWidth"] - 1300) > 1
                or abs(wide_homepage["imageboxWidth"] - 1300) > 1
                or wide_homepage["imageboxPadding"] != [0, 0]
                or len(wide_homepage["imageboxLayouts"]) != 3
                or any(item["columns"] != 2 for item in wide_homepage["imageboxLayouts"])
                or wide_homepage["imageboxLayouts"][0]["mediaCount"] != 2
                or wide_homepage["imageboxLayouts"][2]["variant"] != "img-style3"
                or wide_homepage["imageboxLayouts"][2]["mediaOrder"] != "2"
                or wide_homepage["imageboxLayouts"][2]["contentOrder"] != "1"
                or abs(ultra_homepage["containerWidth"] - 1300) > 1
                or abs(ultra_homepage["imageboxWidth"] - 1300) > 1
                or abs(mobile_homepage["imageboxWidth"] - 360) > 1
                or mobile_homepage["imageboxPadding"] != [0, 0]
                or mobile_homepage["imageboxColumns"] != 1
                or mobile_homepage["cardColumns"] != 1
                or wide_homepage["mapPins"] != [
                    {"name": "turkey", "x": 16, "y": 42},
                    {"name": "iraq", "x": 32, "y": 73},
                    {"name": "georgia", "x": 36, "y": 27},
                    {"name": "armenia", "x": 49, "y": 50},
                    {"name": "turkmenistan", "x": 74, "y": 52},
                    {"name": "afghanistan", "x": 86, "y": 77},
                    {"name": "russia", "x": 77, "y": 20},
                ]
                or not homepage_keyboard["passed"]
                or not homepage_navigation["passed"]
                or not homepage_names["passed"]
                or not homepage_images["passed"]
                or not homepage_motion["passed"]
                or any(item["horizontalOverflow"] for item in homepage_overflow)
                or bool(external_requests)
                or bool(failed_responses)
                or bool(page_errors)
                or bool(console_errors)
            )
            return 1 if failed else 0
    finally:
        # The Playwright context manager closes the browser before this block.
        server.shutdown()
        server.server_close()
        thread.join(timeout=2)


if __name__ == "__main__":
    raise SystemExit(main())
