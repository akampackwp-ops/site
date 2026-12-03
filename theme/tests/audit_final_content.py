#!/usr/bin/env python3
"""Final language, visible-copy and component-name audit for AkamPack HTML pages."""
from __future__ import annotations

import json
import re
from html.parser import HTMLParser
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
THEME = ROOT / "theme"
NEW_PAGES = (THEME / "1-new.html", THEME / "2-new.html", THEME / "3-new.html", THEME / "50.html")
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
    r"طبق اطلاعات منتشرشده",
    r"در محتوای منتشرشده",
    r"در وب.?سایت رسمی آکام.?پک",
    r"این اعداد ادعاهای منتشرشده",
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
    r"نمونه تصویری",
    r"نمونه فیلم",
    r"نمای محصول برای",
    r"متن موقت",
    r"تیتر آزمایشی",
)
ATTRIBUTE_COPY_PATTERNS = (
    r"طبق اطلاعات منتشرشده",
    r"در محتوای منتشرشده",
    r"مبنای این راهنما",
    r"نمونه تصویری",
    r"نمونه فیلم",
    r"تصویر نمونه",
    r"placeholder",
    r"coming soon",
    r"your text here",
    r"متن آزمایشی",
    r"نسخه دمو",
)
EXPECTED_MAP_COUNTRIES = {"turkey", "iraq", "georgia", "armenia", "turkmenistan", "afghanistan", "russia"}
LATIN_WORD = re.compile(r"[A-Za-z][A-Za-z0-9._@+/-]*")


class VisibleText(HTMLParser):
    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.hidden = 0
        self.parts: list[str] = []
        self.in_heading = 0
        self.headings: list[dict[str, str]] = []
        self.current_heading = ""
        self.public_attributes: list[str] = []

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        if tag in {"script", "style", "noscript", "template"}:
            self.hidden += 1
        attr_map = {name.lower(): value for name, value in attrs if value is not None}
        for name in ("alt", "title", "aria-label", "aria-description", "aria-placeholder", "placeholder", "value"):
            value = attr_map.get(name)
            if value:
                self.public_attributes.append(" ".join(value.split()))
        if tag.lower() == "meta" and attr_map.get("name", "").lower() in {"description", "og:title", "og:description"}:
            value = attr_map.get("content")
            if value:
                self.public_attributes.append(" ".join(value.split()))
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


def parse(path: Path) -> tuple[str, list[dict[str, str]], list[str]]:
    parser = VisibleText()
    parser.feed(path.read_text(encoding="utf-8"))
    return " ".join(parser.parts), parser.headings, parser.public_attributes


def audit() -> dict[str, object]:
    pages = sorted(THEME.glob("*.html"))
    results = []
    for path in pages:
        source = path.read_text(encoding="utf-8")
        root = re.search(r"<html\b[^>]*>", source, re.I)
        root_tag = root.group(0) if root else ""
        visible, headings, public_attributes = parse(path)
        tokens = LATIN_WORD.findall(visible)
        latin = sorted({token for token in tokens if token.lower() not in LATIN_ALLOWLIST
                        and not token.lower().endswith((".webp", ".png", ".jpg", ".svg"))
                        and not re.fullmatch(r"[A-Fa-f0-9]{6,}", token)})
        placeholders = [pattern for pattern in PLACEHOLDER_PATTERNS
                        if re.search(pattern, visible, re.I)]
        internal_copy = [pattern for pattern in INTERNAL_COPY_PATTERNS
                         if re.search(pattern, visible)]
        attribute_copy = [pattern for pattern in ATTRIBUTE_COPY_PATTERNS
                          if re.search(pattern, " ".join(public_attributes), re.I)]
        component_names = sorted(set(re.findall(
            r"(?:id|class)=['\"]([^'\"]*)['\"]", source, re.I
        )))
        headers = sorted({name for value in component_names for name in value.split()
                          if re.fullmatch(r"header[0-9]+", name, re.I)})
        sliders = sorted({name for value in component_names for name in value.split()
                          if "slider" in name.lower()})
        expected_header = {"1-new.html": "header1", "2-new.html": "header2", "3-new.html": "header3", "50.html": "header50"}.get(path.name)
        heading_lengths = [
            {"level": item["level"], "text": item["text"], "characters": len(item["text"])}
            for item in headings
        ]
        section_headings_concise = all(
            item["characters"] <= 34
            for item in heading_lengths
            if item["level"] == "2"
        )
        label_heading_pairs = re.findall(
            r'<(?:span|small)[^>]*class="[^"]*(?:eyebrow|kicker)[^"]*"[^>]*>(.*?)</(?:span|small)>[\s\S]{0,600}?<h[12][^>]*>(.*?)</h[12]>',
            source,
            re.I,
        )
        ignored_heading_words = {"در", "از", "و", "با", "برای", "به", "تا", "همراه", "این", "آن", "های"}
        repeated_label_words = []
        for label, heading in label_heading_pairs:
            label_words = set(re.findall(r"[\u0600-\u06FF]+", re.sub(r"<[^>]+>", " ", label))) - ignored_heading_words
            heading_words = set(re.findall(r"[\u0600-\u06FF]+", re.sub(r"<[^>]+>", " ", heading))) - ignored_heading_words
            repeated_label_words.extend(sorted(label_words & heading_words))
        labelsAndHeadingsDistinct = not repeated_label_words
        map_heading = re.search(
            r'<header class="mapboxhead">([\s\S]*?)</header>', source, re.I
        )
        map_heading_distinct = True
        if map_heading:
            block = map_heading.group(1)
            eyebrow = re.search(
                r'<span class="eyebrow">([\s\S]*?)</span>', block, re.I
            )
            title = re.search(r'<h2[^>]*>([\s\S]*?)</h2>', block, re.I)
            if eyebrow and title:
                eyebrow_words = set(re.findall(r"[\u0600-\u06FF]+", re.sub(r"<[^>]+>", " ", eyebrow.group(1))))
                title_words = set(re.findall(r"[\u0600-\u06FF]+", re.sub(r"<[^>]+>", " ", title.group(1))))
                map_heading_distinct = not (eyebrow_words & title_words)
        results.append({
            "page": path.name,
            "languageFa": bool(re.search(r"\blang=['\"]fa['\"]", root_tag, re.I)),
            "directionRtl": bool(re.search(r"\bdir=['\"]rtl['\"]", root_tag, re.I)),
            "visibleLatinCandidates": latin,
            "placeholderCandidates": placeholders,
            "internalCopyCandidates": internal_copy,
            "publicAttributeCopyCandidates": attribute_copy,
            "publicAttributes": public_attributes,
            "headings": headings,
            "headingCharacterCounts": heading_lengths,
            "sectionHeadingsConcise": section_headings_concise,
            "labelsAndHeadingsDistinct": labelsAndHeadingsDistinct,
            "repeatedLabelWords": sorted(set(repeated_label_words)),
            "mapHeadingDistinct": map_heading_distinct,
            "h1Count": sum(item["level"] == "1" for item in headings),
            "headerNames": headers,
            "sliderNames": sliders,
            "expectedDemoHeader": expected_header,
            "demoHeaderValid": expected_header is None or expected_header in headers,
        })
    demos = [item for item in results if item["page"] in {"1-new.html", "2-new.html", "3-new.html", "50.html"}]
    website_copy_clean = len(demos) == 4 and all(
        not item["placeholderCandidates"]
        and not item["internalCopyCandidates"]
        and not item["publicAttributeCopyCandidates"]
        and item["sectionHeadingsConcise"]
        and item["labelsAndHeadingsDistinct"]
        and item["mapHeadingDistinct"]
        for item in demos
    )
    page_sources = {item["page"]: (THEME / item["page"]).read_text(encoding="utf-8") for item in demos}
    map_source = page_sources.get("1-new.html", "")
    css_source = (THEME / "css" / "mother.css").read_text(encoding="utf-8")
    map_countries = set(re.findall(r'data-country="([a-z]+)"', map_source))
    map_pins_present = EXPECTED_MAP_COUNTRIES.issubset(map_countries)
    map_flags_present = all(f'img/k{index}.webp' in map_source for index in range(1, 8))
    footer_present = all(
        'class="footer"' in source
        and 'class="container footerinner"' in source
        and bool(re.search(r'class="[^"]*\bfootercontact\b', source))
        for source in page_sources.values()
    )
    map_heading_centered = ".mapbox .mapboxhead" in css_source and "text-align: center;" in css_source
    footer_styles_present = ".footerinner" in css_source and ".footerbottom" in css_source
    return {
        "htmlPagesScanned": len(results),
        "newDemoWebsiteCopyClean": website_copy_clean,
        "newDemoMapPinsPresent": map_pins_present,
        "newDemoMapFlagsPresent": map_flags_present,
        "newDemoMapHeadingCentered": map_heading_centered,
        "newDemoFooterStructurePresent": footer_present,
        "newDemoFooterStylesPresent": footer_styles_present,
        "legacyPageCount": sum(bool(re.fullmatch(r"[0-9]+\.html", item["page"])) for item in results),
        "allPagesFaRtl": bool(results) and all(item["languageFa"] and item["directionRtl"] for item in results),
        "newDemoHeadersValid": len(demos) == 4 and all(item["demoHeaderValid"] for item in demos),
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
        and report["newDemoMapPinsPresent"]
        and report["newDemoMapFlagsPresent"]
        and report["newDemoMapHeadingCentered"]
        and report["newDemoFooterStructurePresent"]
        and report["newDemoFooterStylesPresent"]
    ) else 1


if __name__ == "__main__":
    raise SystemExit(main())
