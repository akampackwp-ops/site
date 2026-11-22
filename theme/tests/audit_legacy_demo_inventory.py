#!/usr/bin/env python3
"""Static structure and content-risk inventory for the 40 legacy AkamPack demos."""
from __future__ import annotations

import json
import re
from collections import Counter
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import urlparse

ROOT = Path(__file__).resolve().parents[2]
THEME = ROOT / "theme"
OUTPUT = ROOT / "artifacts" / "legacy-demo-audit"
INTERNAL_PATTERNS = {
    "source-report wording": r"طبق اطلاعات منتشرشده|در محتوای منتشرشده|در وب.?سایت رسمی|در منابع عمومی|در معرفی شرکت|اطلاعات شرکت آکام.?پک به",
    "editorial or demo note": r"نمونه تصویری|تصویر نمونه|این طرح از تصاویر مرجع|در این صفحه درج نمی|تا زمان تطبیق نهایی|نیازمند تطبیق نهایی|جایگزین بررسی فنی",
    "unverified public claim marker": r"ظرفیت.?های اعلام.?شده|درصد کشش اعلام.?شده|ظرفیت روزانه اعلام.?شده|ادعای پوشش پالت|مشتری یا برند همکار|لوگوها نیازمند",
}
LATIN_ALLOWLIST = {
    "akam", "akampack", "info", "com", "mailto", "http", "https", "pe", "uv",
    "seo", "html", "css", "js", "ltr", "rtl", "aria", "id", "h1", "h2", "h3",
    "h4", "dm", "sans", "manrope", "vazirmatn", "tahoma", "leaflet",
}

class PageParser(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.title = ""
        self.in_title = False
        self.headings = []
        self.current_heading = None
        self.sections = []
        self.in_section = False
        self.section_text = []
        self.section_headings = []
        self.images = []
        self.stylesheets = []
        self.scripts = []
        self.external_links = []
        self.visible_parts = []
        self.hidden_depth = 0
        self.inline_style_count = 0
        self.inline_style_bytes = 0
        self.main_count = 0
        self.h1_count = 0
        self.lang = ""
        self.direction = ""
        self.description = ""

    def handle_starttag(self, tag, attrs):
        attrs = {k.lower(): v for k, v in attrs if v is not None}
        if tag == "html":
            self.lang = attrs.get("lang", "")
            self.direction = attrs.get("dir", "")
        if tag == "title":
            self.in_title = True
        if tag == "main":
            self.main_count += 1
        if tag == "section":
            self.in_section = True
            self.section_text = []
            self.section_headings = []
        if re.fullmatch(r"h[1-6]", tag):
            self.current_heading = {"level": tag.upper(), "text": ""}
            if tag == "h1":
                self.h1_count += 1
        if tag == "img":
            src = attrs.get("src", "")
            alt = attrs.get("alt")
            self.images.append({"src": src, "alt": alt or "", "hasAlt": alt is not None})
        if tag == "link":
            href = attrs.get("href", "")
            rel = attrs.get("rel", "").lower()
            if "stylesheet" in rel:
                self.stylesheets.append(href)
                if href.startswith(("http://", "https://", "//")):
                    self.external_links.append(href)
        if tag == "script":
            src = attrs.get("src", "")
            if src:
                self.scripts.append(src)
                if src.startswith(("http://", "https://", "//")):
                    self.external_links.append(src)
            else:
                self.hidden_depth += 1
        if tag == "style":
            self.inline_style_count += 1
            self.hidden_depth += 1
        if tag == "meta" and attrs.get("name", "").lower() == "description":
            self.description = attrs.get("content", "")
        if tag in {"script", "style", "noscript", "template"} and tag not in {"script", "style"}:
            self.hidden_depth += 1
        for key in ("href", "src"):
            value = attrs.get(key, "")
            if value.startswith(("http://", "https://", "//")):
                self.external_links.append(value)

    def handle_endtag(self, tag):
        if tag == "title":
            self.in_title = False
        if tag in {"script", "style", "noscript", "template"} and self.hidden_depth:
            self.hidden_depth -= 1
        if re.fullmatch(r"h[1-6]", tag) and self.current_heading is not None:
            item = {**self.current_heading, "text": " ".join(self.current_heading["text"].split())}
            self.headings.append(item)
            if self.in_section:
                self.section_headings.append(item["text"])
            self.current_heading = None
        if tag == "section" and self.in_section:
            text = " ".join(" ".join(self.section_text).split())
            self.sections.append({"headings": self.section_headings, "text": text[:420]})
            self.in_section = False

    def handle_data(self, data):
        clean = " ".join(data.split())
        if not clean:
            return
        if self.in_title:
            self.title += " " + clean
        if self.hidden_depth == 0:
            self.visible_parts.append(clean)
            if self.current_heading is not None:
                self.current_heading["text"] += " " + clean
            if self.in_section:
                self.section_text.append(clean)

def audit_page(number):
    path = THEME / f"{number}.html"
    source = path.read_text(encoding="utf-8")
    parser = PageParser()
    parser.feed(source)
    visible = " ".join(parser.visible_parts)
    flags = []
    if parser.h1_count != 1:
        flags.append(f"H1 count: {parser.h1_count}")
    if parser.main_count != 1:
        flags.append(f"main count: {parser.main_count}")
    if not parser.sections:
        flags.append("no section elements")
    missing_alt = [item["src"] for item in parser.images if not item["hasAlt"]]
    if missing_alt:
        flags.append(f"images missing alt: {len(missing_alt)}")
    outside_images = [
        item["src"] for item in parser.images
        if item["src"] and not item["src"].startswith("img/")
        and not item["src"].startswith(("http://", "https://", "//", "data:"))
    ]
    if outside_images:
        flags.append(f"nonstandard image paths: {len(outside_images)}")
    missing_assets = [
        item["src"] for item in parser.images
        if item["src"] and not item["src"].startswith(("http://", "https://", "//", "data:"))
        and not (THEME / item["src"]).is_file()
    ]
    if missing_assets:
        flags.append(f"missing local images: {len(missing_assets)}")
    content_risks = [
        label for label, pattern in INTERNAL_PATTERNS.items()
        if re.search(pattern, visible, re.I)
    ]
    if content_risks:
        flags.extend(content_risks)
    latin = sorted({
        token for token in re.findall(r"[A-Za-z][A-Za-z0-9._+/-]*", visible)
        if token.lower() not in LATIN_ALLOWLIST
        and not token.lower().endswith((".webp", ".png", ".jpg", ".svg"))
        and not re.fullmatch(r"[A-Fa-f0-9]{6,}", token)
    })
    hosts = sorted({
        urlparse(url if not url.startswith("//") else "https:" + url).netloc
        for url in parser.external_links
    })
    return {
        "page": number,
        "file": f"theme/{number}.html",
        "bytes": len(source.encode("utf-8")),
        "title": " ".join(parser.title.split()),
        "descriptionLength": len(parser.description),
        "lang": parser.lang,
        "dir": parser.direction,
        "h1Count": parser.h1_count,
        "headings": parser.headings,
        "sectionCount": len(parser.sections),
        "sections": parser.sections,
        "mainCount": parser.main_count,
        "imageCount": len(parser.images),
        "images": parser.images,
        "missingAlt": missing_alt,
        "outsideImagePaths": outside_images,
        "missingImages": missing_assets,
        "stylesheets": parser.stylesheets,
        "inlineStyleCount": parser.inline_style_count,
        "scriptSources": parser.scripts,
        "externalHosts": hosts,
        "latinTokens": latin,
        "contentRisks": content_risks,
        "flags": flags,
    }

def main():
    OUTPUT.mkdir(parents=True, exist_ok=True)
    pages = [audit_page(number) for number in range(1, 41)]
    heading_counts = Counter(
        re.sub(r"\s+", " ", heading["text"]).strip()
        for page in pages for heading in page["headings"]
        if heading["text"]
    )
    repeated = sorted((heading, count) for heading, count in heading_counts.items() if count > 1)
    summary = {
        "scope": "Static source inventory only; not visual approval or browser testing.",
        "pagesChecked": len(pages),
        "pagesWithOneH1": sum(page["h1Count"] == 1 for page in pages),
        "pagesWithOneMain": sum(page["mainCount"] == 1 for page in pages),
        "pagesWithSections": sum(page["sectionCount"] > 0 for page in pages),
        "pagesWithContentRisks": sum(bool(page["contentRisks"]) for page in pages),
        "pagesWithExternalDependencies": sum(bool(page["externalHosts"]) for page in pages),
        "pagesWithMissingAlt": sum(bool(page["missingAlt"]) for page in pages),
        "repeatedHeadings": [{"text": h, "count": n} for h, n in repeated],
        "pages": pages,
    }
    (OUTPUT / "legacy-demo-inventory.json").write_text(
        json.dumps(summary, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
    )
    lines = [
        "# ممیزی ایستای ۴۰ دموی قدیمی آکام‌پک",
        "",
        "> این گزارش از منبع HTML استخراج شده است؛ بازبینی بصری مرورگر، دستگاه واقعی یا تأیید محتوای مدیریت محسوب نمی‌شود.",
        "",
        f"- صفحات بررسی‌شده: {len(pages)}",
        f"- صفحات دارای دقیقاً یک H1: {summary['pagesWithOneH1']}",
        f"- صفحات دارای دقیقاً یک main: {summary['pagesWithOneMain']}",
        f"- صفحات دارای section: {summary['pagesWithSections']}",
        f"- صفحات دارای نشانه متن داخلی/ادعای حساس: {summary['pagesWithContentRisks']}",
        f"- صفحات دارای وابستگی خارجی: {summary['pagesWithExternalDependencies']}",
        f"- صفحات دارای تصویر بدون alt: {summary['pagesWithMissingAlt']}",
        "",
        "## جزئیات صفحات",
        "",
        "| صفحه | H1 | main | سکشن | تصویر | وابستگی خارجی | نشانه محتوایی |",
        "|---:|---:|---:|---:|---:|---|---|",
    ]
    for page in pages:
        lines.append(
            f"| {page['page']} | {page['h1Count']} | {page['mainCount']} | "
            f"{page['sectionCount']} | {page['imageCount']} | "
            f"{', '.join(page['externalHosts']) or 'ندارد'} | "
            f"{'، '.join(page['contentRisks']) or 'ندارد'} |"
        )
    lines.extend(["", "## تیترهای پرتکرار", ""])
    lines.extend([f"- «{item['text']}» — {item['count']} بار" for item in summary["repeatedHeadings"]] or ["- موردی ثبت نشد."])
    lines.extend(["", "## ساختار و محتوای هر صفحه", ""])
    for page in pages:
        lines.append(f"### صفحه {page['page']}")
        lines.append(f"- عنوان سند: {page['title'] or 'ثبت نشده'}")
        lines.append(f"- تیترها: {'؛ '.join(h['level'] + ' ' + h['text'] for h in page['headings']) or 'ندارد'}")
        lines.append(f"- تصاویر: {', '.join(item['src'] for item in page['images']) or 'ندارد'}")
        lines.append(f"- نکات نیازمند بازبینی: {'؛ '.join(page['flags']) or 'نشانه ساختاری/متنی آشکار در ممیزی ایستا دیده نشد'}")
        lines.append("")
    (OUTPUT / "legacy-demo-inventory.md").write_text("\n".join(lines) + "\n", encoding="utf-8")
    print(json.dumps({key: value for key, value in summary.items() if key != "pages"}, ensure_ascii=False, indent=2))
    return 0 if len(pages) == 40 else 1

if __name__ == "__main__":
    raise SystemExit(main())
