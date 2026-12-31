import sys,tempfile,unittest,json
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from browser_regression import compare_browser_audits

class BrowserRegressionTests(unittest.TestCase):
 def test_detects_mobile_regression_and_desktop_improvement(self):
  with tempfile.TemporaryDirectory() as t:
   root=Path(t)
   def report(mobile_overflow,errors):
    return {"page":"demo.html","snapshots":[
     {"name":"desktop","snapshot":{"horizontalOverflow":False,"brokenImages":[],"fonts":{"status":"loaded"},"directionDiagnostics":{"directionMismatches":0},"clippedOverflowCandidates":[]}, "page_errors":[],"console_errors":[],"failed_requests":[]},
     {"name":"mobile","snapshot":{"horizontalOverflow":mobile_overflow,"brokenImages":[{"src":"x"}] if errors else [],"fonts":{"status":"loaded"},"directionDiagnostics":{"directionMismatches":0},"clippedOverflowCandidates":[]}, "page_errors":["e"] if errors else [],"console_errors":[],"failed_requests":[]}]}
   b=root/"before.json"; a=root/"after.json"
   b.write_text(json.dumps(report(True,True))); a.write_text(json.dumps(report(False,False)))
   result=compare_browser_audits(b,a,root/"out")
   self.assertEqual(result["summary"]["status"],"improvement_observed")
   self.assertEqual(result["viewports"][1]["status"],"measurable_improvement")
   self.assertFalse(result["approval"]["production_ready"])
   self.assertTrue(Path(result["gallery_path"]).is_file())

 def test_layout_geometry_and_responsive_diagnostics_require_visual_review(self):
  with tempfile.TemporaryDirectory() as t:
   root=Path(t); before_shot=root/"before-mobile.png"; after_shot=root/"after-mobile.png"
   before_shot.write_bytes(b"before"); after_shot.write_bytes(b"after")
   def report(y,height,clipping,small,overlaps,crop,shot):
    return {"page":"demo.html","snapshots":[{
     "name":"mobile","viewport":{"width":390,"height":844},
     "snapshot":{
      "horizontalOverflow":False,"brokenImages":[],"fonts":{"status":"loaded","checks":[]},
      "directionDiagnostics":{"directionMismatches":0},
      "clippedOverflowCandidates":[],
      "layoutDiagnostics":{
       "textClippingCandidates":[{}]*clipping,"smallTouchTargets":[{}]*small,
       "floatingControlOverlaps":[{}]*overlaps},
      "images":[{"cropRatioDelta":crop,"objectFit":"cover"}],
      "sections":[{"tag":"section","id":"hero","classes":["hero"],"text":"Hero","rect":{"x":0,"y":y,"width":390,"height":height}}]},
     "screenshot":str(shot),"page_errors":[],"console_errors":[],"failed_requests":[]}]}
   b=root/"before.json"; a=root/"after.json"
   b.write_text(json.dumps(report(100,500,0,0,0,0.1,before_shot)))
   a.write_text(json.dumps(report(220,320,2,1,1,0.5,after_shot)))
   result=compare_browser_audits(b,a,root/"out","demo.html")
   row=result["viewports"][0]
   self.assertEqual(result["summary"]["status"],"regressions_detected")
   self.assertEqual(row["status"],"regression_detected")
   self.assertTrue(any(x["metric"]=="text_clipping_candidates" and x["result"]=="regressed" for x in row["changes"]))
   self.assertTrue(any(x["metric"]=="floating_control_overlaps" for x in row["changes"]))
   self.assertTrue(row["layout_changes"])
   self.assertEqual(row["layout_changes"][0]["status"],"needs_review")
   gallery=Path(result["gallery_path"]).read_text(encoding="utf-8")
   self.assertIn("Before",gallery); self.assertIn("After",gallery)
   self.assertIn("before-mobile.png",gallery); self.assertIn("after-mobile.png",gallery)
   self.assertFalse(result["approval"]["visual_review_complete"])

 def test_geometry_shift_without_metric_regression_is_not_auto_failed(self):
  with tempfile.TemporaryDirectory() as t:
   root=Path(t); b=root/"b.json"; a=root/"a.json"
   def data(y):
    return {"snapshots":[{"name":"desktop","viewport":{"width":1440,"height":1000},
     "snapshot":{"sections":[{"tag":"section","id":"content","rect":{"x":0,"y":y,"width":1200,"height":400}}]},
     "page_errors":[],"console_errors":[],"failed_requests":[]}]}
   b.write_text(json.dumps(data(100))); a.write_text(json.dumps(data(220)))
   result=compare_browser_audits(b,a)
   self.assertEqual(result["summary"]["status"],"layout_changes_need_review")
   self.assertEqual(result["viewports"][0]["status"],"layout_changed_needs_review")
   self.assertFalse(result["approval"]["regression_free"])

 def test_missing_viewport_is_not_comparable(self):
  with tempfile.TemporaryDirectory() as t:
   root=Path(t); b=root/"b.json"; a=root/"a.json"
   b.write_text(json.dumps({"snapshots":[{"name":"desktop","snapshot":{}}]}))
   a.write_text(json.dumps({"snapshots":[{"name":"mobile","snapshot":{}}]}))
   r=compare_browser_audits(b,a)
   self.assertEqual(r["viewports"][0]["status"],"not_comparable")

if __name__=="__main__": unittest.main()
