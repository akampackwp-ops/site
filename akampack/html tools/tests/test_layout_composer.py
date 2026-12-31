import json,sys,tempfile,unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from layout_composer import compose_layout, write_composition_report

class LayoutComposerTests(unittest.TestCase):
    def test_recommends_variants_from_structure_without_mutating_input(self):
        spec={"sections":[
            {"type":"hero","heading":"Intro","image":{"src":"/hero.jpg","alt":"Factory"}},
            {"type":"cards","heading":"Services","items":[{"title":"A"},{"title":"B"}]},
            {"type":"cards","heading":"More services","items":[{"title":"C"},{"title":"D"},{"title":"E"},{"title":"F"}]},
            {"type":"stats","heading":"Facts","items":[{"value":"1"},{"value":"2"}]},
            {"type":"testimonials","heading":"Voices","items":[{"quote":"Quote"}]},
            {"type":"product-showcase","heading":"Product","items":[{"name":"Film"}]},
            {"type":"split","heading":"Story","image":{"src":"/story.jpg","alt":"Story"}}
        ]}
        before=json.loads(json.dumps(spec))
        result=compose_layout(spec,"home.html")
        self.assertEqual(spec,before)
        self.assertEqual([x["variant"] for x in result["recommendations"]],
                         ["split","compact","editorial","featured","featured","horizontal","balanced"])
        self.assertEqual(len(result["rhythm_reviews"]),1)
        self.assertFalse(result["section_order_changed"])
        self.assertTrue(all(x["apply_automatically"] is False for x in result["recommendations"]))

    def test_preserves_explicit_variant_and_reports_repeated_families(self):
        spec={"sections":[
            {"type":"hero","heading":"Intro","variant":"minimal"},
            {"type":"product-showcase","heading":"Products","variant":"grid","items":[{"name":"A"},{"name":"B"}]},
            {"type":"product-showcase","heading":"More products","items":[{"name":"C"}]}
        ]}
        result=compose_layout(spec,"catalog.html")
        self.assertEqual(result["recommendations"][0]["variant"],"minimal")
        self.assertEqual(result["recommendations"][0]["basis"],"preserved-explicit-choice")
        self.assertEqual(result["recommendations"][1]["variant"],"grid")
        self.assertEqual(result["rhythm_reviews"][0]["section_type"],"product-showcase")

    def test_rejects_missing_sections_or_non_hero_first(self):
        for spec in ({}, {"sections":[]}, {"sections":[{"type":"prose","heading":"Text"}]}):
            with self.subTest(spec=spec), self.assertRaises(ValueError):
                compose_layout(spec,"bad.html")

    def test_writes_json_and_markdown_reports(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); spec=root/"spec.json"
            spec.write_text(json.dumps({"sections":[{"type":"hero","heading":"Intro"}]}),encoding="utf-8")
            result=write_composition_report(spec,"home.html",root/"reports")
            self.assertTrue(Path(result["json_path"]).is_file())
            self.assertTrue(Path(result["markdown_path"]).is_file())
            saved=json.loads(Path(result["json_path"]).read_text(encoding="utf-8"))
            self.assertEqual(saved["page"],"home.html")

if __name__=="__main__":
    unittest.main()
