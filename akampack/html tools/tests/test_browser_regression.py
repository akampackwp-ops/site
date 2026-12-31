import sys,tempfile,unittest,json
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from browser_regression import compare_browser_audits
class BrowserRegressionTests(unittest.TestCase):
 def test_detects_mobile_regression_and_desktop_improvement(self):
  with tempfile.TemporaryDirectory() as t:
   root=Path(t)
   def report(name,mobile_overflow,errors):
    return {"page":"demo.html","snapshots":[
     {"name":"desktop","snapshot":{"horizontalOverflow":False,"brokenImages":[],"fonts":{"status":"loaded"},"directionDiagnostics":{"directionMismatches":0},"clippedOverflowCandidates":[]},"page_errors":[],"console_errors":[],"failed_requests":[]},
     {"name":"mobile","snapshot":{"horizontalOverflow":mobile_overflow,"brokenImages":[{"src":"x"}] if errors else [],"fonts":{"status":"loaded"},"directionDiagnostics":{"directionMismatches":0},"clippedOverflowCandidates":[]},"page_errors":["e"] if errors else [],"console_errors":[],"failed_requests":[]}]}
   b=root/"before.json"; a=root/"after.json"
   b.write_text(json.dumps(report("b",True,True))); a.write_text(json.dumps(report("a",False,False)))
   result=compare_browser_audits(b,a,root/"out")
   self.assertEqual(result["summary"]["status"],"improvement_observed")
   self.assertEqual(result["viewports"][1]["status"],"measurable_improvement")
   self.assertFalse(result["approval"]["production_ready"])
 def test_missing_viewport_is_not_comparable(self):
  with tempfile.TemporaryDirectory() as t:
   root=Path(t); b=root/"b.json"; a=root/"a.json"
   b.write_text(json.dumps({"snapshots":[{"name":"desktop","snapshot":{}}]}))
   a.write_text(json.dumps({"snapshots":[{"name":"mobile","snapshot":{}}]}))
   r=compare_browser_audits(b,a)
   self.assertEqual(r["viewports"][0]["status"],"not_comparable")
if __name__=="__main__": unittest.main()
