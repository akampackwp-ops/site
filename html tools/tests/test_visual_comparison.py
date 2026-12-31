import json, sys, tempfile, unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from visual_comparison import build_visual_comparison, _positive_reference_keys

class VisualComparisonTests(unittest.TestCase):
    def test_only_positive_rated_references_are_selected(self):
        review={"entries":{
            "a":{"kind":"references","path":"a.png","rating":5},
            "b":{"kind":"references","path":"b.png","rating":3},
            "c":{"kind":"brand","path":"c.png","rating":5}}}
        self.assertEqual([k for k,_ in _positive_reference_keys(review)], ["a"])

    def test_builds_gallery_and_prompt_from_real_capture_and_reference(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp); out=root/"output"; pages=out/"pages"; refs=root/"references"
            pages.mkdir(parents=True); refs.mkdir()
            shot=pages/"demo.mobile.png"; shot.write_bytes(b"png-placeholder")
            ref=refs/"clean.png"; ref.write_bytes(b"png-placeholder")
            (pages/"demo.browser-audit.json").write_text(json.dumps({"snapshots":[{
                "name":"mobile","viewport":{"width":390,"height":844},
                "snapshot":{"horizontalOverflow":False,"brokenImages":[]},
                "screenshot":str(shot),"page_errors":[] }]}),encoding="utf-8")
            (out/"visual-input-index.json").write_text(json.dumps({"items":[
                {"kind":"references","path":"clean.png","dimensions_label":"1200 × 800"}]}),encoding="utf-8")
            (out/"visual-review.json").write_text(json.dumps({"entries":{
                "references:clean.png":{"kind":"references","path":"clean.png","rating":5,
                "composition":["balanced"],"notes":"good"}}}),encoding="utf-8")
            result=build_visual_comparison(out,"demo.html")
            self.assertTrue(Path(result["gallery"]).is_file())
            self.assertTrue(Path(result["prompt"]).is_file())
            self.assertEqual(result["positive_reference_count"],1)
            self.assertFalse(result["approval"]["visual_comparison_reviewed"])

    def test_missing_browser_audit_stops(self):
        with tempfile.TemporaryDirectory() as tmp:
            with self.assertRaises(SystemExit):
                build_visual_comparison(Path(tmp)/"output","absent.html")

if __name__ == "__main__":
    unittest.main()
