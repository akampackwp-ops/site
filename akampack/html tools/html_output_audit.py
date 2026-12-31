"""Post-compilation integrity checks for generated page artifacts."""
from __future__ import annotations

from html.parser import HTMLParser
import html
import re
from urllib.parse import urlparse


class _PageParser(HTMLParser):
    VOID = {"area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta", "param", "source", "track", "wbr"}

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.tags = []
        self.text = []
        self.attrs = []
        self.ids = []
        self.stack = []
        self.errors = []

    def handle_starttag(self, tag, attrs):
        values = dict(attrs)
        self.tags.append(tag)
        self.attrs.append((tag, values))
        if values.get("id"):
            self.ids.append(values["id"])
        if tag not in self.VOID:
            self.stack.append(tag)

    def handle_startendtag(self, tag, attrs):
        self.tags.append(tag)
        self.attrs.append((tag, dict(attrs)))

    def handle_endtag(self, tag):
        if tag in self.VOID:
            self.errors.append(f"Void element has closing tag: {tag}")
            return
        if tag not in self.stack:
            self.errors.append(f"Unexpected closing tag: {tag}")
            return
        while self.stack:
            current = self.stack.pop()
            if current == tag:
                break

    def handle_data(self, data):
        if data.strip():
            self.text.append(data)

    def finish(self):
        self.close()
        if self.stack:
            self.errors.append("Unclosed HTML elements: " + ", ".join(self.stack[-8:]))


def _norm(value):
    return re.sub(r"\s+", " ", html.unescape(str(value))).strip()


def _expected_values(value, key=None):
    textual = {
        "title", "description", "eyebrow", "heading", "body", "paragraphs",
        "cta_label", "label", "alt", "caption", "name", "quote", "author", "lead", "intro", "date_label",
        "role", "question", "answer", "summary", "href", "src", "canonical",
        "og_image", "text", "value"
    }
    found = []
    if isinstance(value, dict):
        for child_key, child in value.items():
            if child_key == "claims":
                continue
            found.extend(_expected_values(child, child_key))
    elif isinstance(value, list):
        for child in value:
            found.extend(_expected_values(child, key))
    elif isinstance(value, str) and key in textual and value.strip():
        found.append(value)
    return found


def audit_generated_html(html_text, css_text, js_text, spec, page_name):
    parser = _PageParser()
    errors = []
    try:
        parser.feed(html_text)
        parser.finish()
    except Exception as exc:
        errors.append(f"HTML parser failed: {exc}")
    errors.extend(parser.errors)

    tags = parser.tags
    attrs = parser.attrs
    if tags.count("html") != 1 or tags.count("head") != 1 or tags.count("body") != 1:
        errors.append("Document must contain exactly one html, head and body element.")
    if tags.count("main") != 1:
        errors.append("Generated document must contain exactly one main landmark.")
    if tags.count("h1") != 1:
        errors.append("Generated document must contain exactly one H1.")
    slug = re.sub(r"[^a-z0-9_-]+", "-", page_name.rsplit(".", 1)[0].lower()).strip("-") or "page"
    prefix = "page-" + slug
    top_level_sections = [value for value in parser.ids if re.fullmatch(re.escape(prefix) + r"-section-\d+", value)]
    if len(top_level_sections) != len(spec.get("sections", [])):
        errors.append("Rendered top-level section count does not match the approved specification.")

    duplicate_ids = sorted({item for item in parser.ids if parser.ids.count(item) > 1})
    if duplicate_ids:
        errors.append("Duplicate HTML IDs: " + ", ".join(duplicate_ids[:10]))

    attr_map = {}
    for tag, values in attrs:
        attr_map.setdefault(tag, []).append(values)
        if tag == "img" and not str(values.get("alt", "")).strip():
            errors.append("Every generated image must have a non-empty alt attribute.")
        if tag == "a":
            href = values.get("href")
            if not isinstance(href, str) or not href.strip():
                errors.append("Generated anchor is missing href.")
            elif urlparse(href.strip()).scheme.lower() == "javascript":
                errors.append("Unsafe javascript: link found in generated HTML.")

    html_attrs = attr_map.get("html", [{}])
    if html_attrs[0].get("lang") != spec.get("lang", "fa"):
        errors.append("HTML lang does not match the approved specification.")
    if html_attrs[0].get("dir") != spec.get("dir", "rtl"):
        errors.append("HTML dir does not match the approved specification.")

    title_values = [v for tag, v in attrs if tag == "title"]
    if not title_values or _norm(spec.get("title", "")) not in _norm(" ".join(parser.text)):
        errors.append("Approved page title is missing from generated document.")

    rendered = _norm(" ".join(parser.text) + " " + " ".join(
        str(value) for _, values in attrs for value in values.values() if isinstance(value, str)
    ))
    missing = []
    for expected in _expected_values(spec):
        normalized = _norm(expected)
        if normalized and normalized not in rendered:
            missing.append(normalized)
    if missing:
        errors.append("Approved specification content missing from HTML: " + "; ".join(missing[:12]))

    if not isinstance(css_text, str) or not css_text.strip():
        errors.append("Generated page CSS is empty.")
    elif css_text.count("{") != css_text.count("}"):
        errors.append("Generated page CSS has unbalanced braces.")
    if "data-tabs" in html_text and (not js_text or "addEventListener" not in js_text):
        errors.append("Interactive tabs exist without their generated JavaScript behavior.")

    return {
        "schema_version": 1,
        "page": page_name,
        "status": "passed" if not errors else "blocked",
        "errors": errors,
        "checks": {
            "html_document_structure": not any("Document must" in x or "landmark" in x for x in errors),
            "single_h1": tags.count("h1") == 1,
            "section_count": len(top_level_sections) == len(spec.get("sections", [])),
            "unique_ids": not duplicate_ids,
            "image_alt": not any("alt attribute" in x for x in errors),
            "approved_content_preserved": not missing,
            "css_integrity": bool(css_text and css_text.count("{") == css_text.count("}")),
            "interactive_behavior": not any("JavaScript behavior" in x for x in errors),
        },
    }
