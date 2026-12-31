import json
import sys
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(HERE))
from html_intelligence import MarkupScan, analyze, css_selectors


class MarkupScanTests(unittest.TestCase):
    def test_javascript_graph_reports_shared_dom_touchpoints_between_page_scripts(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "one.js").write_text(
                'document.querySelector(".menu"); document.addEventListener("click", handler); '
                'node.classList.add("is-open");', encoding="utf-8"
            )
            (root / "two.js").write_text(
                'document.querySelector(".menu"); document.addEventListener("click", other); '
                'node.classList.remove("is-open");', encoding="utf-8"
            )
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [{"src": "/one.js"}, {"src": "/two.js"}]}},
                {"one.js": {}, "two.js": {}}, root
            )
        conflict = graph["potential_interaction_conflicts"][0]
        self.assertEqual(conflict["scripts"], ["one.js", "two.js"])
        self.assertEqual(conflict["shared_class_mutations"], ["is-open"])
        self.assertEqual(conflict["shared_event_types"], ["click"])
        self.assertEqual(conflict["shared_dom_selectors"][0]["selector"], ".menu")
        self.assertEqual(conflict["review_level"], "potential_shared_dom_touchpoints")

    def test_javascript_graph_does_not_report_conflict_without_shared_signals(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "one.js").write_text('document.querySelector(".one");', encoding="utf-8")
            (root / "two.js").write_text('document.querySelector(".two");', encoding="utf-8")
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [{"src": "/one.js"}, {"src": "/two.js"}]}},
                {"one.js": {}, "two.js": {}}, root
            )
        self.assertEqual(graph["potential_interaction_conflicts"], [])

    def test_javascript_graph_matches_literal_selectors_to_page_markup(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "main.js").write_text(
                'document.getElementById("menu"); document.querySelector(".nav-item"); '
                'document.querySelector("[data-toggle]"); document.querySelector("#missing");',
                encoding="utf-8"
            )
            pages = {
                "home.html": {
                    "script_refs": [{"src": "/main.js"}],
                    "ids": {"menu": 1}, "classes": {"nav-item": 2},
                    "data_attributes": {"data-toggle": 1}
                }
            }
            graph = build_javascript_dependency_graph(pages, {"main.js": {}}, root)
        matches = graph["selector_markup_matches"]["home.html"]["main.js"]
        by_selector = {item["selector"]: item for item in matches}
        self.assertEqual(by_selector["menu"]["status"], "matched")
        self.assertEqual(by_selector[".nav-item"]["markup_match_count"], 2)
        self.assertEqual(by_selector["[data-toggle]"]["status"], "matched")
        self.assertEqual(by_selector["#missing"]["status"], "not-found")

    def test_javascript_graph_marks_complex_selectors_not_evaluated(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "main.js").write_text('document.querySelector("main .card > a");', encoding="utf-8")
            graph = build_javascript_dependency_graph(
                {"page.html": {"script_refs": [{"src": "/main.js"}], "ids": {}, "classes": {}}},
                {"main.js": {}}, root
            )
        self.assertEqual(graph["selector_markup_matches"]["page.html"]["main.js"][0]["status"], "not-evaluated")

    def test_javascript_dependency_graph_resolves_page_scripts_and_relative_modules(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "js").mkdir()
            (root / "js" / "main.js").write_text(
                'import { init } from "./modules/menu"; document.getElementById("menu").addEventListener("click", init);',
                encoding="utf-8"
            )
            (root / "js" / "modules").mkdir()
            (root / "js" / "modules" / "menu.js").write_text(
                'document.querySelectorAll(".nav-item");', encoding="utf-8"
            )
            graph = build_javascript_dependency_graph(
                {"index.html": {"script_refs": [{"src": "/js/main.js", "defer": True}]}},
                {"js/main.js": {}, "js/modules/menu.js": {}}, root
            )
        self.assertEqual(graph["pages"]["index.html"][0]["resolved_asset"], "js/main.js")
        self.assertTrue(any(edge["relation"] == "imports-module" and edge["to"] == "script:js/modules/menu.js"
                            for edge in graph["edges"]))
        self.assertIn({"api": "getElementById", "selector": "menu"},
                      graph["javascript_assets"]["js/main.js"]["dom_selectors"])
        self.assertIn("click", graph["javascript_assets"]["js/main.js"]["event_types"])

    def test_javascript_dependency_graph_reports_missing_scripts(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            graph = build_javascript_dependency_graph(
                {"index.html": {"script_refs": [{"src": "/missing.js"}]}}, {}, Path(tmp)
            )
        self.assertEqual(graph["unresolved_references"][0]["reason"], "not-found")
        self.assertEqual(graph["pages"]["index.html"][0]["resolution"], "not-found")

    def test_extracts_classes_ids_headings_and_assets(self):
        parser = MarkupScan()
        parser.feed('<main id="main" class="wrap page"><h1>Sample title</h1><img src="/media/a.webp"><link href="/assets/site.css"></main>')
        self.assertEqual(parser.classes["wrap"], 1)
        self.assertEqual(parser.ids["main"], 1)
        self.assertEqual(parser.headings[0]["text"], "Sample title")
        self.assertEqual(len(parser.assets), 2)

    def test_css_parser_ignores_declaration_strings(self):
        classes, ids = css_selectors('.wrap, .button:hover { content: ".fake"; } #main { color: red; } :root { --space: 1rem; }')
        self.assertEqual(classes, {"wrap", "button"})
        self.assertEqual(ids, {"main"})


class IntelligenceTests(unittest.TestCase):
    def test_analyze_builds_indexes_without_modifying_sources(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            base = root / "akampack"
            site = root / "new-site"
            tool = root / "html tools"
            (base / "assets").mkdir(parents=True)
            (base / "published" / "fa").mkdir(parents=True)
            seo_root = root / "docs-cms" / "website-development" / "php-managed-website" / "order-chatgpt" / "seo"
            seo_root.mkdir(parents=True)
            (root / "docs-cms" / "website-development").mkdir(parents=True, exist_ok=True)
            (site / "docs-brand").mkdir(parents=True)
            css = ".wrap { max-width: 1240px; } :root { --space: 1rem; }"
            (base / "assets" / "style.css").write_text(css, encoding="utf-8")
            (base / "assets" / "site.js").write_text("document.documentElement.dataset.ready='1'; el.classList.add('is-active');", encoding="utf-8")
            html = '<html><head><title>Home</title><meta name="description" content="Home page"><link href="/" rel="canonical"><link rel="alternate" hreflang="fa" href="/"><script type="application/ld+json">{"@context":"https://schema.org","@type":"WebPage"}</script></head><body><main class="wrap wrap" aria-labelledby="missing" style="color:red"><h1>Home</h1><img src="/media/a.webp" alt="Product"></main></body></html>'
            (base / "published" / "fa" / "index.html").write_text(html, encoding="utf-8")
            (root / "docs-cms" / "website-development" / "DEVELOPMENT_STANDARDS.md").write_text("# Rules\nReuse classes.", encoding="utf-8")
            (seo_root / "README.md").write_text("# SEO rules", encoding="utf-8")
            (base / "order-chatgpt" / "seo").mkdir(parents=True)
            (base / "order-chatgpt" / "seo" / "README.md").write_text("# AkamPack SEO workflow reference", encoding="utf-8")
            result = analyze(site, base, tool)
            self.assertEqual(result["published_html_pages"], 1)
            self.assertEqual(result["css_classes"], 1)
            self.assertEqual(result["seo_documents"], 2)
            self.assertEqual(result["seo_baseline_pages_without_description"], 0)
            seo_baseline = json.loads((tool / "output" / "seo-baseline.json").read_text(encoding="utf-8"))
            self.assertEqual(seo_baseline["pages_without_canonical"], [])
            self.assertEqual(seo_baseline["pages_without_hreflang"], [])
            self.assertEqual(seo_baseline["pages_with_invalid_jsonld"], [])
            self.assertTrue((tool / "output" / "html-patterns.json").is_file())
            self.assertTrue((tool / "output" / "CMS_CODE_INTELLIGENCE.md").is_file())
            self.assertTrue((tool / "output" / "class-library.json").is_file())
            class_library = json.loads((tool / "output" / "class-library.json").read_text(encoding="utf-8"))
            wrap = next(item for item in class_library["classes"] if item["class"] == "wrap")
            self.assertEqual(wrap["css_files"], ["style.css"])
            self.assertEqual(wrap["pages"], ["index.html"])
            standards = json.loads((tool / "output" / "standards-findings.json").read_text(encoding="utf-8"))
            self.assertEqual(standards["inline_styles"][0]["page"], "index.html")
            self.assertEqual(standards["duplicate_class_tokens"][0]["classes"], ["wrap"])
            self.assertEqual(standards["unresolved_accessibility_references"][0]["target"], "missing")
            data = json.loads((tool / "output" / "code-intelligence.json").read_text(encoding="utf-8"))
            self.assertIn("wrap", data["css"]["style.css"]["classes"])
            self.assertIn("is-active", data["dynamic_js_classes"])
            self.assertNotIn("is-active", [x["class"] for x in data["html_classes_without_css_or_js_match"]])
            self.assertEqual((base / "assets" / "style.css").read_text(encoding="utf-8"), css)


if __name__ == "__main__":
    unittest.main()
