import json,sys,tempfile,unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from layout_concepts import write_concepts
from layout_previews import build_layout_previews

class LayoutPreviewTests(unittest.TestCase):
    def _fixture(self, root):
        source=root/"source.spec.json"
        spec={"title":"Preview fixture","lang":"en","dir":"ltr","sections":[
            {"type":"hero","heading":"Welcome","body":"Introductory copy"},
            {"type":"prose","heading":"Details","body":"Existing details remain unchanged."}
        ]}
        source.write_text(json.dumps(spec),encoding="utf-8")
        report=write_concepts(source,"company.html",root/"reports")
        return source,Path(report["json_path"])

    def test_builds_three_isolated_html_and_css_previews(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); source,report=self._fixture(root)
            original=source.read_text(encoding="utf-8")
            result=build_layout_previews(report,root/"previews")
            self.assertEqual(len(result["previews"]),3)
            self.assertTrue(Path(result["gallery"]).is_file())
            for item in result["previews"]:
                page=Path(item["html"])
                css=Path(item["css"])
                self.assertTrue(page.is_file())
                self.assertTrue(css.is_file())
                html=page.read_text(encoding="utf-8")
                self.assertIn('href="preview.css"',html)
                self.assertIn("<h1>Welcome</h1>",html)
                self.assertIn("page-company__section--variant-",css.read_text(encoding="utf-8"))
            self.assertEqual(source.read_text(encoding="utf-8"),original)
            self.assertFalse(result["production_files_modified"])

    def test_refuses_to_overwrite_existing_previews_without_flag(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); _,report=self._fixture(root)
            first=build_layout_previews(report,root/"previews")
            marker=Path(first["gallery"])
            marker.write_text("keep",encoding="utf-8")
            with self.assertRaises(FileExistsError):
                build_layout_previews(report,root/"previews")
            self.assertEqual(marker.read_text(encoding="utf-8"),"keep")
            build_layout_previews(report,root/"previews",overwrite=True)
            self.assertNotEqual(marker.read_text(encoding="utf-8"),"keep")

    def test_includes_page_javascript_only_when_tabs_need_it(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td)
            source=root/"source.spec.json"
            spec={"title":"Interactive preview","lang":"en","dir":"ltr","sections":[
                {"type":"hero","heading":"Welcome","body":"Intro"},
                {"type":"tabs","heading":"Details","items":[
                    {"title":"First","body":"Panel one"},{"title":"Second","body":"Panel two"}]}
            ]}
            source.write_text(json.dumps(spec),encoding="utf-8")
            report=write_concepts(source,"interactive.html",root/"reports")
            result=build_layout_previews(report["json_path"],root/"previews")
            for item in result["previews"]:
                self.assertIsNotNone(item["js"])
                self.assertTrue(Path(item["js"]).is_file())
                self.assertIn('src="preview.js"',Path(item["html"]).read_text(encoding="utf-8"))

    def test_rejects_page_mismatch_before_creating_preview_directory(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); _,report=self._fixture(root)
            with self.assertRaises(ValueError):
                build_layout_previews(report,root/"previews",expected_page="other.html")
            self.assertFalse((root/"previews"/"company.layout-previews").exists())

    def test_preflights_all_specs_before_overwriting_existing_preview(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); _,report=self._fixture(root)
            first=build_layout_previews(report,root/"previews")
            gallery=Path(first["gallery"])
            gallery.write_text("preserve previous preview",encoding="utf-8")
            data=json.loads(Path(report).read_text(encoding="utf-8"))
            data["concepts"][2]["spec_path"]=str(root/"missing.json")
            invalid=root/"invalid-report.json"
            invalid.write_text(json.dumps(data),encoding="utf-8")
            with self.assertRaises(ValueError):
                build_layout_previews(invalid,root/"previews",overwrite=True)
            self.assertEqual(gallery.read_text(encoding="utf-8"),"preserve previous preview")

    def test_rejects_report_with_missing_concept_spec(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); report=root/"report.json"
            report.write_text(json.dumps({"page":"page.html","concepts":[
                {"id":"narrative","spec_path":"missing.json"},
                {"id":"image-led","spec_path":"missing.json"},
                {"id":"conversion","spec_path":"missing.json"}]}),encoding="utf-8")
            with self.assertRaises(ValueError):
                build_layout_previews(report,root/"out")

if __name__=="__main__":
    unittest.main()
