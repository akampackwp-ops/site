import sys, unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from html_output_audit import audit_generated_html


class HtmlOutputAuditTests(unittest.TestCase):
    def fixture(self):
        spec = {
            "title": "About Company",
            "lang": "en",
            "dir": "ltr",
            "description": "A short description",
            "canonical": "/about",
            "sections": [
                {"type": "hero", "heading": "Welcome", "body": "Useful information", "href": "/contact", "cta_label": "Contact"},
                {"type": "prose", "heading": "Details", "paragraphs": ["A complete paragraph."]},
            ],
        }
        html = """<!doctype html>
<html lang="en" dir="ltr">
<head><meta charset="utf-8"><title>About Company</title><meta name="description" content="A short description"><link rel="canonical" href="/about"></head>
<body><main id="page-about"><section id="page-about-section-1"><h1>Welcome</h1><p>Useful information</p><a href="/contact">Contact</a></section><section id="page-about-section-2"><h2>Details</h2><p>A complete paragraph.</p></section></main></body>
</html>"""
        return spec, html

    def test_accepts_html_preserving_approved_structure_and_copy(self):
        spec, html = self.fixture()
        result = audit_generated_html(html, ".page-about { color:#111; }", "", spec, "about.html")
        self.assertEqual(result["status"], "passed", result["errors"])
        self.assertTrue(all(result["checks"].values()))

    def test_blocks_missing_copy_and_structure(self):
        spec, html = self.fixture()
        broken = html.replace("Useful information", "Changed content").replace('alt', 'alt')
        result = audit_generated_html(broken, ".page-about { color:#111; }", "", spec, "about.html")
        self.assertEqual(result["status"], "blocked")
        self.assertTrue(any("Approved specification content missing" in error for error in result["errors"]))

    def test_blocks_missing_image_alt_and_duplicate_ids(self):
        spec, html = self.fixture()
        spec["sections"][1]["paragraphs"] = ["A complete paragraph."]
        broken = html.replace("</main>", '<img src="/media/photo.jpg"><div id="page-about-section-1"></div></main>')
        result = audit_generated_html(broken, ".page-about { color:#111; }", "", spec, "about.html")
        self.assertEqual(result["status"], "blocked")
        self.assertTrue(any("alt attribute" in error for error in result["errors"]))
        self.assertTrue(any("Duplicate HTML IDs" in error for error in result["errors"]))

    def test_blocks_invalid_document_and_css(self):
        spec, html = self.fixture()
        result = audit_generated_html("<html><body><h1>Welcome</h1></body></html>", "broken {", "", spec, "about.html")
        self.assertEqual(result["status"], "blocked")
        self.assertTrue(any("unbalanced braces" in error for error in result["errors"]))
        self.assertTrue(any("main landmark" in error for error in result["errors"]))


if __name__ == "__main__":
    unittest.main()
