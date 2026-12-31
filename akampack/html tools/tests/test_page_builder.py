import json,sys,tempfile,unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from page_builder import build_page, validate_spec

class PageBuilderTests(unittest.TestCase):
    def fixture(self,root):
        out=root/"output"; pages=out/"pages"; pages.mkdir(parents=True)
        page=pages/"about.html"
        page.write_text('<!doctype html>\n<html lang="fa" dir="rtl">\n<head>\n  <meta charset="utf-8">\n  <meta name="viewport" content="width=device-width, initial-scale=1">\n  <title></title>\n</head>\n<body>\n</body>\n</html>\n',encoding="utf-8")
        (out/"page-new.css").write_text("/* about.html */\n/* END about.html */\n",encoding="utf-8")
        (out/"style-new.css").write_text("/* about.html */\n/* END about.html */\n",encoding="utf-8")
        (out/"rtl-new.css").write_text("/* about.html */\n/* END about.html */\n",encoding="utf-8")
        (out/"script-new.js").write_text("// about.html\n// END about.html\n",encoding="utf-8")
        (out/"page-new.js").write_text("// about.html\n// END about.html\n",encoding="utf-8")
        site=root/"site"; (site/"docs-brand").mkdir(parents=True)
        (site/"docs-brand"/"facts.md").write_text("# Verified\nCapacity: 20 units.",encoding="utf-8")
        spec={"title":"About <Company>","lang":"fa","dir":"rtl","description":"A description",
          "design_tokens":{"content_width_px":1320,"corner_radius_px":12,"grid_gap_px":24},
          "canonical":"https://example.test/about","robots":"index,follow",
          "og_image":"/media/about.jpg","alternates":[{"lang":"en","href":"https://example.test/en/about"}],
          "sections":[{"type":"hero","heading":"Hello <script>","body":"Welcome & enjoy","eyebrow":"Intro","href":"/contact","cta_label":"Contact"},
            {"type":"feature-grid","heading":"Benefits","items":[{"title":"One","body":"First"},{"title":"Two","body":"Second"}]},
            {"type":"prose","heading":"Details","paragraphs":["Paragraph one","Paragraph two"]}],
          "claims":[{"text":"Capacity: 20 units","sources":["facts.md"]}]}
        sp=root/"spec.json"; sp.write_text(json.dumps(spec),encoding="utf-8")
        return out,site,sp,page
    def test_builds_semantic_escaped_html_and_scoped_css(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            result=build_page(out,"about.html",spec,site)
            html=page.read_text(encoding="utf-8")
            self.assertIn("&lt;Company&gt;",html)\n            self.assertIn("og:image",html)\n            self.assertIn("hreflang=\\"en\\"",html)\n            self.assertIn("name=\\"robots\\" content=\\"index,follow\\"",html)
            self.assertIn("&lt;script&gt;",html)
            self.assertIn("<main class=\"page-about\">",html)
            self.assertEqual(html.count("<h1>"),1)
            css=(out/"page-new.css").read_text()
            self.assertIn("page-about__grid", css)
            self.assertIn("1320px", css)
            self.assertIn("border-radius:12px", css)
            self.assertIn("gap:24px", css)
            self.assertEqual(result["sections"],3)
            ledger=json.loads(Path(result["claim_ledger"]).read_text())
            self.assertFalse(ledger["approval"]["claims_verified"])
    def test_rejects_unsupported_url_scheme_and_missing_image_alt(self):
        base={"title":"T","sections":[{"type":"hero","heading":"H","href":"javascript:alert(1)","cta_label":"Go"}]}
        with self.assertRaises(ValueError): validate_spec(base,"about.html","")
        base={"title":"T","sections":[{"type":"hero","heading":"H"},{"type":"image","heading":"Photo","src":"/x.jpg","alt":" "}]}
        with self.assertRaises(ValueError): validate_spec(base,"about.html","")
    def test_requires_single_first_hero(self):
        for sections in [
            [{"type":"prose","heading":"H"}],
            [{"type":"hero","heading":"H"},{"type":"hero","heading":"Again"}]
        ]:
            with self.assertRaises(ValueError): validate_spec({"title":"T","sections":sections},"about.html","")
    def test_claim_source_must_exist_under_docs_brand(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); (root/"docs-brand").mkdir()
            with self.assertRaises(ValueError):
                validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"}],
                  "claims":[{"text":"Fact","sources":["../../private.txt"]}]},"about.html",root)
    def test_rejects_windows_style_claim_path_and_requires_site_root(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); (root/"docs-brand").mkdir()
            for source in ["..\\\\secret.md","C:\\\\private\\\\facts.md"]:
                with self.assertRaises(ValueError):
                    validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"}],
                      "claims":[{"text":"Fact","sources":[source]}]},"about.html",root)
            with self.assertRaises(ValueError):
                validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"}],
                  "claims":[{"text":"Fact","sources":["facts.md"]}]},"about.html","")
    def test_rejects_invalid_robots_directive(self):
        with self.assertRaises(ValueError):
            validate_spec({"title":"T","robots":"index,follow;noarchive",
              "sections":[{"type":"hero","heading":"H"}]},"about.html","")

    def test_rejects_unsafe_design_token_ranges(self):
        with self.assertRaises(ValueError):
            validate_spec({"title":"T","sections":[{"type":"hero","heading":"H"}],
              "design_tokens":{"content_width_px":1240,"corner_radius_px":100}},"about.html","")

    def test_rejects_non_object_first_section_cleanly(self):
        with self.assertRaises(ValueError):
            validate_spec({"title":"T","sections":["not-an-object"]},"about.html","")

    def test_refuses_to_overwrite_edited_html_or_css(self):
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            page.write_text("<html>edited</html>",encoding="utf-8")
            with self.assertRaises(SystemExit): build_page(out,"about.html",spec,site)
        with tempfile.TemporaryDirectory() as td:
            out,site,spec,page=self.fixture(Path(td))
            css=out/"page-new.css"; css.write_text("/* about.html */\n.user-edit\n/* END about.html */\n")
            with self.assertRaises(SystemExit): build_page(out,"about.html",spec,site)

if __name__=="__main__": unittest.main()
