"""Read-only CMS, SEO, shared-asset and published-HTML intelligence."""
from __future__ import annotations

import json
import os
import re
from collections import Counter
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import urlsplit

SKIP = {".git", "node_modules", "__pycache__", ".venv", "venv", "dist", "build"}
TEXT_SUFFIXES = {".md", ".txt"}
CODE_SUFFIXES = {".css", ".js", ".mjs", ".woff", ".woff2", ".ttf", ".otf", ".svg"}
SEO_HINTS = ("seo", "search", "structured", "schema", "metadata", "sitemap", "robots")
CMS_DOCS = (
    "README.md",
    "DOCUMENT_INDEX.md",
    "website-development/README.md",
    "website-development/DEVELOPMENT_STANDARDS.md",
    "website-development/PERFORMANCE_STANDARDS.md",
    "user-preferences/README.md",
    "user-preferences/CREATIVE_PROFILE.md",
    "website-development/php-managed-website/README.md",
    "website-development/php-managed-website/CONTENT_OPERATIONS_LIFECYCLE.md",
    "website-development/php-managed-website/DECISIONS.md",
    "website-development/php-managed-website/architecture/SECTION_LIBRARY_AND_FUTURE_PAGE_BUILDER_PLAN.md",
    "tools/site-code-analyzer/README.md",
)
SEO_DOCS = (
    "website-development/php-managed-website/order-chatgpt/seo/README.md",
)

def walk_files(root: Path, suffixes=None):
    if not root.is_dir():
        return
    for base, dirs, files in os.walk(root, followlinks=False):
        dirs[:] = sorted(
            name for name in dirs
            if name not in SKIP and not (Path(base) / name).is_symlink()
        )
        for name in sorted(files):
            path = Path(base) / name
            if path.is_symlink() or not path.is_file():
                continue
            if suffixes is None or path.suffix.lower() in suffixes:
                yield path

def read_text(path: Path, limit=4_000_000):
    try:
        if path.stat().st_size > limit:
            return None, "File exceeds the analysis size limit."
        return path.read_text(encoding="utf-8-sig", errors="replace"), None
    except OSError as exc:
        return None, str(exc)

def strip_css_comments(source: str) -> str:
    return re.sub(r"/\*.*?\*/", "", source, flags=re.S)

def css_selectors(source: str):
    """Extract class/id selectors from selector preambles, not declaration values."""
    source = strip_css_comments(source)
    found_classes, found_ids = set(), set()
    for match in re.finditer(r"([^{}]+)\{", source):
        preamble = match.group(1).strip()
        if not preamble or preamble.startswith("@"):
            continue
        for selector in preamble.split(","):
            selector = re.sub(r"""(["']).*?\1""", "", selector)
            found_classes.update(re.findall(r"\.([_a-zA-Z][\w-]*)", selector))
            found_ids.update(re.findall(r"#([_a-zA-Z][\w-]*)", selector))
    return found_classes, found_ids

class MarkupScan(HTMLParser):
    VOID = {"area", "base", "br", "col", "embed", "hr", "img", "input",
            "link", "meta", "param", "source", "track", "wbr"}

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.classes, self.ids, self.tags = Counter(), Counter(), Counter()
        self.assets, self.meta, self.headings = [], [], []
        self.images, self.links, self.scripts = [], [], []
        self.canonical = ""
        self.hreflang = []
        self._in_jsonld = False
        self._jsonld_buffer = []
        self.title = ""
        self._in_title = False
        self._heading = None
        self.h1_count = 0
        self.inline_styles = 0
        self.inline_handlers = 0
        self.inline_scripts = 0
        self.jsonld = []

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        self.tags[tag] += 1
        for token in a.get("class", "").split():
            self.classes[token] += 1
        if a.get("id"):
            self.ids[a["id"]] += 1
        if "style" in a:
            self.inline_styles += 1
        self.inline_handlers += sum(1 for key in a if key.lower().startswith("on"))
        if tag == "title":
            self._in_title = True
        if tag in ("h1", "h2", "h3", "h4", "h5", "h6"):
            self._heading = [tag, ""]
            if tag == "h1":
                self.h1_count += 1
        if tag == "meta":
            self.meta.append(a)
        if tag == "link":
            rel_tokens = a.get("rel", "").lower().split()
            if "canonical" in rel_tokens:
                self.canonical = a.get("href", "")
            if "alternate" in rel_tokens and a.get("hreflang"):
                self.hreflang.append({"lang": a.get("hreflang"), "href": a.get("href", "")})
        if tag == "img":
            self.images.append({
                "src": a.get("src", ""),
                "alt": a.get("alt"),
                "width": a.get("width"),
                "height": a.get("height"),
                "loading": a.get("loading"),
                "fetchpriority": a.get("fetchpriority"),
            })
        if tag == "a":
            self.links.append({"href": a.get("href", ""), "text": ""})
        if tag == "script":
            if a.get("type", "").lower() == "application/ld+json":
                self._in_jsonld = True
                self._jsonld_buffer = []
            elif not a.get("src"):
                self.inline_scripts += 1
        if tag in ("script", "link", "img", "source"):
            attr = "href" if tag == "link" else "src"
            if a.get(attr):
                item = {"tag": tag, "attribute": attr, "value": a[attr]}
                self.assets.append(item)
                if tag == "script":
                    self.scripts.append(a[attr])

    def handle_data(self, data):
        if self._in_jsonld:
            self._jsonld_buffer.append(data)
        if self._in_title:
            self.title += data
        if self._heading is not None:
            self._heading[1] += data
        if self.links:
            self.links[-1]["text"] += data

    def handle_endtag(self, tag):
        if tag == "script" and self._in_jsonld:
            raw_jsonld = "".join(self._jsonld_buffer).strip()
            try:
                self.jsonld.append({"valid_json": True, "data": json.loads(raw_jsonld)})
            except (ValueError, TypeError):
                self.jsonld.append({"valid_json": False})
            self._in_jsonld = False
            self._jsonld_buffer = []
        if tag == "title":
            self._in_title = False
        if self._heading and tag == self._heading[0]:
            self.headings.append({"tag": self._heading[0], "text": self._heading[1].strip()})
            self._heading = None

def collect_docs(docs_root: Path, base_root: Path):
    cms, seo, seen = [], [], set()
    if not docs_root.is_dir():
        return cms, seo, {"found": False, "root": str(docs_root)}
    candidates = []
    for rel in CMS_DOCS + SEO_DOCS:
        candidates.append(docs_root / rel)
    # Include adjacent SEO guidance and page-builder architecture documents without
    # indiscriminately ingesting historical archives or unrelated module internals.
    for p in walk_files(docs_root, TEXT_SUFFIXES):
        rel = p.relative_to(docs_root).as_posix().lower()
        if (("order-chatgpt/" in rel and any(h in rel for h in SEO_HINTS))
                or ("architecture/" in rel and ("page" in rel or "section" in rel))):
            candidates.append(p)
    # AkamPack SEO guidance is a secondary technical reference. Keep workflow
    # instructions explicitly scoped so the HTML generator never becomes an order worker.
    akam_seo_sources = [
        ("order-chatgpt/seo/README.md", "operational-reference-only"),
        ("order-chatgpt/seo/SEO_70_STAGE_IMPLEMENTATION.md", "sitewide-seo-architecture-reference"),
        ("order-chatgpt/seo/SEO_NEXT_30_STAGES.md", "sitewide-seo-architecture-reference"),
        ("order-chatgpt/content_studio/writing-standards/RESEARCH_SEO_AND_TAXONOMY.md", "content-and-research-guidance"),
    ]
    for rel, scope in akam_seo_sources:
        source_path = base_root / rel
        if source_path.is_file():
            candidates.append(source_path)
    for path in candidates:
        if path in seen or not path.is_file():
            continue
        seen.add(path)
        raw, error = read_text(path)
        if path.is_relative_to(docs_root):
            rel = path.relative_to(docs_root).as_posix()
        else:
            rel = "akampack/" + path.relative_to(base_root).as_posix()
        item = {"path": str(path), "relative_path": rel, "bytes": path.stat().st_size}
        if path.is_relative_to(base_root):
            item["scope"] = "AkamPack technical reference only; do not transfer brand facts or SEO order workflow into generated HTML."
        if error:
            item["warning"] = error
        else:
            item["text"] = raw
        if any(h in rel.lower() for h in SEO_HINTS) or rel in SEO_DOCS:
            seo.append(item)
        else:
            cms.append(item)
    return cms, seo, {"found": True, "root": str(docs_root)}

def analyze(site_root: Path, base_root: Path, tool_dir: Path):
    site_root, base_root, tool_dir = Path(site_root), Path(base_root), Path(tool_dir)
    docs_root = base_root.parent / "docs-cms"
    published = base_root / "published" / "fa"
    assets = base_root / "assets"
    cms_docs, seo_docs, docs_status = collect_docs(docs_root, base_root)

    css_files, js_files, asset_inventory = {}, {}, []
    css_classes, css_ids, css_vars = set(), set(), set()
    css_class_sources, js_class_sources = {}, {}
    dynamic_js_classes, data_attributes = set(), set()
    for path in walk_files(assets, CODE_SUFFIXES):
        rel = path.relative_to(assets).as_posix()
        asset_inventory.append({"path": rel, "bytes": path.stat().st_size})
        if path.suffix.lower() == ".css":
            raw, error = read_text(path)
            if error:
                css_files[rel] = {"warning": error}
                continue
            classes, ids = css_selectors(raw)
            variables = set(re.findall(r"--([\w-]+)\s*:", strip_css_comments(raw)))
            css_classes.update(classes); css_ids.update(ids); css_vars.update(variables)
            for class_name in classes:
                css_class_sources.setdefault(class_name, []).append(rel)
            css_files[rel] = {
                "classes": sorted(classes), "ids": sorted(ids),
                "variables": sorted(variables),
                "media_queries": len(re.findall(r"@media\b", raw)),
                "bytes": path.stat().st_size,
            }
        elif path.suffix.lower() in {".js", ".mjs"}:
            raw, error = read_text(path)
            if error:
                js_files[rel] = {"warning": error}
                continue
            class_literals = set(re.findall(
                r"""(?:classList\.(?:add|remove|toggle|contains)|className\s*=|className\s*\+=)\s*(?:\(\s*)?["']([_a-zA-Z][\w-]*)""",
                raw
            ))
            data_attributes.update(re.findall(r"""dataset\.([a-zA-Z][\w-]*)""", raw))
            dynamic_js_classes.update(class_literals)
            for class_name in class_literals:
                js_class_sources.setdefault(class_name, []).append(rel)
            js_files[rel] = {
                "bytes": path.stat().st_size,
                "class_literals": sorted(class_literals),
                "data_attributes": sorted(set(re.findall(r"""dataset\.([a-zA-Z][\w-]*)""", raw))),
                "uses_dom_ready": bool(re.search(r"DOMContentLoaded|readyState", raw)),
            }

    pages, html_classes, html_ids, tags = {}, Counter(), Counter(), Counter()
    all_images, all_local_assets = [], []
    if published.is_dir():
        for path in walk_files(published, {".html", ".htm"}):
            raw, error = read_text(path, limit=8_000_000)
            if error:
                pages[path.relative_to(published).as_posix()] = {"warning": error}
                continue
            parser = MarkupScan()
            try:
                parser.feed(raw)
            except Exception as exc:
                parser_error = str(exc)
            else:
                parser_error = None
            rel = path.relative_to(published).as_posix()
            meta_by_name = {}
            for item in parser.meta:
                key = item.get("name") or item.get("property") or item.get("http-equiv")
                if key:
                    meta_by_name[key.lower()] = item.get("content", "")
            canonical = parser.canonical
            page = {
                "bytes": path.stat().st_size, "title": parser.title.strip(),
                "meta": meta_by_name, "canonical": canonical, "hreflang": parser.hreflang,
                "jsonld": parser.jsonld,
                "h1_count": parser.h1_count, "headings": parser.headings,
                "classes": dict(parser.classes), "ids": dict(parser.ids),
                "tags": dict(parser.tags), "images": parser.images,
                "links": parser.links, "assets": parser.assets,
                "inline_style_count": parser.inline_styles,
                "inline_handler_count": parser.inline_handlers,
                "inline_script_count": parser.inline_scripts,
                "parser_warning": parser_error,
            }
            pages[rel] = page
            html_classes.update(parser.classes); html_ids.update(parser.ids); tags.update(parser.tags)
            all_images.extend({"page": rel, **item} for item in parser.images)
            for item in parser.assets:
                value = item["value"]
                if value.startswith(("/", "./", "../")):
                    all_local_assets.append({"page": rel, **item})

    combined_classes = css_classes | dynamic_js_classes
    class_pages = {}
    for page_name, page in pages.items():
        for class_name in page.get("classes", {}):
            class_pages.setdefault(class_name, []).append(page_name)
    class_usage = [
        {"class": name, "html_usage": count,
         "pages": class_pages.get(name, []),
         "css_files": css_class_sources.get(name, []),
         "js_files": js_class_sources.get(name, []),
         "css_defined": name in css_classes, "js_referenced": name in dynamic_js_classes,
         "name_review": ("long" if len(name) > 32 else
                         "many_segments" if len(name.split("-")) > 4 else None)}
        for name, count in html_classes.most_common()
    ]
    unmatched = [x for x in class_usage if not x["css_defined"] and not x["js_referenced"]]
    unused_css = sorted(name for name in css_classes if name not in html_classes and name not in dynamic_js_classes)
    missing_alt = [x for x in all_images if x.get("alt") is None]
    missing_dimensions = [x for x in all_images if not x.get("width") or not x.get("height")]
    pages_without_title = [name for name, page in pages.items() if not page.get("title")]
    pages_without_description = [name for name, page in pages.items()
        if not page.get("meta", {}).get("description")]
    pages_without_canonical = [name for name, page in pages.items() if not page.get("canonical")]
    pages_without_og = [name for name, page in pages.items()
        if not page.get("meta", {}).get("og:title") or not page.get("meta", {}).get("og:description")]
    pages_without_twitter_card = [name for name, page in pages.items()
        if not page.get("meta", {}).get("twitter:card")]
    pages_noindex = [name for name, page in pages.items()
        if "noindex" in page.get("meta", {}).get("robots", "").lower()]
    title_groups, description_groups = {}, {}
    for name, page in pages.items():
        title = page.get("title", "").strip().casefold()
        description = page.get("meta", {}).get("description", "").strip().casefold()
        if title:
            title_groups.setdefault(title, []).append(name)
        if description:
            description_groups.setdefault(description, []).append(name)
    duplicate_titles = [names for names in title_groups.values() if len(names) > 1]
    duplicate_descriptions = [names for names in description_groups.values() if len(names) > 1]
    pages_h1_anomalies = [
        {"page": name, "h1_count": page.get("h1_count")}
        for name, page in pages.items() if page.get("h1_count") != 1
    ]

    out = tool_dir / "output"
    out.mkdir(parents=True, exist_ok=True)
    def dump(name, value):
        (out / name).write_text(json.dumps(value, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")

    dump("cms-rules-index.json", cms_docs)
    dump("seo-rules-index.json", seo_docs)
    dump("html-patterns.json", {
        "published_root": str(published), "pages": pages,
        "class_usage": class_usage, "ids": html_ids.most_common(),
        "tags": tags.most_common(), "sample_pages": list(pages)[:20],
    })
    dump("code-intelligence.json", {
        "assets_root": str(assets), "css": css_files, "js": js_files,
        "asset_inventory": asset_inventory,
        "css_classes": sorted(css_classes), "css_ids": sorted(css_ids),
        "css_variables": sorted(css_vars), "dynamic_js_classes": sorted(dynamic_js_classes),
        "css_class_sources": css_class_sources, "js_class_sources": js_class_sources,
        "data_attributes": sorted(data_attributes),
        "html_classes_without_css_or_js_match": unmatched,
        "css_classes_not_seen_in_published_html": unused_css,
    })
    dump("class-library.json", {
        "purpose": "Reuse candidates, not a guarantee that every class is safe in every context.",
        "classes": class_usage,
        "classes_defined_in_css_but_not_seen_in_html": unused_css,
        "html_classes_without_static_css_or_js_match": unmatched,
    })
    dump("seo-baseline.json", {
        "published_pages": len(pages), "pages_without_title": pages_without_title,
        "pages_without_description": pages_without_description,
        "pages_without_canonical": pages_without_canonical,
        "pages_without_open_graph": pages_without_og,
        "pages_without_twitter_card": pages_without_twitter_card,
        "pages_with_noindex": pages_noindex,
        "duplicate_titles": duplicate_titles, "duplicate_descriptions": duplicate_descriptions,
        "pages_with_h1_count_other_than_one": pages_h1_anomalies,
        "pages_without_hreflang": [name for name, page in pages.items() if not page.get("hreflang")],
        "pages_with_invalid_jsonld": [name for name, page in pages.items() if any(not item.get("valid_json") for item in page.get("jsonld", []))],
        "images_missing_alt": missing_alt, "images_missing_dimensions": missing_dimensions,
    })

    report = [
        "# CMS, SEO and code intelligence", "",
        f"- CMS documentation: {docs_status['root']} (found: {docs_status['found']}; {len(cms_docs)} documents)",
        f"- SEO guidance documents: {len(seo_docs)}",
        f"- Published Persian HTML root: {published} ({len(pages)} pages)",
        f"- Shared asset root: {assets} ({len(asset_inventory)} CSS/JS/font/icon files)",
        f"- CSS class selectors: {len(css_classes)}; CSS variables: {len(css_vars)}",
        f"- Classes used by published HTML: {len(html_classes)}",
        f"- HTML classes without a static CSS/JS match: {len(unmatched)} (review only; dynamic selectors may be missed)",
        f"- CSS classes not observed in published HTML: {len(unused_css)} (not automatically dead code)",
        "",
        "## Transfer and implementation rules",
        "- Technical rules come from docs-cms; facts and identity for a new site come only from that site's docs-brand.",
        "- AkamPack published HTML is a structural and compatibility reference, not a source of facts for another brand.",
        "- Reuse a class only after confirming its CSS definition and relevant JS behavior.",
        "- HTML class presence alone does not prove a class is styled or safe to reuse.",
        "- Never automatically delete or rewrite existing classes, CSS, JS, or source assets.",
        "- New page-exclusive CSS/JS belongs in its named page block; genuinely shared rules belong in shared sections.",
        "- SEO workflow/order management is not part of HTML generation; only public-page SEO requirements are extracted.",
        "- Static analysis is not a browser test and does not certify runtime behavior.",
        "",
        "## CSS and JS files",
    ]
    report += [f"- {name}" for name in sorted(asset_inventory[i]["path"] for i in range(len(asset_inventory)))]
    report += ["", "## CMS documents"] + [f"- {item['relative_path']}" for item in cms_docs]
    report += ["", "## SEO documents"] + [f"- {item['relative_path']} ({item.get('scope', 'public SEO guidance')})" for item in seo_docs]
    report += ["", "## SEO baseline observations",
        f"- Pages without title: {len(pages_without_title)}",
        f"- Pages without meta description: {len(pages_without_description)}",
        f"- Pages without canonical: {len(pages_without_canonical)}",
        f"- Pages without Open Graph title/description: {len(pages_without_og)}",
        f"- Pages with duplicate titles/descriptions: {len(duplicate_titles)}/{len(duplicate_descriptions)}",
        f"- Pages marked noindex: {len(pages_noindex)}",
        f"- Pages whose H1 count is not exactly one: {len(pages_h1_anomalies)}",
        f"- Images without alt attribute: {len(missing_alt)}",
        f"- Images without explicit width/height: {len(missing_dimensions)}",
        "",
        "These observations describe the current published sample; they are not copied blindly as ideal rules.",
    ]
    (out / "CMS_CODE_INTELLIGENCE.md").write_text("\n".join(report) + "\n", encoding="utf-8")
    return {
        "cms_documents": len(cms_docs), "seo_documents": len(seo_docs),
        "published_html_pages": len(pages), "asset_files": len(asset_inventory),
        "css_classes": len(css_classes), "html_classes": len(html_classes),
        "html_classes_without_css_or_js_match": len(unmatched),
        "seo_baseline_pages_without_description": len(pages_without_description),
    }
