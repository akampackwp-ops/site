import sys, tempfile, unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from browser_audit import _normalize_url, summarize_snapshots, summarize_responsive_patterns, SNAPSHOT_SCRIPT

class BrowserAuditTests(unittest.TestCase):
    def test_snapshot_captures_computed_cascade_and_inherited_style_evidence(self):
        self.assertIn("computedStyle:computedValues", SNAPSHOT_SCRIPT)
        self.assertIn("ancestorComputedStyles:ancestors", SNAPSHOT_SCRIPT)
        self.assertIn("stylesheetIndex:sheetIndex", SNAPSHOT_SCRIPT)
        self.assertIn("sourceOrder:order", SNAPSHOT_SCRIPT)
        self.assertIn("inaccessibleStylesheets", SNAPSHOT_SCRIPT)
        self.assertIn("CSS.supports(rule.conditionText)", SNAPSHOT_SCRIPT)
        self.assertIn("computedValue:computed.getPropertyValue(prop)", SNAPSHOT_SCRIPT)

    def test_local_html_is_converted_to_file_url(self):
        with tempfile.TemporaryDirectory() as tmp:
            page = Path(tmp) / "index.html"
            page.write_text("<html></html>", encoding="utf-8")
            self.assertTrue(_normalize_url(page).startswith("file://"))

    def test_missing_local_target_fails(self):
        with tempfile.TemporaryDirectory() as tmp:
            with self.assertRaises(SystemExit):
                _normalize_url(Path(tmp) / "missing.html")

    def test_summary_reports_viewport_specific_problems(self):
        snapshots = [
            {"name": "desktop", "snapshot": {"horizontalOverflow": False, "sections": [1], "brokenImages": [], "fonts": {"status": "loaded"}}, "page_errors": [], "failed_requests": []},
            {"name": "mobile", "snapshot": {"horizontalOverflow": True, "sections": [1, 2], "brokenImages": [{"src": "bad.png"}], "fonts": {"status": "loading"}}, "page_errors": ["boom"], "failed_requests": [{"url": "bad.png"}]}
        ]
        summary = summarize_snapshots(snapshots)
        self.assertEqual(summary["horizontal_overflow_viewports"], ["mobile"])
        self.assertEqual(len(summary["broken_images"]), 1)
        self.assertEqual(summary["page_errors"], 1)

        self.assertEqual(summary["failed_requests"], 1)

    def test_summary_keeps_lazy_load_warmup_per_viewport(self):
        summary = summarize_snapshots([
            {"name": "mobile", "snapshot": {
                "horizontalOverflow": False, "sections": [], "brokenImages": [],
                "fonts": {"status": "loaded"},
                "lazy_load_warmup": {"image_count": 8, "loaded_images": 7,
                                     "pending_images": 1, "scroll_restored": True}
            }, "page_errors": [], "failed_requests": []}
        ])
        self.assertEqual(summary["lazy_load"]["mobile"]["image_count"], 8)
        self.assertEqual(summary["lazy_load"]["mobile"]["loaded_images"], 7)
        self.assertTrue(summary["lazy_load"]["mobile"]["scroll_restored"])


    def test_summary_reports_text_clipping_and_small_targets_per_viewport(self):
        summary = summarize_snapshots([
            {"name": "mobile", "snapshot": {
                "horizontalOverflow": False, "sections": [], "brokenImages": [],
                "fonts": {"status": "loaded"},
                "layoutDiagnostics": {
                    "textClippingCandidates": [{"id": "heading"}],
                    "smallTouchTargets": [{"id": "menu"}]
                }
            }, "page_errors": [], "failed_requests": []}
        ])
        self.assertEqual(summary["text_clipping_candidates"]["mobile"], 1)
        self.assertEqual(summary["small_touch_targets"]["mobile"], 1)

    def test_summary_prioritizes_floating_overlaps_and_layout_candidates(self):
        summary = summarize_snapshots([
            {"name": "mobile", "snapshot": {
                "horizontalOverflow": True,
                "sections": [], "brokenImages": [{"src": "broken.webp"}],
                "fonts": {"status": "loaded"},
                "layoutDiagnostics": {
                    "textClippingCandidates": [{"id": "title", "cssEvidence": {"matchedRules": [{"selector": ".hero h1"}]}}],
                    "smallTouchTargets": [{"id": "menu", "cssEvidence": {"matchedRules": [{"selector": ".menu-button"}]}}],
                    "floatingControlOverlaps": [{"floating": {"id": "sticky-cta", "cssEvidence": {"matchedRules": [{"selector": ".sticky-cta"}]}}, "other": {"id": "menu"}}]
                }
            }, "page_errors": [], "failed_requests": []}
        ])
        self.assertEqual(summary["floating_control_overlaps"]["mobile"], 1)
        self.assertEqual(
            [x["type"] for x in summary["priority_findings"]],
            ["horizontal-overflow", "broken-images", "floating-control-overlap",
             "text-clipping-candidate", "small-touch-target"]
        )
        self.assertEqual(summary["priority_findings"][0]["priority"], "high")
        self.assertEqual(summary["css_rule_evidence"]["mobile"], 3)


    def test_responsive_patterns_group_same_element_across_viewports(self):
        def item(scroll_difference, condition):
            return {
                "id": "hero-title", "tag": "h1", "classes": ["hero__title"],
                "text": "Welcome", "scrollDifference": scroll_difference,
                "cssEvidence": {"matchedRules": [{
                    "selector": ".hero__title", "source": "page-new.css",
                    "context": [{"condition": condition, "status": "active"}]
                }]}
            }
        snapshots = [
            {"name": "desktop", "snapshot": {"layoutDiagnostics": {
                "textClippingCandidates": [item(12, "(min-width: 1200px)")]
            }}},
            {"name": "mobile", "snapshot": {"layoutDiagnostics": {
                "textClippingCandidates": [item(28, "(max-width: 600px)")]
            }}},
        ]
        patterns = summarize_responsive_patterns(snapshots)
        self.assertEqual(len(patterns), 1)
        self.assertEqual(patterns[0]["viewports"], ["desktop", "mobile"])
        self.assertEqual(patterns[0]["scope"], "multiple_viewports")
        self.assertEqual(patterns[0]["measurements"]["mobile"]["scroll_difference"], 28)
        self.assertEqual(len(patterns[0]["css_contexts"]), 2)
        summary = summarize_snapshots(snapshots)
        self.assertEqual(len(summary["responsive_patterns"]), 1)

    def test_section_responsive_summary_attributes_descendant_issues(self):
        from browser_audit import summarize_responsive_sections
        section = {"tag": "section", "id": "hero", "classes": ["hero"],
                   "text": "Hero introduction", "documentRect": {"x": 0, "y": 100, "width": 360, "height": 500}}
        heading = {"tag": "h1", "id": "hero-title", "classes": ["title"],
                   "text": "Welcome", "rect": {"x": 20, "y": 120, "width": 300, "height": 40},
                   "scrollDifference": 18,
                   "cssEvidence": {"matchedRules": [{"selector": ".title", "source": "hero-new.css",
                       "context": [{"condition": "(max-width: 600px)", "status": "active"}]}]}}
        snapshots = [
            {"name": "mobile", "snapshot": {"visualRegions": [section],
                "layoutDiagnostics": {"textClippingCandidates": [heading]}}},
            {"name": "tablet", "snapshot": {"visualRegions": [section],
                "layoutDiagnostics": {"textClippingCandidates": [dict(heading, scrollDifference=8)]}}},
        ]
        rows = summarize_responsive_sections(snapshots)
        self.assertEqual(len(rows), 1)
        self.assertEqual(rows[0]["section"]["id"], "hero")
        self.assertEqual(rows[0]["viewports"], ["mobile", "tablet"])
        self.assertEqual(rows[0]["finding_count"], 2)
        self.assertEqual(rows[0]["selectors"], [".title"])
        self.assertEqual(rows[0]["scope"], "multiple_viewports")

    def test_section_responsive_summary_ignores_uncontained_elements(self):
        from browser_audit import summarize_responsive_sections
        snapshots = [{"name": "mobile", "snapshot": {
            "visualRegions": [{"tag": "section", "id": "hero",
                "documentRect": {"x": 0, "y": 0, "width": 100, "height": 100}}],
            "layoutDiagnostics": {"textClippingCandidates": [{
                "tag": "h1", "id": "outside", "rect": {"x": 500, "y": 500, "width": 100, "height": 30}
            }]}
        }}]
        self.assertEqual(summarize_responsive_sections(snapshots), [])

    def test_section_dependency_map_finds_shared_classes_and_selectors(self):
        from browser_audit import summarize_section_dependencies
        def section(sid, y, class_name):
            return {"tag": "section", "id": sid, "classes": ["layout", class_name],
                    "text": sid, "documentRect": {"x": 0, "y": y, "width": 360, "height": 300},
                    "cssEvidence": {"matchedRules": [{"selector": ".layout", "source": "shared.css"}]}}
        def child(y, sid):
            return {"tag": "div", "id": sid, "classes": ["shared-card"],
                    "documentRect": {"x": 20, "y": y, "width": 200, "height": 80},
                    "cssEvidence": {"matchedRules": [{"selector": ".shared-card", "source": "shared.css"}]}}
        regions = [section("hero", 0, "hero"), child(30, "card-a"),
                   section("features", 400, "features"), child(430, "card-b")]
        result = summarize_section_dependencies([{"name": "desktop", "snapshot": {"visualRegions": regions}}])
        self.assertEqual(len(result["sections"]), 2)
        self.assertEqual(result["shared_class_tokens"][0]["value"], "layout")
        self.assertIn(".layout", [x["value"] for x in result["shared_selectors"]])
        self.assertIn("shared.css", [x["value"] for x in result["shared_stylesheet_sources"]])
        self.assertIn("shared-card", [x["value"] for x in result["shared_class_tokens"]])

    def test_section_dependency_map_does_not_call_single_use_shared(self):
        from browser_audit import summarize_section_dependencies
        region = {"tag": "section", "id": "only", "classes": ["unique"],
                  "documentRect": {"x": 0, "y": 0, "width": 200, "height": 200}}
        result = summarize_section_dependencies([{"name": "mobile", "snapshot": {"visualRegions": [region]}}])
        self.assertEqual(result["shared_class_tokens"], [])
        self.assertEqual(result["shared_selectors"], [])
        self.assertEqual(result["shared_stylesheet_sources"], [])

    def test_responsive_patterns_keep_duplicate_elements_separate_without_ids(self):
        element = {"tag": "button", "classes": ["action"], "text": "Send",
                   "targetWidth": 32, "targetHeight": 36}
        patterns = summarize_responsive_patterns([
            {"name": "mobile", "snapshot": {"layoutDiagnostics": {
                "smallTouchTargets": [dict(element), dict(element)]
            }}}
        ])
        self.assertEqual(len(patterns), 2)
        self.assertEqual(patterns[0]["scope"], "single_observed_viewport")
        self.assertIn("occurrence:", patterns[0]["identity"])

    def test_responsive_patterns_do_not_treat_missing_viewport_signal_as_pass(self):
        snapshots = [
            {"name": "mobile", "snapshot": {"layoutDiagnostics": {
                "textClippingCandidates": [{"id": "title", "tag": "h1", "text": "Title"}]
            }}},
            {"name": "desktop", "snapshot": {"layoutDiagnostics": {
                "textClippingCandidates": []
            }}},
        ]
        pattern = summarize_responsive_patterns(snapshots)[0]
        self.assertEqual(pattern["viewports"], ["mobile"])
        self.assertIn("not proof of correctness", pattern["interpretation"])


if __name__ == "__main__":
    unittest.main()
