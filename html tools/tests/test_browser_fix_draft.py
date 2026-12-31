import json, sys, tempfile, unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from browser_fix_draft import build_browser_fix_draft


class BrowserFixDraftTests(unittest.TestCase):
    def make_fixture(self, root):
        base = Path(root)
        output = base / "output"
        pages = output / "pages"
        pages.mkdir(parents=True)
        (output / "style-new.css").write_text(
            "/* demo.html */\n.menu { min-height: 44px; }\n/* END demo.html */\n",
            encoding="utf-8"
        )
        audit = base / "audit.json"
        audit.write_text(json.dumps({
            "summary": {
                "priority_findings": [
                    {"viewport": "mobile", "type": "small-touch-target", "priority": "medium"}
                ],
                "responsive_patterns": [{
                    "kind": "small-touch-target", "element": {"id": "menu", "tag": "button", "classes": ["menu-button"]},
                    "viewports": ["mobile"], "scope": "single_observed_viewport",
                    "interpretation": "Observed on mobile only; absence elsewhere is not proof of correctness.",
                    "css_contexts": [{"viewport": "mobile", "condition": "(max-width: 600px)", "status": "active"}]
                }]
            },
            "snapshots": [{
                "name": "mobile",
                "snapshot": {"layoutDiagnostics": {
                    "smallTouchTargets": [{
                        "tag": "button", "id": "menu", "classes": ["menu-button"],
                        "text": "Menu", "rect": {"width": 32, "height": 32},
                        "targetWidth": 32, "targetHeight": 32,
                        "cssEvidence": {"matchedRules": [{
                            "source": (output / "style-new.css").as_uri(),
                            "selector": ".menu-button",
                            "context": ["(max-width: 600px)"],
                            "declarations": [{"property": "min-height", "value": "32px"}]
                        }], "inlineDeclarations": []}
                    }]
                }}
            }]
        }), encoding="utf-8")
        return output, audit

    def test_builds_review_packet_and_verifies_isolated_asset(self):
        with tempfile.TemporaryDirectory() as tmp:
            output, audit = self.make_fixture(tmp)
            result = build_browser_fix_draft(audit, "demo.html", output)
            data = json.loads(Path(result["json_path"]).read_text(encoding="utf-8"))
            self.assertEqual(data["status"], "review_required_no_patch_generated")
            self.assertEqual(data["finding_count"], 1)
            finding = data["findings"][0]
            self.assertEqual(finding["priority"], "medium")
            self.assertEqual(finding["editable_targets"], ["style-new.css"])
            self.assertFalse(finding["patch"]["created"])
            self.assertFalse(data["change_control"]["source_files_modified"])
            self.assertEqual(data["responsive_patterns"][0]["viewports"], ["mobile"])
            self.assertIn("Cross-viewport context", Path(result["markdown_path"]).read_text(encoding="utf-8"))
            self.assertTrue(Path(result["markdown_path"]).is_file())

    def test_external_stylesheet_is_never_marked_editable(self):
        with tempfile.TemporaryDirectory() as tmp:
            output, audit = self.make_fixture(tmp)
            doc = json.loads(audit.read_text(encoding="utf-8"))
            doc["snapshots"][0]["snapshot"]["layoutDiagnostics"]["smallTouchTargets"][0]["cssEvidence"]["matchedRules"][0]["source"] = "https://cdn.example.test/site.css"
            audit.write_text(json.dumps(doc), encoding="utf-8")
            result = build_browser_fix_draft(audit, "demo.html", output)
            data = json.loads(Path(result["json_path"]).read_text(encoding="utf-8"))
            self.assertEqual(data["findings"][0]["editable_targets"], [])

    def test_rejects_invalid_audit_shape(self):
        with tempfile.TemporaryDirectory() as tmp:
            output = Path(tmp) / "output"
            output.mkdir()
            audit = Path(tmp) / "bad.json"
            audit.write_text("{}", encoding="utf-8")
            with self.assertRaises(SystemExit):
                build_browser_fix_draft(audit, "demo.html", output)


if __name__ == "__main__":
    unittest.main()
