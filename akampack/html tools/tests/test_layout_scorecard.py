import json,sys,tempfile,unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from layout_concepts import write_concepts
from layout_previews import build_layout_previews
from layout_scorecard import compare_layout_previews
class LayoutScorecardTests(unittest.TestCase):
    def test_reports_measurable_differences_without_automatic_winner(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); spec=root/"source.json"
            spec.write_text(json.dumps({"title":"Test","lang":"en","dir":"ltr","sections":[
                {"type":"hero","heading":"Hello","body":"Welcome to our company","image":{"src":"/hero.jpg","alt":"Factory"}},
                {"type":"prose","heading":"Details","body":"More useful details here."}]}),encoding="utf-8")
            concepts=write_concepts(spec,"company.html",root/"reports")
            previews=build_layout_previews(concepts["json_path"],root/"previews")
            result=compare_layout_previews(previews["manifest_path"],root/"scorecard")
            self.assertEqual(len(result["concepts"]),3)
            self.assertFalse(result["selection_policy"]["automatic_winner"])
            self.assertIsNone(result["selection_policy"]["design_quality_score"])
            self.assertTrue(Path(result["json_path"]).is_file())
    def test_rejects_invalid_manifest(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); bad=root/"bad.json"; bad.write_text("{}",encoding="utf-8")
            with self.assertRaises(ValueError): compare_layout_previews(bad,root/"out")
if __name__=="__main__": unittest.main()
