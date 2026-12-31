import json,sys,tempfile,unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from release_gate import evaluate_release, REQUIRED_APPROVALS

class ReleaseGateTests(unittest.TestCase):
    def write(self,root,name,data):
        path=root/name; path.write_text(json.dumps(data),encoding="utf-8"); return path
    def fixture(self,root,overrides=None):
        data={
          "validation":{"findings":[]},
          "accessibility":{"issues":[]},
          "browser":{"summary":{"horizontal_overflow_viewports":[],"broken_images":[],"page_errors":0,"failed_requests":0},
            "snapshots":[{"name":"desktop","screenshot":"desktop.png","snapshot":{"fonts":{"status":"loaded"},"brokenImages":[]}}]},
          "scenario":{"status":"passed","summary":{"viewports":3},"approval":{"release_authorized":False}}
        }
        data.update(overrides or {})
        paths={k:self.write(root,k+".json",v) for k,v in data.items()}
        approvals={k:True for k in REQUIRED_APPROVALS}; approvals["page"]="about.html"
        ap=self.write(root,"approvals.json",approvals)
        return paths,ap
    def test_clean_reports_and_explicit_human_approvals_only_eligible(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); paths,ap=self.fixture(root)
            result=evaluate_release("about.html",paths,ap,root/"out")
            self.assertEqual(result["status"],"eligible_for_final_human_signoff")
            self.assertFalse(result["approval"]["production_ready"])
            self.assertFalse(result["approval"]["deployment_performed"])
    def test_missing_report_and_approval_block(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); paths,ap=self.fixture(root); paths.pop("scenario")
            result=evaluate_release("about.html",paths,ap,root/"out")
            codes={x["code"] for x in result["findings"]}
            self.assertIn("required_report_missing",codes)
            self.assertIn("scenario_matrix_not_passed",codes)
            self.assertEqual(result["status"],"blocked")
    def test_browser_overflow_and_validation_error_block(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); paths,ap=self.fixture(root,{
              "validation":{"findings":[{"severity":"error","code":"duplicate-id"}]},
              "browser":{"summary":{"horizontal_overflow_viewports":["mobile"],"broken_images":[],"page_errors":0,"failed_requests":0},
                "snapshots":[{"name":"mobile","screenshot":"mobile.png","snapshot":{"fonts":{"status":"loaded"},"brokenImages":[]}}]}
            })
            result=evaluate_release("about.html",paths,ap,root/"out")
            codes={x["code"] for x in result["findings"]}
            self.assertIn("html_validation_error",codes)
            self.assertIn("browser_horizontal_overflow",codes)
            self.assertEqual(result["status"],"blocked")
    def test_missing_human_review_blocks_even_clean_automation(self):
        with tempfile.TemporaryDirectory() as td:
            root=Path(td); paths,ap=self.fixture(root)
            approvals=json.loads(ap.read_text()); approvals["visual_reviewed"]=False
            ap.write_text(json.dumps(approvals))
            result=evaluate_release("about.html",paths,ap,root/"out")
            self.assertEqual(result["status"],"blocked")
            self.assertFalse(result["approval"]["release_authorized"])

if __name__=="__main__": unittest.main()
