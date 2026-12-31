import json
import sys
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(HERE))
from html_intelligence import MarkupScan, analyze, css_selectors


class MarkupScanTests(unittest.TestCase):
    def test_javascript_graph_detects_cross_script_global_property_dependency(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "consumer.js").write_text(
                'console.log(window.siteConfig);', encoding="utf-8"
            )
            (root / "provider.js").write_text(
                'window.siteConfig = { ready: true };', encoding="utf-8"
            )
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [
                    {"src": "/consumer.js"}, {"src": "/provider.js"}
                ]}},
                {"consumer.js": {}, "provider.js": {}}, root
            )
        finding = graph["cross_script_global_dependencies"][0]
        self.assertEqual(finding["global_properties"], ["siteConfig"])
        self.assertEqual(finding["execution_relation"], "provider-listed-after-consumer")

    def test_javascript_graph_recognizes_global_this_bracket_assignment(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "consumer.js").write_text(
                'use(globalThis["featureFlags"]);', encoding="utf-8"
            )
            (root / "provider.js").write_text(
                'globalThis["featureFlags"] = {};', encoding="utf-8"
            )
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [
                    {"src": "/provider.js"}, {"src": "/consumer.js"}
                ]}},
                {"consumer.js": {}, "provider.js": {}}, root
            )
        finding = graph["cross_script_global_dependencies"][0]
        self.assertEqual(finding["global_properties"], ["featureFlags"])
        self.assertEqual(finding["execution_relation"], "provider-listed-before-consumer")

    def test_javascript_graph_detects_use_before_const_declaration(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "app.js").write_text(
                'console.log(menuState); const menuState = true;',
                encoding="utf-8"
            )
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [{"src": "/app.js"}]}},
                {"app.js": {}}, root
            )
        finding = graph["lexical_binding_order_findings"][0]
        self.assertEqual(finding["symbol"], "menuState")
        self.assertEqual(finding["binding_kind"], "const")
        self.assertEqual(
            finding["status"], "possible_temporal_dead_zone_or_ordering_issue"
        )

    def test_javascript_graph_ignores_comments_and_quoted_text_for_binding_order(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "app.js").write_text(
                '// menuState is documented here\\n'
                'const note = "menuState";\\n'
                'const menuState = true;',
                encoding="utf-8"
            )
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [{"src": "/app.js"}]}},
                {"app.js": {}}, root
            )
        self.assertEqual(graph["lexical_binding_order_findings"], [])

    def test_library_global_audit_flags_missing_provider_evidence(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "app.js").write_text('const slider = new Swiper(".gallery");', encoding="utf-8")
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [{"src": "/app.js"}]}},
                {"app.js": {}}, root
            )
        finding = graph["library_global_dependencies"]["home.html"][0]
        self.assertEqual(finding["library_global"], "Swiper")
        self.assertEqual(finding["status"], "no-provider-evidence-in-static-script-list")
        self.assertEqual(finding["used_by_scripts"], ["app.js"])

    def test_library_global_audit_recognizes_matching_vendor_script_url(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "app.js").write_text('new Swiper(".gallery");', encoding="utf-8")
            (root / "swiper-bundle.min.js").write_text('window.Swiper = function() {};', encoding="utf-8")
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [
                    {"src": "/app.js"}, {"src": "https://cdn.example/swiper-bundle.min.js"}
                ]}},
                {"app.js": {}, "swiper-bundle.min.js": {}}, root
            )
        finding = graph["library_global_dependencies"]["home.html"][0]
        self.assertEqual(finding["status"], "provider-script-evidence-found")
        self.assertEqual(finding["provider_evidence"][0]["evidence"], "script-url-name")

    def test_javascript_graph_detects_cross_script_function_dependencies_and_order(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "caller.js").write_text('initializeMenu();', encoding="utf-8")
            (root / "provider.js").write_text('function initializeMenu() { return true; }', encoding="utf-8")
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [
                    {"src": "/caller.js"}, {"src": "/provider.js"}
                ]}},
                {"caller.js": {}, "provider.js": {}}, root
            )
        dependency = graph["cross_script_symbol_dependencies"][0]
        self.assertEqual(dependency["caller_script"], "caller.js")
        self.assertEqual(dependency["provider_script"], "provider.js")
        self.assertEqual(dependency["symbols"], ["initializeMenu"])
        self.assertEqual(dependency["execution_relation"], "provider-listed-after-caller")

    def test_javascript_graph_marks_async_symbol_order_uncertain(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "caller.js").write_text('startFeature();', encoding="utf-8")
            (root / "provider.js").write_text('function startFeature() {}', encoding="utf-8")
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [
                    {"src": "/caller.js"}, {"src": "/provider.js", "async": True}
                ]}},
                {"caller.js": {}, "provider.js": {}}, root
            )
        self.assertEqual(
            graph["cross_script_symbol_dependencies"][0]["execution_relation"],
            "async-order-uncertain"
        )

    def test_javascript_graph_does_not_assume_module_function_is_global(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "caller.js").write_text('startFeature();', encoding="utf-8")
            (root / "provider.js").write_text('function startFeature() {}', encoding="utf-8")
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [
                    {"src": "/caller.js"}, {"src": "/provider.js", "type": "module"}
                ]}},
                {"caller.js": {}, "provider.js": {}}, root
            )
        self.assertEqual(
            graph["cross_script_symbol_dependencies"][0]["execution_relation"],
            "module-scope-not-assumed-global"
        )

    def test_javascript_graph_detects_cross_script_dataset_and_storage_handoffs(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "writer.js").write_text(
                'node.dataset.state = "ready"; localStorage.setItem("user-mode", "compact");',
                encoding="utf-8"
            )
            (root / "reader.js").write_text(
                'if (node.dataset.state) { localStorage.getItem("user-mode"); }',
                encoding="utf-8"
            )
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [
                    {"src": "/writer.js"}, {"src": "/reader.js"}
                ]}},
                {"writer.js": {}, "reader.js": {}}, root
            )
        dependency = graph["cross_script_data_dependencies"][0]
        self.assertEqual(dependency["provider_script"], "writer.js")
        self.assertEqual(dependency["consumer_script"], "reader.js")
        self.assertEqual(dependency["dataset_properties"], ["state"])
        self.assertEqual(dependency["storage_keys"], ["user-mode"])
        self.assertEqual(dependency["execution_relation"], "provider-listed-before-consumer")

    def test_javascript_graph_builds_page_level_data_lineage(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "write.js").write_text('localStorage.setItem("site-mode", "compact");', encoding="utf-8")
            (root / "read.js").write_text('const mode = localStorage.getItem("site-mode"); document.querySelector(".menu");', encoding="utf-8")
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [
                    {"src": "/write.js"}, {"src": "/read.js"}
                ]}},
                {"write.js": {}, "read.js": {}}, root
            )
        lineage = next(item for item in graph["data_lineage"] if item["key_or_property"] == "site-mode")
        self.assertEqual(lineage["channel"], "webStorage")
        self.assertEqual(lineage["writers"][0]["script"], "write.js")
        self.assertEqual(lineage["readers"][0]["script"], "read.js")
        self.assertEqual(lineage["order_status"], "static-order-compatible-or-overlapping")
        self.assertIn(".menu", lineage["readers"][0]["possible_dom_selectors"])

    def test_javascript_graph_flags_web_storage_value_shape_mismatch(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "write.js").write_text('localStorage.setItem("settings", "plain text");', encoding="utf-8")
            (root / "read.js").write_text('const settings = JSON.parse(localStorage.getItem("settings"));', encoding="utf-8")
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [{"src": "/write.js"}, {"src": "/read.js"}]}},
                {"write.js": {}, "read.js": {}}, root
            )
        lineage = next(item for item in graph["data_lineage"] if item["key_or_property"] == "settings")
        self.assertEqual(lineage["writer_value_shapes"], ["string-literal"])
        self.assertEqual(lineage["reader_expected_shapes"], ["json"])
        self.assertEqual(lineage["value_compatibility"], "possible_value_shape_mismatch")

    def test_javascript_graph_recognizes_json_storage_shape_as_compatible(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "write.js").write_text('localStorage.setItem("settings", JSON.stringify({theme: "dark"}));', encoding="utf-8")
            (root / "read.js").write_text('const settings = JSON.parse(localStorage.getItem("settings"));', encoding="utf-8")
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [{"src": "/write.js"}, {"src": "/read.js"}]}},
                {"write.js": {}, "read.js": {}}, root
            )
        lineage = next(item for item in graph["data_lineage"] if item["key_or_property"] == "settings")
        self.assertEqual(lineage["writer_value_shapes"], ["json-object"])
        self.assertEqual(lineage["value_compatibility"], "static_shape_appears_compatible")

    def test_javascript_graph_checks_dataset_json_contract(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "write.js").write_text('node.dataset.options = JSON.stringify({theme: "dark"});', encoding="utf-8")
            (root / "read.js").write_text('const options = JSON.parse(node.dataset.options);', encoding="utf-8")
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [{"src": "/write.js"}, {"src": "/read.js"}]}},
                {"write.js": {}, "read.js": {}}, root
            )
        lineage = next(item for item in graph["data_lineage"] if item["channel"] == "dataset")
        self.assertEqual(lineage["writer_value_shapes"], ["json-text"])
        self.assertEqual(lineage["reader_expected_shapes"], ["json"])
        self.assertEqual(lineage["value_compatibility"], "static_shape_appears_compatible")

    def test_javascript_graph_flags_dataset_json_parse_of_plain_string(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "write.js").write_text('node.dataset.options = "compact";', encoding="utf-8")
            (root / "read.js").write_text('const options = JSON.parse(node.dataset.options);', encoding="utf-8")
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [{"src": "/write.js"}, {"src": "/read.js"}]}},
                {"write.js": {}, "read.js": {}}, root
            )
        lineage = next(item for item in graph["data_lineage"] if item["channel"] == "dataset")
        self.assertEqual(lineage["value_compatibility"], "possible_value_shape_mismatch")

    def test_javascript_graph_marks_async_data_handoff_order_uncertain(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "writer.js").write_text('sessionStorage.setItem("theme", "dark");', encoding="utf-8")
            (root / "reader.js").write_text('sessionStorage.getItem("theme");', encoding="utf-8")
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": [
                    {"src": "/writer.js", "async": True}, {"src": "/reader.js"}
                ]}},
                {"writer.js": {}, "reader.js": {}}, root
            )
        self.assertEqual(
            graph["cross_script_data_dependencies"][0]["execution_relation"],
            "async-order-uncertain"
        )

    def test_script_timing_flags_blocking_head_dom_query(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "head.js").write_text('document.getElementById("menu");', encoding="utf-8")
            parser = MarkupScan()
            parser.feed('<html><head><script src="/head.js"></script></head><body><div id="menu"></div></body></html>')
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": parser.script_refs, "ids": {"menu": 1}, "classes": {}}},
                {"head.js": {}}, root
            )
        entry = graph["script_execution_timing"]["home.html"][0]
        self.assertEqual(entry["placement"], "head")
        self.assertEqual(entry["scheduling"], "classic-parser-blocking")
        self.assertIn("head_blocking_script_queries_dom_without_detected_ready_guard", entry["review_flags"])

    def test_script_timing_classifies_defer_async_and_module(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            for name in ("defer.js", "async.js", "module.js"):
                (root / name).write_text('document.querySelector(".menu");', encoding="utf-8")
            refs = [
                {"src": "/defer.js", "defer": True},
                {"src": "/async.js", "async": True},
                {"src": "/module.js", "type": "module"},
            ]
            graph = build_javascript_dependency_graph(
                {"home.html": {"script_refs": refs}}, 
                {"defer.js": {}, "async.js": {}, "module.js": {}}, root
            )
        entries = graph["script_execution_timing"]["home.html"]
        self.assertEqual(entries[0]["scheduling"], "defer-document-order-after-parse")
        self.assertEqual(entries[1]["scheduling"], "async-independent-completion-order")
        self.assertIn("async_completion_order_may_differ_from_html_order", entries[1]["review_flags"])
        self.assertEqual(entries[2]["scheduling"], "module-deferred-by-default")

    def test_markup_scan_records_script_head_or_body_placement(self):
        parser = MarkupScan()
        parser.feed('<html><head><script src="head.js"></script></head><body><script src="body.js"></script></body></html>')
        self.assertEqual(parser.script_refs[0]["placement"], "head")
        self.assertEqual(parser.script_refs[1]["placement"], "body-or-after-head")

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

    def test_javascript_dataset_properties_match_html_data_attributes(self):
        from html_intelligence import build_javascript_dependency_graph
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "main.js").write_text(
                'const mode = node.dataset.menuOpen; node.dataset.userId = "42"; node.dataset.missingFlag = true;',
                encoding="utf-8"
            )
            graph = build_javascript_dependency_graph(
                {"home.html": {
                    "script_refs": [{"src": "/main.js"}],
                    "data_attributes": {"data-menu-open": 1, "data-user-id": 2}
                }},
                {"main.js": {}}, root
            )
        matches = graph["dataset_markup_matches"]["home.html"]["main.js"]
        by_property = {item["dataset_property"]: item for item in matches}
        self.assertEqual(by_property["menuOpen"]["html_attribute"], "data-menu-open")
        self.assertEqual(by_property["menuOpen"]["status"], "matched")
        self.assertEqual(by_property["userId"]["markup_match_count"], 2)
        self.assertEqual(by_property["missingFlag"]["status"], "not-found")
        self.assertIn("write", by_property["missingFlag"]["roles"])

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
