import json
import sys
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(HERE))
from html_intelligence import MarkupScan, analyze


class MarkupScanTests(unittest.TestCase):
    def test_extracts_classes_ids_headings_and_assets(self):
        parser = MarkupScan()
        parser.feed('<main id="main" class="wrap page"><h1>Sample title</h1><img src="/media/a.webp"><link href="/assets/site.css"></main>')
        self.assertEqual(parser.classes["wrap"], 1)
        self.assertEqual(parser.ids["main"], 1)
        self.assertEqual(parser.headings[0]["text"], "Sample title")
        self.assertEqual(len(parser.assets), 2)


class IntelligenceTests(unittest.TestCase):
    def test_analyze_builds_indexes_without_modifying_sources(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            base = root / "akampack"
            site = root / "new-site"
            tool = root / "html tools"
            (base / "assets").mkdir(parents=True)
            (base / "published" / "fa").mkdir(parents=True)
            (base / "order-chatgpt" / "seo").mkdir(parents=True)
            (root / "docs-cms" / "website-development").mkdir(parents=True)
            (site / "docs-brand").mkdir(parents=True)
            (base / "assets" / "style.css").write_text(".wrap { max-width: 1240px; } :root { --space: 1rem; }", encoding="utf-8")
            (base / "assets" / "site.js").write_text("document.documentElement.dataset.ready='1';", encoding="utf-8")
            (base / "published" / "fa" / "index.html").write_text('<main class="wrap"><h1>Home</h1></main>', encoding="utf-8")
            (root / "docs-cms" / "website-development" / "DEVELOPMENT_STANDARDS.md").write_text("# Rules\nReuse classes.", encoding="utf-8")
            (base / "order-chatgpt" / "seo" / "SEO_70_STAGE_IMPLEMENTATION.md").write_text("# SEO rules", encoding="utf-8")
            result = analyze(site, base, tool)
            self.assertEqual(result["published_html_pages"], 1)
            self.assertEqual(result["css_classes"], 1)
            self.assertTrue((tool / "output" / "html-patterns.json").is_file())
            self.assertTrue((tool / "output" / "CMS_CODE_INTELLIGENCE.md").is_file())
            data = json.loads((tool / "output" / "code-intelligence.json").read_text(encoding="utf-8"))
            self.assertIn("wrap", data["css"]["style.css"]["classes"])
            self.assertEqual((base / "assets" / "style.css").read_text(encoding="utf-8"), ".wrap { max-width: 1240px; } :root { --space: 1rem; }")


if __name__ == "__main__":
    unittest.main()
