import json, sys, tempfile, unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from page_architecture import build_page_architecture


class PageArchitectureTests(unittest.TestCase):
    def test_architecture_requires_review_and_only_matches_semantic_image_notes(self):
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp); (out / "pages").mkdir()
            (out / "pages" / "about.design-brief.json").write_text(json.dumps({"page":{"goal":"Introduce company","audience":"buyers","primary_action":"Request quote"}}), encoding="utf-8")
            (out / "visual-profile.json").write_text(json.dumps({"multimodal_vision_profile":{"brand_visual_assets":[
                {"key":"brand_images:factory.jpg","observations":["factory production floor"],"possible_page_uses":["manufacturing process"]},
                {"key":"brand_images:unknown.jpg","observations":[],"possible_page_uses":[]}
            ]}}), encoding="utf-8")
            (out / "class-library.json").write_text(json.dumps({"classes":[{"class":"wrap","css_files":["style.css"],"pages":["home.html"]}]}), encoding="utf-8")
            result = build_page_architecture(out, "about.html")["plan"]
            self.assertFalse(result["readiness"]["can_generate_html"])
            self.assertFalse(result["approval_gates"]["html_generation_authorized"])
            process = next(x for x in result["section_map"] if x["id"] == "process")
            self.assertEqual(process["image_candidates"][0]["key"], "brand_images:factory.jpg")
            self.assertEqual(result["implementation_evidence"]["reusable_class_inventory"][0]["class"], "wrap")

    def test_missing_brief_fails_without_creating_plan(self):
        with tempfile.TemporaryDirectory() as tmp:
            with self.assertRaises(SystemExit):
                build_page_architecture(Path(tmp), "missing.html")


if __name__ == "__main__":
    unittest.main()
