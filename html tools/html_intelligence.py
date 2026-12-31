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
        self.classes, self.ids, self.tags, self.data_attributes = Counter(), Counter(), Counter(), Counter()
        self.assets, self.meta, self.headings = [], [], []
        self.images, self.links, self.scripts, self.script_refs = [], [], [], []
        self.canonical = ""
        self.hreflang = []
        self.aria_refs, self.iframes = [], []
        self.duplicate_class_tokens, self.structural_classes = [], []
        self._in_jsonld = False
        self._jsonld_buffer = []
        self._in_head = False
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
        if tag == "head":
            self._in_head = True
        self.tags[tag] += 1
        for attr_name in a:
            if attr_name.lower().startswith('data-'):
                self.data_attributes[attr_name.lower()] += 1
        class_tokens = a.get("class", "").split()
        for token in class_tokens:
            self.classes[token] += 1
        duplicates = [token for token, count in Counter(class_tokens).items() if count > 1]
        if duplicates:
            self.duplicate_class_tokens.extend(duplicates)
        if tag in {"body", "main"} and class_tokens:
            self.structural_classes.append({"tag": tag, "classes": class_tokens})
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
        for attr in ("aria-controls", "aria-labelledby", "aria-describedby", "aria-owns", "for"):
            if a.get(attr):
                self.aria_refs.extend({"attribute": attr, "target": value} for value in a[attr].split())
        if tag == "iframe":
            self.iframes.append({"src": a.get("src", ""), "title": a.get("title")})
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
                    self.script_refs.append({
                        "src": a[attr], "type": a.get("type", ""),
                        "async": "async" in a, "defer": "defer" in a,
                        "nomodule": "nomodule" in a,
                        "placement": "head" if self._in_head else "body-or-after-head",
                    })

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
        if tag == "head":
            self._in_head = False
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

def _resolve_script_asset(src, assets_root, known_paths):
    """Resolve a local HTML script URL conservatively to one file under assets."""
    from urllib.parse import unquote, urlsplit
    parsed = urlsplit(str(src))
    if parsed.scheme or parsed.netloc:
        return None, "external"
    path = unquote(parsed.path).lstrip("/")
    candidates = []
    if path:
        candidates.extend([path, path.removeprefix("assets/")])
    matches = []
    for candidate in candidates:
        if candidate in known_paths and candidate not in matches:
            matches.append(candidate)
    if not matches and path:
        basename = Path(path).name
        basename_matches = [item for item in known_paths if Path(item).name == basename]
        if len(basename_matches) == 1:
            matches = basename_matches
    if len(matches) == 1:
        return matches[0], "resolved"
    if len(matches) > 1:
        return None, "ambiguous"
    return None, "not-found"


def build_javascript_dependency_graph(pages, js_files, assets_root):
    """Infer literal script loading, module imports and DOM hooks without executing JS."""
    assets_root = Path(assets_root)
    known = set(js_files)
    nodes, edges, unresolved = {}, [], []
    page_loads = {}
    def node(key, kind, **details):
        nodes.setdefault(key, {"id": key, "kind": kind, **details})
    def edge(source, target, relation, evidence):
        edges.append({"from": source, "to": target, "relation": relation, "evidence": evidence})
    import_pattern = re.compile(
        r"""(?:\bimport\s*(?:[^;]*?\s+from\s*)?|\bexport\s+[^;]*?\s+from\s*|\brequire\s*\()\s*["']([^"']+)["']"""
    )
    selector_patterns = [
        ("getElementById", re.compile(r"""\bgetElementById\s*\(\s*["']([^"']+)["']\s*\)""")),
        ("querySelector", re.compile(r"""\bquerySelector(?:All)?\s*\(\s*["']([^"']+)["']\s*\)""")),
        ("closest", re.compile(r"""\.closest\s*\(\s*["']([^"']+)["']\s*\)""")),
    ]
    for page_name, page in pages.items():
        page_id = "page:" + page_name
        node(page_id, "html-page", path=page_name)
        page_loads[page_name] = []
        for index, ref in enumerate(page.get("script_refs", [])):
            src = ref.get("src", "")
            resolved, status = _resolve_script_asset(src, assets_root, known)
            script_id = "script:" + (resolved if resolved else src or f"inline:{page_name}:{index}")
            node(script_id, "javascript-file" if resolved else ("external-script" if status == "external" else "unresolved-script"),
                 path=resolved or src, resolution=status)
            edge(page_id, script_id, "loads-script", {
                "html_order": index, "async": bool(ref.get("async")),
                "defer": bool(ref.get("defer")), "type": ref.get("type", ""),
                "nomodule": bool(ref.get("nomodule")), "src": src
            })
            page_loads[page_name].append({"src": src, "resolved_asset": resolved, "resolution": status,
                                          "html_order": index, "async": bool(ref.get("async")),
                                          "defer": bool(ref.get("defer")), "type": ref.get("type", ""),
                                          "placement": ref.get("placement", "unknown")})
            if status not in {"resolved", "external"}:
                unresolved.append({"page": page_name, "src": src, "reason": status})
    file_summaries = {}
    for rel in sorted(known):
        raw, error = read_text(assets_root / rel)
        if error:
            file_summaries[rel] = {"warning": error}
            continue
        source_id = "script:" + rel
        node(source_id, "javascript-file", path=rel)
        imports = []
        for match in import_pattern.finditer(raw):
            specifier = match.group(1)
            if specifier.startswith((".", "/")):
                from urllib.parse import urlsplit
                clean = urlsplit(specifier).path
                base = (Path(rel).parent / clean).as_posix()
                candidates = [base]
                if not Path(base).suffix:
                    candidates.extend(base + ext for ext in (".js", ".mjs", ".json", "/index.js", "/index.mjs"))
                resolved = next((candidate for candidate in candidates if candidate in known), None)
                imports.append({"specifier": specifier, "resolved_asset": resolved,
                                "resolution": "resolved" if resolved else "not-found"})
                target_id = "script:" + (resolved or specifier)
                node(target_id, "javascript-file" if resolved else "unresolved-module", path=resolved or specifier)
                edge(source_id, target_id, "imports-module", "literal import/export/require specifier")
                if not resolved:
                    unresolved.append({"asset": rel, "specifier": specifier, "reason": "module-not-found"})
            else:
                imports.append({"specifier": specifier, "resolved_asset": None, "resolution": "package-or-bare"})
        selectors = []
        for kind, pattern in selector_patterns:
            for match in pattern.finditer(raw):
                selectors.append({"api": kind, "selector": match.group(1)})
        event_names = sorted(set(re.findall(r"""\baddEventListener\s*\(\s*["']([a-zA-Z][\w:-]*)["']""", raw)))
        data_names = sorted(set(re.findall(r"""\bdataset\.([a-zA-Z][\w]*)""", raw)))
        dataset_writes = sorted(set(re.findall(
            r"""\bdataset\.([a-zA-Z][\w]*)\s*(?:=(?!=)|\+=|\|\|=|&&=|\?\?=)""", raw
        )))
        dataset_write_shapes = {}
        for match in re.finditer(r"""\bdataset\.([a-zA-Z][\w]*)\s*=(?!=)\s*([^;\n]+)""", raw):
            expression = match.group(2).strip()
            if re.fullmatch(r"""["'][^"']*["']""", expression):
                shape = "string-literal"
            elif re.fullmatch(r"-?\d+(?:\.\d+)?", expression):
                shape = "number-coerced-to-string"
            elif expression in ("true", "false"):
                shape = "boolean-coerced-to-string"
            elif expression == "null":
                shape = "null-coerced-to-string"
            elif expression.startswith("JSON.stringify("):
                shape = "json-text"
            else:
                shape = "unknown-expression-string-coercion"
            dataset_write_shapes.setdefault(match.group(1), set()).add(shape)
        dataset_read_expectations = {}
        for match in re.finditer(r"""\b(JSON\.parse|Number|parseInt|parseFloat|Boolean)\s*\(\s*[^()]*?\.dataset\.([a-zA-Z][\w]*)""", raw):
            expected = {"JSON.parse":"json", "Number":"number", "parseInt":"number", "parseFloat":"number", "Boolean":"boolean"}[match.group(1)]
            dataset_read_expectations.setdefault(match.group(2), set()).add(expected)

        storage_reads = sorted(set(
            re.findall(r"""\b(?:localStorage|sessionStorage)\.getItem\s*\(\s*["']([^"']+)["']""", raw)
            + re.findall(r"""\b(?:localStorage|sessionStorage)\s*\[\s*["']([^"']+)["']\s*\]""", raw)
        ))
        storage_writes = sorted(set(
            re.findall(r"""\b(?:localStorage|sessionStorage)\.setItem\s*\(\s*["']([^"']+)["']""", raw)
            + re.findall(r"""\b(?:localStorage|sessionStorage)\s*\[\s*["']([^"']+)["']\s*\]\s*=(?!=)""", raw)
        ))
        storage_write_shapes = {}
        for match in re.finditer(r"""\b(?:localStorage|sessionStorage)\.setItem\s*\(\s*["']([^"']+)["']\s*,\s*([^,)]+)""", raw):
            expression = match.group(2).strip()
            if re.fullmatch(r"""["'][^"']*["']""", expression):
                shape = "string-literal"
            elif re.fullmatch(r"-?\d+(?:\.\d+)?", expression):
                shape = "number-literal"
            elif expression in ("true", "false"):
                shape = "boolean-literal"
            elif expression == "null":
                shape = "null-literal"
            elif expression.startswith("JSON.stringify({"):
                shape = "json-object"
            elif expression.startswith("JSON.stringify(["):
                shape = "json-array"
            else:
                shape = "unknown-expression"
            storage_write_shapes.setdefault(match.group(1), set()).add(shape)
        storage_read_expectations = {}
        for match in re.finditer(r"""\b(JSON\.parse|Number|String|Boolean)\s*\(\s*(?:localStorage|sessionStorage)\.getItem\s*\(\s*["']([^"']+)["']""", raw):
            expected = {"JSON.parse":"json", "Number":"number", "String":"string", "Boolean":"boolean"}[match.group(1)]
            storage_read_expectations.setdefault(match.group(2), set()).add(expected)

        class_names = sorted(set(re.findall(
            r"""(?:classList\.(?:add|remove|toggle|contains)|className\s*=|className\s*\+=)\s*(?:\(\s*)?["']([_a-zA-Z][\w-]*)""", raw
        )))
        function_declarations = sorted(set(
            re.findall(r"\bfunction\s+([A-Za-z_$][\w$]*)\s*\(", raw)
            + re.findall(r"\b(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?(?:function\b|(?:\([^)]*\)|[A-Za-z_$][\w$]*)\s*=>)", raw)
        ))
        function_calls = sorted(set(
            re.findall(r"(?<![\w$.])([A-Za-z_$][\w$]*)\s*\(", raw)
        ))
        global_assignments = sorted(set(
            re.findall(r"\b(?:window|globalThis)\s*\.\s*([A-Za-z_$][\w$]*)\s*=", raw)
            + re.findall(r'\b(?:window|globalThis)\s*\[\s*["\']([A-Za-z_$][\w$]*)["\']\s*\]\s*=', raw)
        ))
        global_reads = sorted(set(
            re.findall(r"\b(?:window|globalThis)\s*\.\s*([A-Za-z_$][\w$]*)\b", raw)
            + re.findall(r'\b(?:window|globalThis)\s*\[\s*["\']([A-Za-z_$][\w$]*)["\']\s*\]', raw)
        ))
        # Conservative same-file TDZ/order hints for let/const/class bindings.
        code_only = re.sub(
            r"""//[^\n]*|/\*.*?\*/|'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*" """.strip(),
            lambda match: re.sub(r"[^\n]", " ", match.group(0)),
            raw, flags=re.S
        )
        binding_findings = []
        binding_pattern = re.compile(r"\b(?:let|const|class)\s+([A-Za-z_$][\w$]*)")
        for declaration in binding_pattern.finditer(code_only):
            symbol = declaration.group(1)
            before = code_only[:declaration.start()]
            use_pattern = re.compile(r"(?<![\w$.])" + re.escape(symbol) + r"(?![\w$])")
            uses = list(use_pattern.finditer(before))
            if uses:
                binding_findings.append({
                    "symbol": symbol,
                    "binding_kind": declaration.group(0).split()[0],
                    "first_use_offset": uses[0].start(),
                    "declaration_offset": declaration.start(),
                    "uses_before_declaration": len(uses),
                    "status": "possible_temporal_dead_zone_or_ordering_issue",
                    "review_level": "same_file_use_before_lexical_declaration",
                    "interpretation": "A matching identifier occurs before a let/const/class declaration after comments and quoted strings are masked; scope and control flow are not resolved."
                })
        file_summaries[rel] = {
            "imports": imports, "dom_selectors": selectors,
            "event_types": event_names, "dataset_properties": data_names,
            "dataset_writes": dataset_writes,
            "dataset_write_shapes": {key: sorted(value) for key, value in dataset_write_shapes.items()},
            "dataset_read_expectations": {key: sorted(value) for key, value in dataset_read_expectations.items()},
            "storage_reads": storage_reads, "storage_writes": storage_writes,
            "storage_write_shapes": {key: sorted(value) for key, value in storage_write_shapes.items()},
            "storage_read_expectations": {key: sorted(value) for key, value in storage_read_expectations.items()},
            "class_literals": class_names,
            "function_declarations": function_declarations,
            "function_calls": function_calls,
            "global_assignments": global_assignments,
            "global_reads": global_reads,
            "use_before_lexical_declaration": binding_findings,
            "dom_ready_hooks": bool(re.search(r"DOMContentLoaded|readyState", raw)),
        }
    # Aggregate same-file lexical binding warnings for scripts loaded by each page.
    lexical_binding_order_findings = []
    for page_name, loads in page_loads.items():
        for load in loads:
            rel = load.get("resolved_asset")
            for finding in file_summaries.get(rel, {}).get("use_before_lexical_declaration", []):
                lexical_binding_order_findings.append({
                    "page": page_name, "script": rel, **finding
                })

    # Check common browser-library globals against the page's explicit script list.
    library_signatures = {
        "jQuery": [r"\bjQuery\b", r"(?<![\w$])\$(?=\s*[.(])"],
        "Swiper": [r"\bSwiper\b"], "gsap": [r"\bgsap\b"],
        "AOS": [r"\bAOS\b"], "bootstrap": [r"\bbootstrap\b"],
        "Splide": [r"\bSplide\b"], "Fancybox": [r"\bFancybox\b", r"\$\.fancybox\b"],
        "Chart": [r"\bnew\s+Chart\b"], "lottie": [r"\blottie\b"],
        "ScrollTrigger": [r"\bScrollTrigger\b"],
    }
    library_dependency_audit = {}
    for page_name, loads in page_loads.items():
        page_checks = []
        for library, patterns in library_signatures.items():
            users, providers = [], []
            for load in loads:
                rel = load.get("resolved_asset")
                raw, error = read_text(assets_root / rel) if rel else ("", "not-local")
                if not error and any(re.search(pattern, raw) for pattern in patterns):
                    users.append(rel)
                src = (load.get("src") or "").lower()
                aliases = [library.lower()]
                if library == "jQuery": aliases.extend(["jquery", "jquery.min"])
                if library == "Fancybox": aliases.append("fancybox")
                if library == "ScrollTrigger": aliases.append("scrolltrigger")
                assignment = (not error and bool(re.search(
                    r"\b(?:window|globalThis)\s*\.\s*" + re.escape(library) + r"\s*=", raw
                )))
                if any(alias in src for alias in aliases) or assignment:
                    providers.append({
                        "src": load.get("src"), "resolved_asset": rel,
                        "evidence": "script-url-name" if any(alias in src for alias in aliases)
                                    else "window-global-assignment"
                    })
            if users:
                page_checks.append({
                    "library_global": library, "used_by_scripts": sorted(set(users)),
                    "provider_evidence": providers,
                    "status": "provider-script-evidence-found" if providers else "no-provider-evidence-in-static-script-list",
                    "review_level": "probable_library_dependency",
                    "interpretation": "A familiar global reference was found; script URL or global assignment is supporting evidence only, not proof of successful initialization."
                })
        if page_checks:
            library_dependency_audit[page_name] = page_checks

    # Cross-file explicit browser-global property dependencies.
    cross_script_global_dependencies = []
    for page_name, loads in page_loads.items():
        ordered = [item for item in loads if item.get("resolved_asset") in file_summaries]
        for consumer_index, consumer in enumerate(ordered):
            consumer_rel = consumer["resolved_asset"]
            consumer_info = file_summaries[consumer_rel]
            reads = set(consumer_info.get("global_reads", [])) - set(consumer_info.get("global_assignments", []))
            for provider_index, provider in enumerate(ordered):
                if consumer_index == provider_index:
                    continue
                provider_rel = provider["resolved_asset"]
                provider_info = file_summaries[provider_rel]
                provided = set(provider_info.get("global_assignments", []))
                shared = sorted(reads & provided)
                if not shared:
                    continue
                if consumer.get("async") or provider.get("async"):
                    relation = "async-order-uncertain"
                elif (consumer.get("type") or "").lower() == "module" or (provider.get("type") or "").lower() == "module":
                    relation = "module-scope-or-execution-review"
                elif provider_index < consumer_index:
                    relation = "provider-listed-before-consumer"
                else:
                    relation = "provider-listed-after-consumer"
                cross_script_global_dependencies.append({
                    "page": page_name, "consumer_script": consumer_rel,
                    "provider_script": provider_rel, "global_properties": shared,
                    "execution_relation": relation,
                    "review_level": "explicit_cross_script_global_property_dependency",
                    "interpretation": "A window/globalThis property is assigned in one loaded script and read in another; conditional execution, overwrites and runtime scheduling are not proven."
                })

    # Cross-script DOM data-attribute and Web Storage hand-off candidates.
    cross_script_data_dependencies = []
    for page_name, loads in page_loads.items():
        ordered = [item for item in loads if item.get("resolved_asset") in file_summaries]
        for consumer_index, consumer in enumerate(ordered):
            consumer_rel = consumer["resolved_asset"]
            consumer_info = file_summaries[consumer_rel]
            for provider_index, provider in enumerate(ordered):
                if consumer_index == provider_index:
                    continue
                provider_rel = provider["resolved_asset"]
                provider_info = file_summaries[provider_rel]
                shared_dataset = sorted(set(consumer_info.get("dataset_properties", []))
                                        & set(provider_info.get("dataset_writes", [])))
                shared_storage = sorted(set(consumer_info.get("storage_reads", []))
                                        & set(provider_info.get("storage_writes", [])))
                if not shared_dataset and not shared_storage:
                    continue
                if consumer.get("async") or provider.get("async"):
                    relation = "async-order-uncertain"
                elif (consumer.get("type") or "").lower() == "module" or (provider.get("type") or "").lower() == "module":
                    relation = "module-or-isolated-context-review"
                elif provider_index < consumer_index:
                    relation = "provider-listed-before-consumer"
                else:
                    relation = "provider-listed-after-consumer"
                cross_script_data_dependencies.append({
                    "page": page_name, "consumer_script": consumer_rel,
                    "provider_script": provider_rel,
                    "dataset_properties": shared_dataset,
                    "storage_keys": shared_storage,
                    "execution_relation": relation,
                    "review_level": "cross_script_dom_or_storage_data_handoff_candidate",
                    "interpretation": "Matching dataset property or literal Web Storage key is static evidence only; scripts may target different elements, branches, frames or execution contexts."
                })

    # Summarize literal data lineage across all scripts loaded by each page.
    data_lineage = []
    for page_name, loads in page_loads.items():
        ordered = [item for item in loads if item.get("resolved_asset") in file_summaries]
        channels = {}
        for load in ordered:
            rel = load["resolved_asset"]
            info = file_summaries[rel]
            for channel, keys in (
                ("webStorage", info.get("storage_writes", [])),
                ("dataset", info.get("dataset_writes", [])),
            ):
                for key in keys:
                    channels.setdefault((channel, key), {"writers": [], "readers": []})
                    channels[(channel, key)]["writers"].append({
                        "script": rel, "html_order": load.get("html_order"),
                        "async": load.get("async", False), "module": (load.get("type") or "").lower() == "module"
                    })
            for channel, keys in (
                ("webStorage", info.get("storage_reads", [])),
                ("dataset", info.get("dataset_properties", [])),
            ):
                for key in keys:
                    channels.setdefault((channel, key), {"writers": [], "readers": []})
                    channels[(channel, key)]["readers"].append({
                        "script": rel, "html_order": load.get("html_order"),
                        "async": load.get("async", False), "module": (load.get("type") or "").lower() == "module",
                        "possible_dom_selectors": [item.get("selector") for item in info.get("dom_selectors", [])]
                    })
        for (channel, key), participants in sorted(channels.items()):
            if not participants["writers"] or not participants["readers"]:
                continue
            writer_orders = [x["html_order"] for x in participants["writers"] if x["html_order"] is not None]
            reader_orders = [x["html_order"] for x in participants["readers"] if x["html_order"] is not None]
            uncertain = any(x["async"] or x["module"] for x in participants["writers"] + participants["readers"])
            if uncertain:
                order_status = "execution-order-or-scope-uncertain"
            elif writer_orders and reader_orders and min(writer_orders) > min(reader_orders):
                order_status = "reader-listed-before-writer"
            else:
                order_status = "static-order-compatible-or-overlapping"
            writer_shapes = sorted({shape for writer in participants["writers"] for shape in file_summaries.get(writer["script"], {}).get("storage_write_shapes", {}).get(key, [])})
            reader_shapes = sorted({shape for reader in participants["readers"] for shape in file_summaries.get(reader["script"], {}).get("storage_read_expectations", {}).get(key, [])})
            compatible_pairs = {
                ("json-object", "json"), ("json-array", "json"),
                ("string-literal", "string"), ("number-literal", "number"),
                ("boolean-literal", "boolean"),
            }
            if channel == "dataset":
                writer_shapes = sorted({shape for writer in participants["writers"] for shape in file_summaries.get(writer["script"], {}).get("dataset_write_shapes", {}).get(key, [])})
                reader_shapes = sorted({shape for reader in participants["readers"] for shape in file_summaries.get(reader["script"], {}).get("dataset_read_expectations", {}).get(key, [])})
                if not writer_shapes or not reader_shapes or any("unknown" in shape for shape in writer_shapes):
                    compatibility = "insufficient_static_evidence"
                elif all((shape == "json-text" and expected == "json") or (shape in ("number-coerced-to-string", "string-literal") and expected == "number") or (shape == "boolean-coerced-to-string" and expected == "boolean") for shape in writer_shapes for expected in reader_shapes):
                    compatibility = "static_shape_appears_compatible"
                else:
                    compatibility = "possible_value_shape_mismatch"
            elif not writer_shapes or not reader_shapes or "unknown-expression" in writer_shapes:
                compatibility = "insufficient_static_evidence"
            elif all((shape, expected) in compatible_pairs for shape in writer_shapes for expected in reader_shapes):
                compatibility = "static_shape_appears_compatible"
            else:
                compatibility = "possible_value_shape_mismatch"
            data_lineage.append({
                "page": page_name, "channel": channel, "key_or_property": key,
                "writers": participants["writers"], "readers": participants["readers"],
                "order_status": order_status,
                "writer_value_shapes": writer_shapes,
                "reader_expected_shapes": reader_shapes,
                "value_compatibility": compatibility,
                "review_level": "static_data_lineage_candidate",
                "interpretation": "This is a name-based lineage hypothesis. It does not prove the same DOM element, successful write, value shape, branch execution, or actual runtime consumption."
            })

    # Find cross-file function-call dependencies among classic page scripts.
    # This is intentionally limited to obvious literal declarations and call syntax.
    symbol_dependencies = []
    for page_name, loads in page_loads.items():
        ordered = [item for item in loads if item.get("resolved_asset") in file_summaries]
        for caller_index, caller in enumerate(ordered):
            caller_rel = caller["resolved_asset"]
            caller_info = file_summaries[caller_rel]
            declared_here = set(caller_info.get("function_declarations", []))
            calls = set(caller_info.get("function_calls", []))
            for provider_index, provider in enumerate(ordered):
                if caller_index == provider_index:
                    continue
                provider_rel = provider["resolved_asset"]
                provider_info = file_summaries[provider_rel]
                provided = set(provider_info.get("function_declarations", []))
                shared_calls = sorted(calls & provided - declared_here)
                if not shared_calls:
                    continue
                caller_type = (caller.get("type") or "").strip().lower()
                provider_type = (provider.get("type") or "").strip().lower()
                caller_module = caller_type == "module"
                provider_module = provider_type == "module"
                if caller_module or provider_module:
                    execution_relation = "module-scope-not-assumed-global"
                elif provider.get("async") or caller.get("async"):
                    execution_relation = "async-order-uncertain"
                elif provider_index < caller_index:
                    execution_relation = "provider-listed-before-caller"
                else:
                    execution_relation = "provider-listed-after-caller"
                symbol_dependencies.append({
                    "page": page_name, "caller_script": caller_rel,
                    "provider_script": provider_rel, "symbols": shared_calls,
                    "execution_relation": execution_relation,
                    "review_level": "cross_script_function_dependency_candidate",
                    "interpretation": "A literal call in one file matches a function declaration in another; scope, conditional loading, and runtime execution are not proven."
                })
    # Estimate browser scheduling semantics and flag obvious DOM-ready ordering risks.
    execution_timing = {}
    for page_name, loads in page_loads.items():
        page_entries = []
        for load in loads:
            rel = load.get("resolved_asset")
            script_type = (load.get("type") or "").strip().lower()
            is_module = script_type == "module"
            is_async = bool(load.get("async"))
            is_defer = bool(load.get("defer"))
            nomodule = bool(load.get("nomodule"))
            if is_async:
                scheduling = "async-independent-completion-order"
            elif is_module:
                scheduling = "module-deferred-by-default"
            elif is_defer:
                scheduling = "defer-document-order-after-parse"
            elif nomodule:
                scheduling = "nomodule-classic-when-supported-browser-allows"
            else:
                scheduling = "classic-parser-blocking"
            info = file_summaries.get(rel, {}) if rel else {}
            has_dom_queries = bool(info.get("dom_selectors"))
            has_ready_hook = bool(info.get("dom_ready_hooks"))
            placement = load.get("placement", "unknown")
            risks = []
            if scheduling == "classic-parser-blocking" and placement == "head" and has_dom_queries and not has_ready_hook:
                risks.append("head_blocking_script_queries_dom_without_detected_ready_guard")
            if is_async and has_dom_queries and not has_ready_hook:
                risks.append("async_script_queries_dom_without_detected_ready_guard")
            if is_async and len(loads) > 1:
                risks.append("async_completion_order_may_differ_from_html_order")
            page_entries.append({
                "src": load.get("src"), "resolved_asset": rel, "html_order": load.get("html_order"),
                "placement": placement, "scheduling": scheduling, "has_literal_dom_queries": has_dom_queries,
                "has_detected_dom_ready_hook": has_ready_hook, "review_flags": risks,
            })
        execution_timing[page_name] = page_entries
    # Match only simple literal selectors against static HTML on pages loading the script.
    selector_matches = {}
    for page_name, loads in page_loads.items():
        page = pages.get(page_name, {})
        page_result = {}
        for load in loads:
            rel = load.get("resolved_asset")
            if not rel or rel not in file_summaries:
                continue
            matches = []
            for item in file_summaries[rel].get("dom_selectors", []):
                selector = item.get("selector", "").strip()
                api = item.get("api")
                target_kind, count = "complex-or-dynamic", None
                if api == "getElementById":
                    target_kind, count = "id", page.get("ids", {}).get(selector, 0)
                elif api == "querySelector" and re.fullmatch(r"#[A-Za-z_][\w-]*", selector):
                    target_kind, count = "id", page.get("ids", {}).get(selector[1:], 0)
                elif api == "querySelector" and re.fullmatch(r"\.[A-Za-z_][\w-]*", selector):
                    target_kind, count = "class", page.get("classes", {}).get(selector[1:], 0)
                elif api == "querySelector" and re.fullmatch(r"\[data-[A-Za-z0-9_-]+\]", selector):
                    target_kind, count = "data-attribute", page.get("data_attributes", {}).get(selector[1:-1].lower(), 0)
                status = ("matched" if count else "not-found") if count is not None else "not-evaluated"
                matches.append({"api": api, "selector": selector, "target_kind": target_kind,
                                "markup_match_count": count, "status": status})
                if count:
                    target_id = "html-target:" + page_name + ":" + target_kind + ":" + selector
                    node(target_id, "html-selector-target", page=page_name, selector=selector,
                         target_kind=target_kind, markup_count=count)
                    edge("script:" + rel, target_id, "queries-markup-target",
                         "literal selector matched against static HTML inventory")
            page_result[rel] = matches
        if page_result:
            selector_matches[page_name] = page_result
    # Match literal dataset property access against data-* attributes in page markup.
    dataset_markup_matches = {}
    for page_name, loads in page_loads.items():
        page = pages.get(page_name, {})
        page_result = {}
        for load in loads:
            rel = load.get("resolved_asset")
            if not rel or rel not in file_summaries:
                continue
            info = file_summaries[rel]
            properties = sorted(set(info.get("dataset_properties", [])) | set(info.get("dataset_writes", [])))
            contracts = []
            for prop in properties:
                attr = "data-" + re.sub(r"([A-Z])", lambda match: "-" + match.group(1).lower(), prop)
                count = page.get("data_attributes", {}).get(attr, 0)
                roles = []
                if prop in info.get("dataset_writes", []):
                    roles.append("write")
                if prop in info.get("dataset_properties", []):
                    roles.append("read-or-reference")
                status = "matched" if count else "not-found"
                contracts.append({
                    "dataset_property": prop, "html_attribute": attr,
                    "markup_match_count": count, "roles": roles, "status": status,
                })
                if count:
                    target_id = "html-target:" + page_name + ":data-attribute:" + attr
                    node(target_id, "html-dataset-target", page=page_name, attribute=attr, markup_count=count)
                    edge("script:" + rel, target_id, "references-dataset-markup",
                         "literal dataset property mapped to equivalent data-* attribute")
            page_result[rel] = contracts
        if page_result:
            dataset_markup_matches[page_name] = page_result

    # Surface shared DOM touchpoints among scripts loaded by the same page.
    # These are review signals, not proof of competing handlers or broken behavior.
    interaction_conflicts = []
    for page_name, loads in page_loads.items():
        loaded = [item.get("resolved_asset") for item in loads
                  if item.get("resolved_asset") in file_summaries]
        for left_index, left in enumerate(loaded):
            for right in loaded[left_index + 1:]:
                left_info, right_info = file_summaries[left], file_summaries[right]
                left_classes, right_classes = set(left_info.get("class_literals", [])), set(right_info.get("class_literals", []))
                left_selectors = {(x.get("api"), x.get("selector")) for x in left_info.get("dom_selectors", [])}
                right_selectors = {(x.get("api"), x.get("selector")) for x in right_info.get("dom_selectors", [])}
                left_data, right_data = set(left_info.get("dataset_properties", [])), set(right_info.get("dataset_properties", []))
                left_events, right_events = set(left_info.get("event_types", [])), set(right_info.get("event_types", []))
                shared_classes = sorted(left_classes & right_classes)
                shared_selectors = sorted([{"api": api, "selector": selector}
                                           for api, selector in left_selectors & right_selectors],
                                          key=lambda item: (item["api"], item["selector"]))
                shared_data = sorted(left_data & right_data)
                shared_events = sorted(left_events & right_events)
                if shared_classes or shared_selectors or shared_data or shared_events:
                    interaction_conflicts.append({
                        "page": page_name, "scripts": [left, right],
                        "shared_class_mutations": shared_classes,
                        "shared_dom_selectors": shared_selectors,
                        "shared_dataset_properties": shared_data,
                        "shared_event_types": shared_events,
                        "review_level": "potential_shared_dom_touchpoints",
                        "interpretation": "Shared static references may be intentional; runtime order, listener targets and actual mutations are not established."
                    })
    return {
        "schema_version": 1, "status": "static_dependency_inference_requires_review",
        "pages": page_loads, "javascript_assets": file_summaries,
        "selector_markup_matches": selector_matches,
        "dataset_markup_matches": dataset_markup_matches,
        "script_execution_timing": execution_timing,
        "cross_script_symbol_dependencies": symbol_dependencies,
        "cross_script_global_dependencies": cross_script_global_dependencies,
        "cross_script_data_dependencies": cross_script_data_dependencies,
        "data_lineage": data_lineage,
        "library_global_dependencies": library_dependency_audit,
        "lexical_binding_order_findings": lexical_binding_order_findings,
        "potential_interaction_conflicts": interaction_conflicts,
        "nodes": sorted(nodes.values(), key=lambda item: item["id"]),
        "edges": sorted(edges, key=lambda item: (item["from"], item["relation"], item["to"])),
        "unresolved_references": unresolved,
        "limitations": [
            "Only literal script URLs, relative module specifiers, selector strings and event names are recognized.",
            "Dataset-to-markup matching maps literal camelCase dataset properties to kebab-case data-* attributes; it does not identify the runtime element or prove that a read/write executes.",
            "Computed paths, bundler manifests, dynamic imports, aliases, minified or generated runtime wiring may be missed.",
            "Bare module specifiers are recorded but not resolved because package metadata and bundler configuration are not interpreted.",
            "A script loading edge or selector string does not prove runtime execution, ownership, or successful interaction.",
            "Execution timing is inferred from script attributes and rough DOM-ready text patterns; it is not a full JavaScript control-flow analysis.",
            "A missing detected DOM-ready hook does not prove an error: scripts may run after markup, use delegated events, or initialize through another framework.",
            "JavaScript is read as text only and is never executed by this static analysis.",
            "Library-global checks cover a small set of common names and literal source usage; aliases, dynamically injected scripts and CDN indirection may be missed. A matching script URL or global assignment does not prove successful availability.",
            "Use-before-declaration findings are same-file lexical text heuristics after masking comments and quoted strings; nested scopes, destructuring, regex literals, template interpolation and control flow can produce false positives or omissions."
        ]
    }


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
                "data_attributes": dict(parser.data_attributes),
                "tags": dict(parser.tags), "images": parser.images,
                "links": parser.links, "assets": parser.assets, "script_refs": parser.script_refs,
                "inline_style_count": parser.inline_styles,
                "inline_handler_count": parser.inline_handlers,
                "inline_script_count": parser.inline_scripts,
                "duplicate_class_tokens": parser.duplicate_class_tokens,
                "structural_classes": parser.structural_classes,
                "aria_refs": parser.aria_refs,
                "iframes": parser.iframes,
                "parser_warning": parser_error,
            }
            pages[rel] = page
            html_classes.update(parser.classes); html_ids.update(parser.ids); tags.update(parser.tags)
            all_images.extend({"page": rel, **item} for item in parser.images)
            for item in parser.assets:
                value = item["value"]
                if value.startswith(("/", "./", "../")):
                    all_local_assets.append({"page": rel, **item})

    css_directional_findings = []
    rtl_letter_spacing_findings = []
    for css_path, css_info in css_files.items():
        if "warning" in css_info:
            continue
        raw, _ = read_text(assets / css_path)
        clean = strip_css_comments(raw or "")
        directional = sorted(set(re.findall(
            r"(?<![\w-])(?:margin|padding|border-(?:left|right)-(?:width|style|color)|inset|scroll-margin|scroll-padding)-(?:left|right)\s*:",
            clean, re.I
        ) + re.findall(r"(?<![\w-])(?:left|right|float|clear|text-align)\s*:\s*(?:left|right)", clean, re.I)))
        if directional:
            css_directional_findings.append({"file": css_path, "properties": directional})
        for block in re.finditer(r"([^{}]+)\{([^{}]*)\}", clean):
            selector, declarations = block.group(1), block.group(2)
            if re.search(r"(?:dir\s*=\s*['\"]?rtl|:lang\(\s*fa|\[lang\^?=\s*['\"]fa)", selector, re.I) and re.search(r"letter-spacing\s*:", declarations, re.I):
                rtl_letter_spacing_findings.append({"file": css_path, "selector": selector.strip()[:180]})
    aria_issues = []
    structural_class_findings = []
    duplicate_class_findings = []
    iframe_findings = []
    for page_name, page in pages.items():
        known_ids = set(page.get("ids", {}))
        for ref in page.get("aria_refs", []):
            if ref["target"] not in known_ids:
                aria_issues.append({"page": page_name, **ref})
        if page.get("structural_classes"):
            structural_class_findings.append({"page": page_name, "elements": page["structural_classes"]})
        if page.get("duplicate_class_tokens"):
            duplicate_class_findings.append({"page": page_name, "classes": page["duplicate_class_tokens"]})
        if page.get("iframes"):
            iframe_findings.append({"page": page_name, "iframes": page["iframes"]})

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

    js_dependency_graph = build_javascript_dependency_graph(pages, js_files, assets)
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
    dump("javascript-dependency-graph.json", js_dependency_graph)
    dump("code-intelligence.json", {
        "assets_root": str(assets), "css": css_files, "js": js_files,
        "javascript_dependency_graph": js_dependency_graph,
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
    dump("standards-findings.json", {
        "inline_styles": [{"page": name, "count": page.get("inline_style_count", 0)} for name, page in pages.items() if page.get("inline_style_count", 0)],
        "inline_event_handlers": [{"page": name, "count": page.get("inline_handler_count", 0)} for name, page in pages.items() if page.get("inline_handler_count", 0)],
        "inline_scripts": [{"page": name, "count": page.get("inline_script_count", 0)} for name, page in pages.items() if page.get("inline_script_count", 0)],
        "duplicate_class_tokens": duplicate_class_findings,
        "classes_on_body_or_main_review": structural_class_findings,
        "unresolved_accessibility_references": aria_issues,
        "iframes_for_review": iframe_findings,
        "physical_direction_css_for_review": css_directional_findings,
        "letter_spacing_in_rtl_rules_for_review": rtl_letter_spacing_findings,
        "note": "Static findings are review prompts, not automatic edit instructions. Some patterns may be valid CMS contracts or context-specific exceptions."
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
