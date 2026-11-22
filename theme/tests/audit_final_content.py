#!/usr/bin/env python3
"""Final language, visible-copy and component-name audit for AkamPack HTML pages."""
from __future__ import annotations

import json
import re
from html.parser import HTMLParser
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
THEME = ROOT / "theme"
NEW_PAGES = (THEME / "1-new.html", THEME / "2-new.html")
LATIN_ALLOWLIST = {
    "akam", "akampack", "info", "com", "mailto", "http", "https",
    "astm", "d882", "d5458", "pe", "uv", "seo", "html", "css", "js",
    "ltr", "rtl", "aria", "id", "h1", "h2", "h3", "h4",
}
PLACEHOLDER_PATTERNS = (
    r"lorem ipsum", r"placeholder", r"coming soon", r"your text here",
    r"sample text", r"dummy text", r"test content",
)
# Internal editorial notes must never leak into visitor-facing copy.
INTERNAL_COPY_PATTERNS = (
    r"مبنای این راهنما",
    r"در منابع عمومی بررسی.?شده",
    r"در معرفی (?:شرکت|آکام.?پک|محصول)",
    r"جایگزین دیتاشیت",
    r"گزارش آزمون بچ",
    r"تا زمان تطبیق نهایی",
    r"در این صفحه درج نمی",
    r"نیازمند تأیید (?:مدیریت|مالک)",
    r"نمای محصول برای معرفی",
    r"نمونه تصویری",
    r"متن آزمایشی",
    r"نسخه آزمایشی",
    r"دکمه‌ها را انتخاب کنید",
    r"ظرفیت‌های اعلام‌شده در منابع عمومی",
)
LATIN_WORD = re.compile(r"[A-Za-z][A-Za-z0-9._@+/-]*")


class VisibleText(HTMLParser):
    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.hidden = 0
        self.parts: list[str] = []
        self.in_heading = 0
        self.headings: list[dict[str, str]] = []
        self.current_heading = ""

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        if tag in {"script", "style", "noscript", "template"}:
            self.hidden += 1
        if re.fullmatch(r"h[1-6]", tag):
            self.in_heading = int(tag[1])
            self.current_heading = ""

    def handle_endtag(self, tag: str) -> None:
        if tag in {"script", "style", "noscript", "template"} and self.hidden:
            self.hidden -= 1
        if re.fullmatch(r"h[1-6]", tag) and self.in_heading:
            self.headings.append({"level": str(self.in_heading), "text": self.current_heading.strip()})
            self.in_heading = 0
            self.current_heading = ""

    def handle_data(self, data: str) -> None:
        if self.hidden:
            return
        clean = " ".join(data.split())
        if clean:
            self.parts.append(clean)
            if self.in_heading:
                self.current_heading += " " + clean


def parse(path: Path) -> tuple[str, list[dict[str, str]]]:
    parser = VisibleText()
    parser.feed(path.read_text(encoding="utf-8"))
    return " ".join(parser.parts), parser.headings


def audit() -> dict[str, object]:
    pages = sorted(THEME.glob("*.html"))
    results = []
    for path in pages:
        source = path.read_text(encoding="utf-8")
        root = re.search(r"<html\b[^>]*>", source, re.I)
        root_tag = root.group(0) if root else ""
        visible, headings = parse(path)
        tokens = LATIN_WORD.findall(visible)
        latin = sorted({token for token in tokens if token.lower() not in LATIN_ALLOWLIST
                        and not token.lower().endswith((".webp", ".png", ".jpg", ".svg"))
                        and not re.fullmatch(r"[A-Fa-f0-9]{6,}", token)})
        placeholders = [pattern for pattern in PLACEHOLDER_PATTERNS
                        if re.search(pattern, visible, re.I)]
        internal_copy = [pattern for pattern in INTERNAL_COPY_PATTERNS
                         if re.search(pattern, visible)]
        component_names = sorted(set(re.findall(
            r"(?:id|class)=['\"]([^'\"]*)['\"]", source, re.I
        )))
        headers = sorted({name for value in component_names for name in value.split()
                          if re.fullmatch(r"header[0-9]+", name, re.I)})
        sliders = sorted({name for value in component_names for name in value.split()
                          if "slider" in name.lower()})
        expected_header = f"header{path.stem.split('-')[0]}" if path.name in {"1-new.html", "2-new.html"} else None
        results.append({
            "page": path.name,
            "languageFa": bool(re.search(r"\blang=['\"]fa['\"]", root_tag, re.I)),
            "directionRtl": bool(re.search(r"\bdir=['\"]rtl['\"]", root_tag, re.I)),
            "visibleLatinCandidates": latin,
            "placeholderCandidates": placeholders,
            "internalCopyCandidates": internal_copy,
            "headings": headings,
            "h1Count": sum(item["level"] == "1" for item in headings),
            "headerNames": headers,
            "sliderNames": sliders,
            "expectedDemoHeader": expected_header,
            "demoHeaderValid": expected_header is None or expected_header in headers,
        })
    demos = [item for item in results if item["page"] in {"1-new.html", "2-new.html"}]
    website_copy_clean = len(demos) == 2 and all(
        not item["placeholderCandidates"] and not item["internalCopyCandidates"]
        for item in demos
    )
    return {
        "htmlPagesScanned": len(results),
        "newDemoWebsiteCopyClean": website_copy_clean,
        "legacyPageCount": sum(bool(re.fullmatch(r"[0-9]+\.html", item["page"])) for item in results),
        "allPagesFaRtl": bool(results) and all(item["languageFa"] and item["directionRtl"] for item in results),
        "newDemoHeadersValid": len(demos) == 2 and all(item["demoHeaderValid"] for item in demos),
        "pages": results,
        "reviewPolicy": "Latin candidates are flagged for human review, not automatically removed; approved names, technical terms, email, URLs and code identifiers may remain where context requires.",
    }


def main() -> int:
    report = audit()
    print(json.dumps(report, ensure_ascii=False, indent=2))
    return 0 if (
        report["htmlPagesScanned"] >= 42
        and report["allPagesFaRtl"]
        and report["newDemoHeadersValid"]
        and report["newDemoWebsiteCopyClean"]
    ) else 1


if __name__ == "__main__":
    raise SystemExit(main())
